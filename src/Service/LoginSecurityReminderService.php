<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Access\SubsiteAccessPolicy;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\EnrollmentStatsProvider;
use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\LoginSecurity\MethodRequirement;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\RoleReach;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Notifications\Report\ReportLinks;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Repository\TwoFactorEnrollmentRepository;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;
use Durabl\Plugin\TwoFactor\TwoFactorService;
use Durabl\Plugin\Tools\OriginAuth;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * "Set up the sign-in method your role requires" — the reminder Login Security → General
 * sends on demand.
 *
 * **Per account, so `AccountMail` (over `WordPressMailer`) and not `DeliveryResolver`** —
 * see `Notifications/CLAUDE.md`: the resolver's recipients are the installation's
 * configured addresses, and its connected transport would hand the platform a list of
 * this site's user emails to deliver something `wp_mail()` already delivers. Each
 * message is composed in the recipient's own locale, not in the one of the administrator
 * who pressed Send.
 *
 * **Only accounts that still need it are mailed.** A role is picked, not a person: the
 * recipients are the members of that role who have not set up a method it requires.
 * Mailing the rest would be a reminder about something already done, which is how an
 * operator learns to ignore this button.
 *
 * **Sent in batches, resumed by cursor.** One request mails at most {@see self::BATCH_SIZE}
 * accounts, in ascending user ID order, and answers with the last ID it handled; the
 * screen sends the next request from there until nothing is left. A run of a thousand
 * recipients over SMTP outlasts any request timeout, and without a cursor a retry after
 * one starts again from the first account and mails everyone already reached. The ID
 * order is what makes the cursor stable: an account at or below it is never mailed again
 * within the run, whatever changed in between.
 *
 * **The recipient list is built once per run.** The first batch walks the network and
 * keeps the ordered list in a short-lived site transient ({@see self::RUN_TTL}) — a site
 * transient because the route is network-scoped and any blog may serve the next request.
 * Later batches read it and re-check only their own accounts, since one may have set a
 * method up in the meantime; a list that has expired, or was built for other methods, is
 * rebuilt, and the cursor still applies to it. The confirmed retry after the large-send
 * question starts at cursor 0 too, and reuses the list the refused request stored: the
 * question was asked about that list, and building it twice doubles the one expensive
 * step of the run.
 *
 * **A role larger than one run is reached over several, never the same accounts twice.**
 * A run holds at most {@see self::MAX_RECIPIENTS} accounts — the lowest pending user IDs.
 * When such a capped run finishes, the highest ID it reached is stored for the role
 * ({@see self::OPTION_REMINDED}), and for {@see self::INTERVAL_DAYS} days the next run of
 * that role starts above it, so every Send continues with the accounts not yet reached
 * instead of mailing the first thousand again. The role reads as reminded only once a run
 * reaches the end of its pending list, and then from the moment its first part went out.
 */
class LoginSecurityReminderService {

	/**
	 * Recipients one call will mail without being asked twice.
	 *
	 * Not a rate limit — the confirmation is the limit. It exists because the count is
	 * the one thing the operator cannot see before pressing the button, and "email 400
	 * people" is a decision rather than a click.
	 */
	public const CONFIRM_ABOVE = 50;

	/** Accounts one run will ever mail, confirmed or not, across all of its batches. */
	public const MAX_RECIPIENTS = 1000;

	/**
	 * Accounts one request mails. Small enough for one request to finish over a slow
	 * SMTP relay, which sends each message on a connection of its own.
	 */
	public const BATCH_SIZE = 10;

	/** How long a run's recipient list is kept between its batches. */
	public const RUN_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * How long a reminder counts as recent: the To do card does not ask for another within
	 * it, and a capped run's successor continues where it stopped for that long.
	 */
	public const INTERVAL_DAYS = 7;

	/** Role members one membership query reads. */
	private const MEMBER_PAGE = 500;

