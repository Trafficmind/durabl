<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Compat\Users;
use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\RoleReach;
use Durabl\Plugin\LoginSecurity\XmlrpcPolicy;
use Durabl\Plugin\Repository\LoginSecurityUsersRepository;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Repository\TwoFactorEnrollmentRepository;
use Durabl\Plugin\TwoFactor\TwoFactorEnrollmentStats;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * The To do card of Login Security → Settings: recommendations, each with a rule that
 * decides whether it applies at all and one that decides whether it is done.
 *
 * `total` counts the recommendations that apply and `done` those of them already met;
 * `tasks` lists the open ones, most urgent first. While two-factor authentication is
 * switched off the only one of its recommendations that applies is to switch it on —
 * the others describe a method nobody can use.
 *
 * Every answer is derived from stored state, never kept: a task is done when what it
 * asks for is true, whoever made it so. The one thing no setting records — that the
 * members of a role were reminded — is {@see LoginSecurityReminderService::last_reminded()}.
 *
 * Role counts on single-site are the User Summary's figures — `count_users()` and the 2FA
 * enrollment by role — read without the summary's passkey half, and withheld past core's
 * large-user threshold, where a recommendation reads a generic sentence.
 *
 * **On a network they count the network's accounts, not the blog this runs in.** The 2FA
 * role policy is network-scoped and enforced against an account's role on any blog
 * ({@see MethodPolicy::roles_of()}), and the reminder this card offers walks every blog
 * ({@see LoginSecurityReminderService}); a figure read from the main site alone would
 * skip the editors who exist only on subsites and close the reminder task while their
 * members still owe a factor. So a role's members are read over every blog
 * ({@see RoleReach}, {@see LoginSecurityUsersRepository::members_by_role()}), each account
 * once however many blogs grant it the role, and the inactive administrators are taken
 * from the same set. Past `wp_is_large_network()` or core's large-user threshold no
 * figure is read: the role counts read as unknown, so neither the editors task nor the
 * reminder task can be closed by one blog's count, and only the inactivity review falls
 * back to the current blog.
 */
class LoginSecurityTodoService {

	public const PRIORITY_HIGH   = 'high';
	public const PRIORITY_MEDIUM = 'medium';
	public const PRIORITY_TODO   = 'todo';

	/** An administrator idle this long, with no second factor, is worth a look. */
	public const INACTIVE_DAYS = 90;

	/** A role is reminded again once its last reminder is this old. */
	public const REMINDER_INTERVAL_DAYS = LoginSecurityReminderService::INTERVAL_DAYS;

	/** Administrators the inactivity check reads; any more are left out. */
	private const MAX_ADMINS = 500;

	private const ADMINISTRATOR = 'administrator';
	private const EDITOR        = 'editor';

	/** @var TwoFactorEnrollmentStats */
	private $enrollment;

	/** @var TwoFactorService */
	private $two_factor;

	/** @var LoginSecurityUsersRepository */
	private $users;

	/** @var TwoFactorEnrollmentRepository */
	private $enrollments;

	/** @var LoginSecurityReminderService */
	private $reminders;

	/** @var PasskeyRepository */
	private $passkeys;

	public function __construct(
		TwoFactorEnrollmentStats $enrollment,
		TwoFactorService $two_factor,
		LoginSecurityUsersRepository $users,
		TwoFactorEnrollmentRepository $enrollments,
		LoginSecurityReminderService $reminders,
		PasskeyRepository $passkeys
	) {
		$this->enrollment  = $enrollment;
		$this->two_factor  = $two_factor;
		$this->users       = $users;
		$this->enrollments = $enrollments;
		$this->reminders   = $reminders;
		$this->passkeys    = $passkeys;
	}

	/**
	 * The checklist for the administrator viewing it.
	 *
	 * @return array{done: int, total: int, tasks: array<int, array<string, mixed>>}
	 */
	public function checklist( \WP_User $viewer ): array {
		$checks = $this->checks( $viewer );
		$open   = array_values(
			array_filter(
				$checks,
				static function ( array $check ): bool {
					return ! (bool) $check['done'];
				}
			)
		);

		return array(
			'done'  => count( $checks ) - count( $open ),
			'total' => count( $checks ),
			'tasks' => array_map(
				static function ( array $check ): array {
					unset( $check['done'] );

					return $check;
				},
				$open
			),
		);
	}