	/**
	 * Reminder state per role. `role => UTC timestamp` once a run reached the end of the
	 * role's pending list (from the moment the first part of it went out), or
	 * `role => array{since: int, after: int}` while a capped run has reached only the
	 * pending accounts up to user ID `after`, the first part of them at `since`. Read by
	 * the To do card through {@see self::last_reminded()}, which counts only the first
	 * shape. Born network-scoped like the run itself, outside `keys()` and the prime.
	 */
	public const OPTION_REMINDED = DURABL_PREFIX . 'login_security_reminded';

	/** Prefix of the site transient holding a run's recipient list. */
	private const RUN_TRANSIENT = DURABL_PREFIX . 'ls_reminder_run_';

	/** The page suffix the default link points at, as `Admin::pages()` declares it. */
	private const PAGE = 'login-security';

	/** @var AccountMail */
	private $mail;
	/** @var TwoFactorService */
	private $two_factor;
	/** @var PasskeyRepository */
	private $passkeys;
	/** @var TwoFactorEnrollmentRepository */
	private $two_factor_enrollments;

	public function __construct(
		AccountMail $mail,
		TwoFactorService $two_factor,
		PasskeyRepository $passkeys,
		TwoFactorEnrollmentRepository $two_factor_enrollments
	) {
		$this->mail                   = $mail;
		$this->two_factor             = $two_factor;
		$this->passkeys               = $passkeys;
		$this->two_factor_enrollments = $two_factor_enrollments;
	}

	/**
	 * Mail the next batch of the members of `$role` who still owe a required method.
	 *
	 * The run is the same set on every request — the pending accounts in ascending user
	 * ID order, capped at {@see self::MAX_RECIPIENTS} — and `$cursor` says how far into
	 * it the previous requests got. `total` and `truncated` describe the whole run, so
	 * the confirmation is asked about the run and not about what is left of it; `sent`,
	 * `failed` and `next_cursor` describe this batch, and `next_cursor` is `null` once
	 * nothing is left. `recorded` is true on the last batch when the run's reach was
	 * stored — the role reminded, or a capped run's progress the next Send continues
	 * from — and false when the mail server refused that whole batch.
	 *
	 * @param string $role       Role slug.
	 * @param string $path       Site-relative path for the link, '' for the default screen.
	 * @param bool   $notify_all Whether the operator has confirmed a large send.
	 * @param int    $cursor     The last user ID a previous batch of this run handled, 0 to start.
	 * @return array{sent: int, failed: int, truncated: bool, total: int, remaining: int, next_cursor: int|null, recorded: bool}|\WP_Error
	 */
	public function send( string $role, string $path, bool $notify_all, int $cursor = 0 ) {
		$methods = $this->required_methods( $role );

		if ( array() === $methods ) {
			return ApiError::precondition(
				'login_security_role_not_required',
				__( 'No sign-in method is required for this role, so there is nothing to remind anyone about', 'durabl' )
			);
		}

		// A new run starts at cursor 0 — except the confirmed retry of a refused one,
		// which also starts there and is answered from the list it was asked about.
		$resume    = self::resume_point( $role );
		$run       = $this->run( $role, $methods, 0 === $cursor && ! $notify_all, $resume );
		$pending   = $run['members'];
		$truncated = $run['truncated'];

		if ( count( $pending ) > self::CONFIRM_ABOVE && ! $notify_all ) {
			// 409, the one on this surface that is a question rather than a dead end:
			// the same request with `notify_all` goes through. The screen branches on the
			// code, which is why it carries this one rather than a generic refusal.
			return ApiError::precondition(
				'limit_exceeded',
				sprintf(
					/* translators: %d: number of users that would be emailed. */
					__( 'This would email %d users. Send anyway?', 'durabl' ),
					count( $pending )
				),
				array( 'pending' => count( $pending ) )
			);
		}

		$left  = array_filter(
			$pending,
			static function ( int $id ) use ( $cursor ): bool {
				return $id > $cursor;
			},
			ARRAY_FILTER_USE_KEY
		);
		$batch = array_slice( $left, 0, self::BATCH_SIZE, true );

		// Only this batch is re-checked: an account that set a method up since the
		// list was built is skipped, and counted neither as sent nor as failed.
		$with_passkeys = $this->passkey_compliant( $methods );

		$sent   = 0;
		$failed = 0;

		foreach ( $batch as $user_id => $blog_id ) {
			$user = get_userdata( (int) $user_id );

			if ( ! $user instanceof \WP_User || $this->holds_any( $user, $methods, $with_passkeys ) ) {
				continue;
			}

			$link = $this->link( $path, self::link_blog( (int) $user_id, (int) $blog_id ), $methods );

			if ( $this->mail( $user, $methods, $link ) ) {
				++$sent;
			} else {
				++$failed;
			}
		}

		$remaining = count( $left ) - count( $batch );
		$handled   = array_keys( $batch );

		if ( $failed > 0 ) {
			// Keys the sanitizer already carries, and no role slug: the line is about how
			// many messages the mail server refused, and `LogSanitizer::ALLOWED_KEYS` is
			// the shipped payload rather than a convenience.
			Logger::log_warning(
				'Some Login Security reminders could not be sent.',
				array(
					'total'  => $sent + $failed,
					'failed' => $failed,
				)
			);
		}

		// Only a run that reached the whole role, and whose last batch the mail server
		// took, counts as a reminder: a capped run left members out, and a batch with
		// every message refused is what a broken transport looks like. One refused
		// recipient beside delivered ones is that account's address, not the transport,
		// and it sits at the same place in every rebuilt list — gating on it would hold
		// the role back for good and make each Send of a capped role mail the same
		// accounts again. A capped run that finished records how far it reached instead,
		// so the next one continues past it.
		$recorded = 0 === $remaining && ( 0 === $failed || $sent > 0 );

		if ( $recorded ) {
			$since = null === $resume ? time() : $resume['since'];

			if ( $truncated ) {
				$ids = array_keys( $pending );
				self::record_progress(
					$role,
					array(
						'since' => $since,
						'after' => (int) end( $ids ),
					)
				);
			} else {
				self::record_progress( $role, $since );
			}
		}

		return array(
			'sent'        => $sent,
			'failed'      => $failed,
			'truncated'   => $truncated,
			'total'       => count( $pending ),
			'remaining'   => $remaining,
			'next_cursor' => $remaining > 0 ? (int) end( $handled ) : null,
			'recorded'    => $recorded,
		);
	}