	/**
	 * The administrators without a second factor beside all administrators, counted
	 * as the "Require 2FA for administrators" task counts them — the network's on a
	 * network. Null where the figures are not read (core's large-user threshold, or
	 * past `wp_is_large_network()`).
	 *
	 * @return array{missing: int, total: int}|null
	 */
	public function administrators_without_two_factor(): ?array {
		$roles = Scope::network_installation()
			? $this->network_role_counts( $this->network_members( false ) )
			: $this->role_counts();

		if ( null === $roles ) {
			return null;
		}

		$counts = $roles[ self::ADMINISTRATOR ] ?? array(
			'total'    => 0,
			'enrolled' => 0,
		);

		return array(
			'missing' => max( 0, $counts['total'] - $counts['enrolled'] ),
			'total'   => $counts['total'],
		);
	}

	/**
	 * Every recommendation that applies, in the order the card lists them.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function checks( \WP_User $viewer ): array {
		$checks  = array();
		$enabled = TwoFactorPolicy::two_factor_enabled();
		$members = null;

		if ( Scope::network_installation() ) {
			$members  = $this->network_members( $enabled );
			$roles    = $enabled ? $this->network_role_counts( $members ) : null;
			$inactive = $this->network_inactive_admins( $members );
		} else {
			$roles    = $enabled ? $this->role_counts() : null;
			$inactive = $this->inactive_admins( array( 'role' => self::ADMINISTRATOR ) );
		}

		if ( ! $enabled ) {
			$checks[] = self::check(
				'enable-2fa',
				self::PRIORITY_HIGH,
				false,
				__( 'Turn on two-factor authentication', 'durabl' ),
				__( 'No account on this site can add a second factor while it is off', 'durabl' ),
				'enable',
				'two_factor'
			);
		} else {
			if ( MethodPolicy::DISABLED !== MethodPolicy::for_user( TwoFactorPolicy::OPTION_ROLES, $viewer ) ) {
				$checks[] = self::check(
					'own-2fa',
					self::PRIORITY_HIGH,
					null !== $this->two_factor->active_method( $viewer->ID ),
					__( 'Set up two-factor authentication', 'durabl' ),
					__( 'Your administrator account does not have two-factor authentication enabled', 'durabl' ),
					'open',
					'my-2fa'
				);
			}

			$checks[] = $this->require_role_check( self::ADMINISTRATOR, self::PRIORITY_HIGH, $roles );

			$checks[] = self::check(
				'xmlrpc',
				self::PRIORITY_MEDIUM,
				// Done in every state but `open`: XML-RPC off in Site hardening, sign-in blocked,
				// or a second factor required for accounts holding one.
				XmlrpcPolicy::STATE_OPEN !== XmlrpcPolicy::state(),
				__( 'Close the XML-RPC sign-in bypass', 'durabl' ),
				__( 'XML-RPC sign-ins skip 2FA, so apps can sign in with only a password', 'durabl' ),
				'fix',
				'xmlrpc'
			);

			if ( null === $roles || ( $roles[ self::EDITOR ]['total'] ?? 0 ) > 0 ) {
				$checks[] = $this->require_role_check( self::EDITOR, self::PRIORITY_MEDIUM, $roles );
			}
		}

		// Independent of the 2FA switch: a passkey is registered from the Passkeys tab
		// whether or not 2FA is on, so the task applies wherever that tab can add one.
		if ( PasskeyPolicy::passkeys_enabled() && MethodPolicy::DISABLED !== MethodPolicy::for_user( PasskeyPolicy::OPTION_ROLES, $viewer ) ) {
			$checks[] = self::check(
				'own-passkey',
				self::PRIORITY_MEDIUM,
				$this->passkeys->count_for_user( $viewer->ID ) > 0,
				__( 'Add a passkey to your account', 'durabl' ),
				__( 'Use your device to sign in without a password', 'durabl' ),
				'open',
				'passkeys'
			);
		}

		$checks[] = self::check(
			'inactive-admins',
			self::PRIORITY_MEDIUM,
			0 === $inactive,
			__( 'Review inactive admin accounts', 'durabl' ),
			sprintf(
				/* translators: 1: number of administrators, 2: number of days. */
				_n(
					'%1$d administrator hasn’t signed in for %2$d+ days and has no 2FA',
					'%1$d administrators haven’t signed in for %2$d+ days and have no 2FA',
					$inactive,
					'durabl'
				),
				$inactive,
				self::INACTIVE_DAYS
			),
			'open',
			'activity'
		);

		if ( $enabled ) {
			$reminder = $this->reminder_check( $roles, $members );
			if ( null !== $reminder ) {
				$checks[] = $reminder;
			}
		}

		return $checks;
	}

	/**
	 * "Require 2FA for <role>": done once the role's stored policy is `required`. The
	 * description counts the role's members without a factor, or says less where the
	 * roles were not counted.
	 *
	 * @param array<string, array{title: string, total: int, enrolled: int}>|null $roles
	 * @return array<string, mixed>
	 */
	private function require_role_check( string $role, string $priority, ?array $roles ): array {
		$counts  = $roles[ $role ] ?? null;
		$total   = null === $counts ? 0 : $counts['total'];
		$missing = null === $counts ? 0 : max( 0, $counts['total'] - $counts['enrolled'] );

		if ( self::EDITOR === $role ) {
			$key         = 'require-editors';
			$title       = __( 'Require 2FA for editors', 'durabl' );
			$description = null === $counts
				? __( 'Editors can sign in with only a password', 'durabl' )
				/* translators: 1: editors without a second factor, 2: all editors. */
				: sprintf( _n( '%1$d of %2$d editors has no second factor', '%1$d of %2$d editors have no second factor', $missing, 'durabl' ), $missing, $total );
		} else {
			$key         = 'require-administrators';
			$title       = __( 'Require 2FA for administrators', 'durabl' );
			$description = null === $counts
				? __( 'Administrators can sign in with only a password', 'durabl' )
				/* translators: 1: administrators without a second factor, 2: all administrators. */
				: sprintf( _n( '%1$d of %2$d administrators has no second factor', '%1$d of %2$d administrators have no second factor', $missing, 'durabl' ), $missing, $total );
		}

		$policy = MethodPolicy::policy_for_role( TwoFactorPolicy::OPTION_ROLES, $role );

		return self::check( $key, $priority, MethodPolicy::REQUIRED === $policy, $title, $description, 'enforce', $role );
	}

	/**
	 * "Remind users without 2FA": applies once a role requires 2FA, and is open while a
	 * required role has members a reminder would email ({@see self::pending_count()}) and
	 * was not reminded in the last {@see self::REMINDER_INTERVAL_DAYS} days. It names the
	 * role with the most such members — the role its row leads to.
	 *
	 * @param array<string, array{title: string, total: int, enrolled: int}>|null $roles
	 * @param array<string, int[]>|null                                            $members On a network, role slug => user IDs ({@see self::network_members()}); null on single-site.
	 * @return array<string, mixed>|null null when no role requires 2FA
	 */
	private function reminder_check( ?array $roles, ?array $members ): ?array {
		$required = MethodPolicy::roles_with( TwoFactorPolicy::OPTION_ROLES, MethodPolicy::REQUIRED );
		if ( array() === $required ) {
			return null;
		}

		$reminded = LoginSecurityReminderService::last_reminded();
		$cutoff   = time() - self::REMINDER_INTERVAL_DAYS * DAY_IN_SECONDS;
		$target   = null;
		$pending  = -1;

		foreach ( $required as $role ) {
			if ( ( $reminded[ $role ] ?? 0 ) >= $cutoff ) {
				continue;
			}

			// Past the large-user threshold nobody counted, so every unreminded role is due.
			$missing = null === $roles ? 0 : $this->pending_count( $role, $roles, $members );

			if ( ( null === $roles || $missing > 0 ) && $missing > $pending ) {
				$target  = $role;
				$pending = $missing;
			}
		}

		$title = __( 'Remind users without 2FA', 'durabl' );

		if ( null === $target ) {
			return self::check( 'reminders', self::PRIORITY_TODO, true, $title, '', 'reminders', null );
		}

		return self::check(
			'reminders',
			self::PRIORITY_TODO,
			false,
			$title,
			null === $roles
				? __( 'Some users whose role requires it may not have set it up yet', 'durabl' )
				: sprintf(
					/* translators: 1: number of users, 2: the role's name. */
					_n(
						'%1$d user with the %2$s role hasn’t set it up yet',
						'%1$d users with the %2$s role haven’t set it up yet',
						$pending,
						'durabl'
					),
					$pending,
					$roles[ $target ]['title'] ?? $target
				),
			'reminders',
			$target
		);
	}

	/**
	 * How many members of `$role` a reminder would email: those without a second factor,
	 * less those whose passkey already meets what the role requires
	 * ({@see LoginSecurityReminderService::passkey_compliant_user_ids()}, the rule the
	 * reminder itself applies). Without that exclusion, a role requiring both 2FA and
	 * passkeys reported its passwordless passkey holders as pending, the reminder emailed
	 * none of them, and the task reopened with the same figure.
	 *
	 * @param array<string, array{title: string, total: int, enrolled: int}> $roles
	 * @param array<string, int[]>|null                                     $members On a network, role slug => user IDs; null on single-site.
	 */
	private function pending_count( string $role, array $roles, ?array $members ): int {
		$missing = max( 0, ( $roles[ $role ]['total'] ?? 0 ) - ( $roles[ $role ]['enrolled'] ?? 0 ) );
		if ( 0 === $missing ) {
			return 0;
		}

		$with_passkeys = $this->reminders->passkey_compliant_user_ids( $role );
		if ( array() === $with_passkeys ) {
			return $missing;
		}

		// Only the passkey holders without a second factor: `enrolled` already counts the rest.
		$extra = array_values(
			array_diff(
				array_map( 'intval', $with_passkeys ),
				array_map( 'intval', $this->enrollments->enrolled_user_ids() )
			)
		);
		if ( array() === $extra ) {
			return $missing;
		}

		if ( null !== $members ) {
			$held = count( array_intersect( array_map( 'intval', $members[ $role ] ?? array() ), $extra ) );
		} else {
			// This blog's members, as `count_users()` counted them; never reached with an
			// empty `include`, which would read every account.
			$held = count(
				(array) get_users(
					array(
						'include'     => $extra,
						'role__in'    => array( $role ),
						'fields'      => 'ID',
						'count_total' => false,
					)
				)
			);
		}

		return max( 0, $missing - $held );
	}

	/**
	 * This blog's role totals beside how many of each hold a second factor, or null past
	 * core's large-user threshold, where `count_users()` is not run. Single-site only.
	 *
	 * @return array<string, array{title: string, total: int, enrolled: int}>|null
	 */
	private function role_counts(): ?array {
		if ( Users::is_large_count() ) {
			return null;
		}

		$totals   = (array) ( count_users()['avail_roles'] ?? array() );
		$enrolled = $this->enrollment->count_enrolled_by_role();
		$roles    = array();

		foreach ( wp_roles()->get_names() as $slug => $name ) {
			if ( empty( $totals[ $slug ] ) ) {
				continue;
			}

			$roles[ (string) $slug ] = array(
				'title'    => translate_user_role( $name ),
				'total'    => (int) $totals[ $slug ],
				'enrolled' => (int) ( $enrolled[ $slug ] ?? 0 ),
			);
		}

		return $roles;
	}

	/**
	 * On a network, the accounts holding each role the card reads, over every blog of the
	 * network: the administrators always, and while 2FA is on the editors and every role
	 * whose 2FA policy is required. Null past {@see RoleReach::blog_ids()}'s limit and past
	 * core's large-user threshold, where nothing is read: the membership read is bounded by
	 * its caller ({@see LoginSecurityUsersRepository::members_by_role()}), and this card
	 * refetches on every mount.
	 *
	 * @return array<string, int[]>|null role slug => user IDs
	 */
	private function network_members( bool $enabled ): ?array {
		if ( Users::is_large_count() ) {
			return null;
		}

		$blogs = RoleReach::blog_ids();
		if ( null === $blogs ) {
			return null;
		}

		$roles = array( self::ADMINISTRATOR );
		if ( $enabled ) {
			$roles = array_merge(
				$roles,
				array( self::EDITOR ),
				MethodPolicy::roles_with( TwoFactorPolicy::OPTION_ROLES, MethodPolicy::REQUIRED )
			);
		}

		return $this->users->members_by_role( $roles, $blogs );
	}

	/**
	 * The network's role totals beside how many of each hold a second factor, each
	 * account counted once per role — or null where the members were not read
	 * ({@see self::network_members()}), so the tasks read their generic sentences.
	 *
	 * @param array<string, int[]>|null $members
	 * @return array<string, array{title: string, total: int, enrolled: int}>|null
	 */
	private function network_role_counts( ?array $members ): ?array {
		if ( null === $members ) {
			return null;
		}

		$enrolled = array_flip( $this->enrollments->enrolled_user_ids() );
		// Titles from this blog's role set; a role only another blog defines keeps its slug.
		$names = wp_roles()->get_names();
		$roles = array();

		foreach ( $members as $slug => $ids ) {
			if ( array() === $ids ) {
				continue;
			}

			$roles[ (string) $slug ] = array(
				'title'    => isset( $names[ $slug ] ) ? translate_user_role( $names[ $slug ] ) : (string) $slug,
				'total'    => count( $ids ),
				'enrolled' => count( array_intersect_key( array_flip( $ids ), $enrolled ) ),
			);
		}

		return $roles;
	}

	/**
	 * The network's inactive administrators ({@see self::inactive_admins()}), taken from
	 * the administrators of every blog. Where the members were not read — a network past
	 * `wp_is_large_network()` or core's large-user threshold — the current blog's
	 * administrators stand in.
	 *
	 * @param array<string, int[]>|null $members
	 */
	private function network_inactive_admins( ?array $members ): int {
		if ( null === $members ) {
			return $this->inactive_admins( array( 'role' => self::ADMINISTRATOR ) );
		}

		$admins = $members[ self::ADMINISTRATOR ] ?? array();
		if ( array() === $admins ) {
			return 0;
		}

		// `blog_id => 0` lifts the query's own blog restriction; the set is already the network's.
		return $this->inactive_admins(
			array(
				'blog_id' => 0,
				'include' => $admins,
			)
		);
	}

	/**
	 * Administrators whose last recorded sign-in is older than {@see self::INACTIVE_DAYS}
	 * days and who hold no second factor: this blog's on single-site, the accounts
	 * `$reach` names on a network. The age is filtered in SQL, so only those candidates
	 * are loaded. An account with no recorded sign-in is not counted: it may have signed
	 * in before the stamp was kept.
	 *
	 * @param array<string, mixed> $reach `WP_User_Query` arguments naming the administrators.
	 */
	private function inactive_admins( array $reach ): int {
		$ids = get_users(
			$reach + array(
				'fields'      => 'ID',
				'number'      => self::MAX_ADMINS,
				'count_total' => false,
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by the administrators and MAX_ADMINS.
					array(
						'key'     => DURABL_LAST_LOGIN_META_KEY,
						'value'   => time() - self::INACTIVE_DAYS * DAY_IN_SECONDS,
						'compare' => '<',
						'type'    => 'NUMERIC',
					),
				),
			)
		);
		if ( ! is_array( $ids ) || array() === $ids ) {
			return 0;
		}

		$ids = array_map( 'intval', $ids );
		update_meta_cache( 'user', $ids );

		$inactive = 0;
		foreach ( $ids as $id ) {
			if ( null === $this->two_factor->active_method( $id ) ) {
				++$inactive;
			}
		}

		return $inactive;
	}

	/**
	 * One recommendation as the card reads it, with its `done` verdict beside it.
	 *
	 * @return array<string, mixed>
	 */
	private static function check( string $key, string $priority, bool $done, string $title, string $description, string $action, ?string $target ): array {
		return array(
			'key'         => $key,
			'priority'    => $priority,
			'title'       => $title,
			'description' => $description,
			'action'      => array(
				'type'   => $action,
				'target' => $target,
			),
			'done'        => $done,
		);
	}
}