	/**
	 * When a run last reached the end of each role's pending list. A role a capped run
	 * reached only part of is not listed.
	 *
	 * @return array<string, int> role slug => UTC timestamp
	 */
	public static function last_reminded(): array {
		$reminded = array();

		foreach ( self::stored() as $role => $value ) {
			if ( is_numeric( $value ) ) {
				$reminded[ (string) $role ] = (int) $value;
			}
		}

		return $reminded;
	}

	/**
	 * Where the next run of `$role` starts: the progress of a capped run whose first part
	 * went out within {@see self::INTERVAL_DAYS} days, or null to start from the lowest ID.
	 *
	 * @return array{since: int, after: int}|null
	 */
	private static function resume_point( string $role ): ?array {
		$entry = self::stored()[ $role ] ?? null;

		if ( ! is_array( $entry ) ) {
			return null;
		}

		$since = (int) ( $entry['since'] ?? 0 );
		$after = (int) ( $entry['after'] ?? 0 );

		if ( $after <= 0 || $since < time() - self::INTERVAL_DAYS * DAY_IN_SECONDS ) {
			return null;
		}

		return array(
			'since' => $since,
			'after' => $after,
		);
	}

	/**
	 * The stored reminder state, `array()` when absent or malformed.
	 *
	 * @return array<string, mixed>
	 */
	private static function stored(): array {
		$stored = NetworkOptions::get( self::OPTION_REMINDED, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Records a role's reminder state: when a run reached the end of its pending list, or
	 * how far a capped run reached.
	 *
	 * @param int|array{since: int, after: int} $progress A finished role's timestamp, or a capped run's progress.
	 */
	private static function record_progress( string $role, $progress ): void {
		$stored          = self::stored();
		$stored[ $role ] = $progress;

		NetworkOptions::put( self::OPTION_REMINDED, $stored, false );
	}

	/**
	 * The methods `$role` is required to use, in the order the email names them.
	 *
	 * @return string[] {@see EnrollmentStatsProvider} method keys.
	 */
	private function required_methods( string $role ): array {
		$methods = array();

		if ( MethodPolicy::REQUIRED === MethodPolicy::policy_for_role( PasskeyPolicy::OPTION_ROLES, $role )
			&& PasskeyPolicy::passkeys_enabled() ) {
			$methods[] = EnrollmentStatsProvider::PASSKEYS;
		}

		if ( MethodPolicy::REQUIRED === MethodPolicy::policy_for_role( TwoFactorPolicy::OPTION_ROLES, $role )
			&& TwoFactorPolicy::two_factor_enabled() ) {
			$methods[] = EnrollmentStatsProvider::TWO_FACTOR;
		}

		return $methods;
	}

	/**
	 * The run's recipient list: read from the site transient a previous batch left,
	 * or built and stored when there is none, it was built for other methods or from
	 * another resume point, or `$fresh` asks for a new run.
	 *
	 * @param string[]                          $methods
	 * @param array{since: int, after: int}|null $resume where a capped predecessor stopped ({@see self::resume_point()})
	 * @return array{methods: string[], after: int, members: array<int, int>, truncated: bool}
	 */
	private function run( string $role, array $methods, bool $fresh, ?array $resume ): array {
		$key   = self::RUN_TRANSIENT . md5( $role . '|' . get_current_user_id() );
		$after = null === $resume ? 0 : $resume['after'];

		if ( ! $fresh ) {
			$stored = get_site_transient( $key );

			if ( is_array( $stored )
				&& ( $stored['methods'] ?? null ) === $methods
				&& (int) ( $stored['after'] ?? 0 ) === $after
				&& is_array( $stored['members'] ?? null ) ) {
				return array(
					'methods'   => $methods,
					'after'     => $after,
					'members'   => array_map( 'intval', $stored['members'] ),
					'truncated' => (bool) ( $stored['truncated'] ?? false ),
				);
			}
		}

		$members   = $this->pending_users( $role, $methods, $after );
		$truncated = count( $members ) > self::MAX_RECIPIENTS;

		if ( $truncated ) {
			// Said out loud rather than swallowed: both the count below and the answer
			// would otherwise describe a population the operator was never shown. Once
			// per build, not once per batch.
			Logger::log_warning(
				'A Login Security reminder reached the per-run recipient cap; the rest of the role was not considered.',
				array( 'total' => self::MAX_RECIPIENTS )
			);

			$members = array_slice( $members, 0, self::MAX_RECIPIENTS, true );
		}

		$run = array(
			'methods'   => $methods,
			'after'     => $after,
			'members'   => $members,
			'truncated' => $truncated,
		);

		set_site_transient( $key, $run, self::RUN_TTL );

		return $run;
	}

	/**
	 * Members of `$role` who do not yet meet the demand of `$methods` (see below), from
	 * **every blog of the network** — not just the one this request runs on.
	 *
	 * This route is network-admin only, so a plain `get_users( role__in )` would
	 * answer for the main site's membership alone: that argument filters by the
	 * *current* blog's capability row, while the enforcement this reminder is
	 * about (`MethodPolicy::roles_of()`, what `LoginChallenge` itself reads)
	 * resolves a role from an account's capability row on **any** blog — one auth
	 * cookie is valid network-wide. A reminder built from one blog's membership
	 * would silently skip every account whose only matching role lives on a
	 * different blog, which is exactly the account the sign-in gate still holds.
	 *
	 * Queried **per blog** (`'blog_id' => $id`, no `switch_to_blog()` — WP_User_Query
	 * builds the capability key from the id alone) rather than pulling every account
	 * on the installation and resolving roles in PHP: the role is known up front
	 * here, so filtering it in SQL per blog is what keeps this to a handful of rows
	 * instead of every account on the network. `Scanner\ScanSites::user_query_reach()`
	 * takes the PHP-filter shape instead, and for the opposite reason — there the
	 * role is not known in advance.
	 *
	 * **The accounts that already comply are left out in SQL too** (`exclude`, from the
	 * enrolled sets of each required method, read once), and only IDs are fetched. Read
	 * as whole `WP_User` objects and filtered in PHP, a role of 60,000 members with 40
	 * pending loaded every member and their meta into the object cache inside one REST
	 * request, and could run out of memory or time before the list was stored — so every
	 * retry walked it again and the run never started. Now the rows returned are the
	 * pending accounts themselves, and the walk stops one past the cap.
	 *
	 * **The same population the sign-in gate holds** ({@see \Durabl\Plugin\LoginSecurity\MethodRequirement::for_user()}):
	 * a second factor always satisfies a role that requires it, and a passkey satisfies a
	 * role requiring passkeys — but where the role requires both, only for an account whose
	 * password sign-in is off ({@see self::passkey_compliant()}). A passkey holder that
	 * still signs in with a password owes the second factor and stays pending.
	 *
	 * Each blog's pending members are **paged** in ascending ID order, and the answer is
	 * the **lowest** pending IDs of the whole network — at most one more than the cap, so
	 * the caller can report the run as truncated. Lowest across every blog, not the first
	 * found: a capped run's successor starts above the highest ID it reached, so an
	 * account a later blog holds below that ID would otherwise never be reached. Once one
	 * more than the cap is held, a blog's walk stops at the first ID above the highest
	 * one kept, which no later member of that blog can undercut.
	 *
	 * Only IDs above `$after` are considered: a capped predecessor reached the rest.
	 *
	 * Keyed and sorted by user ID — the order the batch cursor walks — and each account
	 * keeps the first blog (lowest ID) it was found on, which {@see self::link_blog()}
	 * falls back to.
	 *
	 * @param string[] $methods
	 * @param int      $after   The highest user ID a capped predecessor reached, 0 for none.
	 * @return array<int, int> user ID => blog ID
	 */
	private function pending_users( string $role, array $methods, int $after = 0 ): array {
		// Read **once** for the whole walk, not once per member: the accounts that meet
		// the demand by either method are excluded together.
		$compliant = $this->passkey_compliant( $methods );
		if ( in_array( EnrollmentStatsProvider::TWO_FACTOR, $methods, true ) ) {
			$compliant = array_merge( $compliant, $this->two_factor_enrollments->enrolled_user_ids() );
		}
		$compliant = array_values( array_unique( array_map( 'intval', $compliant ) ) );

		$pending = array();
		$keep    = self::MAX_RECIPIENTS + 1;
		// The highest ID worth reading once `$keep` IDs are held; null until then.
		$ceiling = null;

		foreach ( $this->blog_ids() as $blog_id ) {
			for ( $page = 1; ; ++$page ) {
				$ids = (array) get_users(
					array(
						'blog_id'     => $blog_id,
						'role__in'    => array( $role ),
						'exclude'     => $compliant,
						'fields'      => 'ID',
						'number'      => self::MEMBER_PAGE,
						'paged'       => $page,
						'orderby'     => 'ID',
						'order'       => 'ASC',
						'count_total' => false,
					)
				);

				foreach ( $ids as $id ) {
					$id = (int) $id;

					if ( null !== $ceiling && $id > $ceiling ) {
						// Ascending order: nothing further on this blog can be kept.
						continue 3;
					}

					if ( $id <= $after || isset( $pending[ $id ] ) ) {
						continue;
					}

					$pending[ $id ] = (int) $blog_id;
				}

				if ( count( $pending ) >= $keep ) {
					ksort( $pending );
					$pending = array_slice( $pending, 0, $keep, true );
					$held    = array_keys( $pending );
					$ceiling = (int) end( $held );
				}

				if ( count( $ids ) < self::MEMBER_PAGE ) {
					break;
				}
			}
		}

		ksort( $pending );

		return $pending;
	}

	/**
	 * The blog whose admin the account's link opens.
	 *
	 * One the account can actually use: its live blogs on this network — core's
	 * `get_blogs_of_user()` leaves out archived, spam and deleted ones — preferring its
	 * `primary_blog`, then the blog its role was found on, then the lowest-ID one. An
	 * account with no live blog keeps the blog its role was found on; single-site has
	 * only the one.
	 */
	private static function link_blog( int $user_id, int $found ): int {
		if ( ! Scope::network_installation() ) {
			return $found;
		}

		$network = get_current_network_id();
		$live    = array();

		foreach ( (array) get_blogs_of_user( $user_id ) as $id => $site ) {
			if ( ! is_object( $site ) || ! isset( $site->site_id ) || (int) $site->site_id === $network ) {
				$live[] = (int) $id;
			}
		}

		if ( array() === $live ) {
			return $found;
		}

		$primary = (int) get_user_meta( $user_id, 'primary_blog', true );

		if ( in_array( $primary, $live, true ) ) {
			return $primary;
		}

		if ( in_array( $found, $live, true ) ) {
			return $found;
		}

		sort( $live );

		return $live[0];
	}

	/**
	 * Every blog a reminder's role query has to reach ({@see RoleReach::blog_ids()}).
	 *
	 * Past {@see NetworkSites::too_large()} the walk falls back to the current blog
	 * alone — the reach this had before the network walk existed — because a synchronous
	 * REST request is not where a network that large gets walked; a scheduled job would
	 * be the place to cover one.
	 *
	 * @return int[]
	 */
	private function blog_ids(): array {
		$ids = RoleReach::blog_ids();

		if ( null === $ids ) {
			Logger::log_warning(
				'Durabl: a Login Security reminder ran on a network too large to walk every blog; only the current one was asked.'
			);

			return array( get_current_blog_id() );
		}

		return $ids;
	}

	/**
	 * The accounts a reminder for `$role` leaves out because their passkey already meets
	 * what the role requires ({@see self::passkey_compliant()}), beside the 2FA holders it
	 * leaves out as well. Empty where the role's passkey policy demands nothing.
	 *
	 * Read by the To do card ({@see LoginSecurityTodoService}), so that the number of
	 * accounts it reports as pending is the number a reminder would email.
	 *
	 * @return int[]
	 */
	public function passkey_compliant_user_ids( string $role ): array {
		return $this->passkey_compliant( $this->required_methods( $role ) );
	}

	/**
	 * The accounts whose passkey meets the demand: every credential holder where the role
	 * requires passkeys alone, only those with password sign-in off where it requires
	 * two-factor authentication as well, and nobody where it requires no passkey.
	 *
	 * @param string[] $methods
	 * @return int[]
	 */
	private function passkey_compliant( array $methods ): array {
		if ( ! in_array( EnrollmentStatsProvider::PASSKEYS, $methods, true ) ) {
			return array();
		}

		return in_array( EnrollmentStatsProvider::TWO_FACTOR, $methods, true )
			? $this->passkeys->passwordless_user_ids()
			: $this->passkeys->enrolled_user_ids();
	}

	/**
	 * Whether the account already satisfies the demand.
	 *
	 * @param string[] $methods
	 * @param int[]    $with_passkeys Accounts whose passkey meets the demand ({@see self::passkey_compliant()}), read once for the batch.
	 */
	private function holds_any( \WP_User $user, array $methods, array $with_passkeys ): bool {
		foreach ( $methods as $method ) {
			$held = EnrollmentStatsProvider::PASSKEYS === $method
				? in_array( (int) $user->ID, $with_passkeys, true )
				: $this->two_factor->is_enabled( $user->ID );

			if ( $held ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Where the email points.
	 *
	 * A caller-supplied path is made site-relative before it is used: the field is
	 * offered so an installation can send people to its own account screen, and a value
	 * carrying a scheme or a host would turn an email this site sends into a link
	 * somewhere else.
	 *
	 * The default is the Login Security tab that fixes it, in the admin of `$blog_id`
	 * ({@see self::link_blog()}) — the same tab `Admin\MethodRequirementNotice` links
	 * to. Where the network's subsite policy withholds that page from blog admins,
	 * WordPress answers its slug with `wp_die()`, and no other screen sets up either
	 * method (`profile.php` offers neither), so there is no link: `''`, and the email
	 * names the requirement without promising a way out it cannot give — what the
	 * notice does on such a screen.
	 *
	 * @param string[] $methods
	 */
	private function link( string $path, int $blog_id, array $methods ): string {
		$path = trim( $path );

		if ( '' !== $path ) {
			$relative = wp_make_link_relative( $path );

			return OriginAuth::saved_host_url( home_url( '/' !== substr( $relative, 0, 1 ) ? '/' . $relative : $relative ) );
		}

		if ( ! self::page_offered_on_blogs() ) {
			return '';
		}

		return OriginAuth::blog_saved_host_url(
			add_query_arg(
				'subpage',
				array( EnrollmentStatsProvider::PASSKEYS ) === $methods ? 'passkeys' : 'my-2fa',
				get_admin_url( $blog_id, 'admin.php?page=durabl-' . self::PAGE )
			),
			$blog_id
		);
	}

	/**
	 * Whether a blog's own admin offers the Login Security page.
	 *
	 * Asked of the policy directly rather than through
	 * {@see SubsiteAccessPolicy::page_allowed()}, which answers for the screen the
	 * caller is on — and this runs in a REST request, for blogs other than its own.
	 * Single-site has no subsite policy.
	 */
	private static function page_offered_on_blogs(): bool {
		if ( ! Scope::network_installation() ) {
			return true;
		}

		$pages = SubsiteAccessPolicy::pages_for( SubsiteAccessPolicy::current() );

		return null === $pages || in_array( self::PAGE, $pages, true );
	}

	/**
	 * One reminder, composed in the recipient's locale. A send that fails is counted,
	 * never raised: the rest of the role still has to be mailed. Without a `$url`
	 * ({@see self::link()}) the email carries no "Set it up here" line.
	 *
	 * @param string[] $methods
	 */
	private function mail( \WP_User $user, array $methods, string $url ): bool {
		$address = (string) $user->user_email;

		if ( '' === $address || ! (bool) is_email( $address ) ) {
			return false;
		}

		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$host = self::site_host();

		return $this->mail->send_template(
			$user,
			$address,
			'login-security-reminder',
			static function () use ( $user, $site, $host, $methods, $url ): array {
				$deadline = MethodRequirement::for_user( $user, false, false )->announced_deadline();
				$date     = null === $deadline ? '' : self::deadline_date( $deadline );

				return array(
					'site'          => $site,
					'heading'       => self::heading_line( $methods, $date ),
					'intro'         => self::requirement_line( $methods, $deadline ),
					'footer_reason' => self::footer_reason( $host ),
					'setup_label'   => self::setup_label( $methods ),
					'setup_url'     => $url,
					'deadline'      => $date,
				);
			},
			'login_security_reminder'
		);
	}

	/**
	 * The heading names the required method and the real grace deadline, when one is running.
	 *
	 * @param string[] $methods
	 */
	private static function heading_line( array $methods, string $deadline ): string {
		if ( array( EnrollmentStatsProvider::PASSKEYS ) === $methods ) {
			if ( '' !== $deadline ) {
				/* translators: %s: the date a passkey must be added by. */
				return sprintf( __( 'Add a passkey by %s', 'durabl' ), $deadline );
			}

			return __( 'Add a passkey', 'durabl' );
		}

		if ( array( EnrollmentStatsProvider::TWO_FACTOR ) === $methods ) {
			if ( '' !== $deadline ) {
				/* translators: %s: the date two-factor authentication must be set up by. */
				return sprintf( __( 'Set up two-factor authentication by %s', 'durabl' ), $deadline );
			}

			return __( 'Set up two-factor authentication', 'durabl' );
		}

		if ( '' !== $deadline ) {
			/* translators: %s: the date the required sign-in security must be set up by. */
			return sprintf( __( 'Set up sign-in security by %s', 'durabl' ), $deadline );
		}

		return __( 'Set up sign-in security', 'durabl' );
	}

	/** The button label for the method the reminder asks to set up.
	 *
	 * @param string[] $methods
	 */
	private static function setup_label( array $methods ): string {
		if ( array( EnrollmentStatsProvider::PASSKEYS ) === $methods ) {
			return __( 'Add a passkey', 'durabl' );
		}
		if ( array( EnrollmentStatsProvider::TWO_FACTOR ) === $methods ) {
			return __( 'Set up two-factor authentication', 'durabl' );
		}

		return __( 'Set up sign-in security', 'durabl' );
	}

	/**
	 * What the email says is missing — named, because "set up the required method" tells
	 * the reader nothing about which screen to open. The second sentence gives the exact
	 * deadline (UTC day and time) only when the heading names one.
	 *
	 * @param string[] $methods
	 */
	private static function requirement_line( array $methods, ?int $deadline ): string {
		if ( array( EnrollmentStatsProvider::PASSKEYS ) === $methods ) {
			$required = __( 'A passkey is now required for your account', 'durabl' );
		} elseif ( array( EnrollmentStatsProvider::TWO_FACTOR ) === $methods ) {
			$required = __( 'Two-factor authentication is now required for your account', 'durabl' );
		} else {
			$required = __( 'Two-factor authentication, or a passkey with password sign-in turned off, is now required for your account', 'durabl' );
		}

		return Sentences::join( $required, null === $deadline ? '' : self::deadline_line( $deadline ) );
	}

	/**
	 * The sentence that gives the exact deadline, in UTC.
	 */
	private static function deadline_line( int $timestamp ): string {
		return sprintf(
			/* translators: 1: the deadline day ("Nov 17, 2026"), 2: the deadline time of day ("00:00"). The time is in UTC. */
			__( 'Complete the setup by %1$s, at %2$s UTC to maintain account access', 'durabl' ),
			ReportFormat::date( $timestamp ),
			ReportFormat::time( $timestamp )
		);
	}

	/**
	 * The footer: the whole sentence, naming the site by its host.
	 */
	private static function footer_reason( string $host ): string {
		/* translators: %s: the site's host name. */
		return sprintf( __( 'You are receiving this email because the authentication requirements for your account on %s have changed', 'durabl' ), $host );
	}

	/**
	 * The deadline as the heading names it: the UTC day, without year or time ("Nov 17").
	 */
	private static function deadline_date( int $timestamp ): string {
		/* translators: day format of a week's first day when the year is shown once, see https://www.php.net/manual/datetime.format.php */
		$format = _x( 'M j', 'email day format', 'durabl' );
		$date   = Time::date( $format, $timestamp, new \DateTimeZone( 'UTC' ) );

		return is_string( $date ) ? $date : gmdate( $format, $timestamp );
	}

	/**
	 * The host the email names the site by, as `AccountMail` names it in the subject.
	 */
	private static function site_host(): string {
		$host = (string) wp_parse_url( OriginAuth::saved_host_url( (string) home_url( '/' ) ), PHP_URL_HOST );

		return '' !== $host ? $host : ReportLinks::host();
	}
}
