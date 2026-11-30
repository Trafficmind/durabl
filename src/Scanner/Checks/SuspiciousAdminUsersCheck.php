<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Scanner\AdminUserMonitor;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Administrator accounts that look wrong: created outside WordPress's hooks, named out
 * of a brute-force dictionary, dormant, or too many of them.
 *
 * Accounts are installation-wide — {@see AdminUserMonitor::get_current_admins()} spans
 * every blog plus the super admins — so the account heuristics run once over that set
 * against the installation's identity. `admin_email` is each site's own option and each
 * site's own risk, so it is checked per site.
 */
class SuspiciousAdminUsersCheck extends AbstractCheck {

	// Usernames commonly used by attackers and in brute-force dictionaries.
	/** @var mixed[] */
	private static $suspicious_usernames = array(
		'admin',
		'admin1',
		'admin2',
		'admin123',
		'administrator',
		'admins',
		'root',
		'superuser',
		'sysadmin',
		'supervisor',
		'wp',
		'wp-admin',
		'wpadmin',
		'wpuser',
		'wordpress',
		'wpadministrator',
		'webmaster',
		'siteadmin',
		'hostmaster',
		'test',
		'testuser',
		'testadmin',
		'testing',
		'user',
		'user1',
		'user2',
		'username',
		'support',
		'helpdesk',
		'info',
		'contact',
		'demo',
		'guest',
		'anonymous',
		'manager',
		'master',
		'operator',
		'moderator',
		'dev',
		'developer',
		'devadmin',
		'login',
		'pass',
		'password',
	);

	/**
	 * Regex patterns for known-malicious administrator usernames.
	 *
	 * @var string[]
	 */
	private static $suspicious_username_patterns = array(
		'/^wp\.service\.controller(?:\.[a-zA-Z0-9]+)*$/i',
		'/^(?:wordpressssadmin|wordprestadmin|jaime\.besser56)$/i',
	);

	/** @var AdminUserMonitor */
	private $admin_monitor;

	public function __construct( ?AdminUserMonitor $admin_monitor = null ) {
		$this->admin_monitor = $admin_monitor ?? new AdminUserMonitor();
	}

	public function id(): string {
		return ScanSettings::CHECK_SUSPICIOUS_ADMINS;
	}

	public function label(): string {
		return __( 'Checking for suspicious administrator accounts', 'durabl' );
	}

	/**
	 * The per-site admin-email pass runs first and may pause between sites; the
	 * installation-wide account heuristics then run once, on the step that finishes it —
	 * on an earlier step they would be emitted again per site. A site the walk skipped
	 * leaves the result unverified.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		$emails = $this->walk_sites(
			$state,
			function (): array {
				return $this->inspect_admin_email();
			}
		);
		if ( null !== $emails->next_state ) {
			return $emails;
		}

		$findings = array_merge( $emails->findings, $this->inspect_accounts() );
		return $emails->unverified ? $this->complete_unverified( $findings ) : $this->complete( $findings );
	}

	/**
	 * Baseline drift, admin count, risky usernames and dormancy.
	 *
	 * @return CheckFinding[]
	 */
	private function inspect_accounts(): array {
		$findings    = array();
		$admins      = $this->admin_monitor->get_current_admins();
		$admin_count = count( $admins );
		$admin_limit = ScanAdvanced::admin_count_alert_limit();

		// Admins reported as missing from the baseline are not re-evaluated by the
		// per-user heuristics below, to avoid emitting two findings for one account.
		$baseline_flagged = array();

		foreach ( $this->admin_monitor->check_new_admins() as $user_id ) {
			if ( ! isset( $admins[ $user_id ] ) ) {
				continue;
			}
			$baseline_flagged[ $user_id ] = true;
			$user                         = $admins[ $user_id ];
			$findings[]                   = $this->high(
				CheckFinding::TYPE_SUSPICIOUS_USER,
				sprintf(
					/* translators: username */
					__( 'Administrator account created outside WordPress: %s', 'durabl' ),
					$user->user_login
				),
				sprintf(
					/* translators: username */
					__( 'The administrator account "%s" was not recorded by normal WordPress role-change hooks. It may have been created or promoted directly in the database or by custom code. If you do not recognise this account, remove it immediately.', 'durabl' ),
					$user->user_login
				),
				array(
					'user_id'          => $user_id,
					'user_login'       => $user->user_login,
					'baseline_missing' => true,
				)
			);
		}

		if ( $admin_count > $admin_limit ) {
			$findings[] = $this->medium(
				CheckFinding::TYPE_SUSPICIOUS_USER,
				sprintf(
					/* translators: number of admins */
					__( 'Unusually high number of administrator accounts: %d', 'durabl' ),
					$admin_count
				),
				__( 'Multiple administrator accounts increase security risk. Review each account and reduce privileges where full access is unnecessary.', 'durabl' ),
				array(
					'count' => $admin_count,
					'limit' => $admin_limit,
				)
			);
		}

		$identity    = ScanSites::network_identity();
		$site_name   = mb_strtolower( (string) preg_replace( '/\s+/u', '', $identity['name'] ), 'UTF-8' );
		$site_domain = strtolower( (string) preg_replace( '/^www\./', '', $identity['host'] ) );
		// Strips a single trailing label, which yields the registrable name for
		// ordinary TLDs (acme.com -> acme) but not for multi-level public suffixes
		// (acme.co.uk -> acme.co). Correctly resolving those needs a Public Suffix
		// List, which is overkill for this medium-severity heuristic — the only
		// effect is that the "username matches domain" check is skipped on such
		// domains (a missed signal, never a false positive).
		$site_domain = (string) preg_replace( '/\.[^.]+$/', '', $site_domain );

		foreach ( $admins as $user ) {
			if ( isset( $baseline_flagged[ $user->ID ] ) ) {
				continue;
			}

			// Username risk and dormancy are independent signals: a dormant
			// account with a risky username must surface both, so dormancy is
			// evaluated regardless of how the username was classified.
			$username_finding = $this->check_username( $user, $site_name, $site_domain );
			if ( null !== $username_finding ) {
				$findings[] = $username_finding;
			}

			$dormant = $this->check_dormant_admin( $user );
			if ( null !== $dormant ) {
				$findings[] = $dormant;
			}
		}

		return $findings;
	}

	/**
	 * Classifies an administrator login and returns the single most severe
	 * username finding, or null when the username is unremarkable.
	 *
	 * The checks are ordered most-to-least severe and short-circuit, so one
	 * account yields at most one username finding (e.g. "admin" wins over the
	 * generic short-username rule).
	 *
	 * @param \WP_User $user
	 */
	private function check_username( $user, string $site_name, string $site_domain ): ?CheckFinding {
		$login = mb_strtolower( $user->user_login, 'UTF-8' );

		if ( 'admin' === $login ) {
			return $this->high(
				CheckFinding::TYPE_SUSPICIOUS_USER,
				__( 'An administrator account uses the username “admin”', 'durabl' ),
				__( 'The username “admin” is commonly targeted in brute-force attacks. Consider replacing it with a less predictable administrator username.', 'durabl' ),
				array(
					'user_id'    => $user->ID,
					'user_login' => $user->user_login,
					'can_rename' => true,
				)
			);
		}

		if ( in_array( $login, self::$suspicious_usernames, true ) ) {
			return $this->high(
				CheckFinding::TYPE_SUSPICIOUS_USER,
				sprintf(
					/* translators: username */
					__( 'Administrator with high-risk username: %s', 'durabl' ),
					$user->user_login
				),
				__( 'This username appears in common brute-force attack dictionaries. Rename the account to a non-obvious username.', 'durabl' ),
				array(
					'user_id'    => $user->ID,
					'user_login' => $user->user_login,
					'can_rename' => true,
				)
			);
		}

		if ( $this->matches_suspicious_pattern( $user->user_login ) ) {
			return $this->high(
				CheckFinding::TYPE_SUSPICIOUS_USER,
				sprintf(
					/* translators: username */
					__( 'Administrator with known-malicious username pattern: %s', 'durabl' ),
					$user->user_login
				),
				__( 'This username matches a pattern commonly created by malware or attackers. If you do not recognise this account, remove it immediately.', 'durabl' ),
				array(
					'user_id'    => $user->ID,
					'user_login' => $user->user_login,
				)
			);
		}

		if ( ctype_digit( $login ) ) {
			return $this->medium(
				CheckFinding::TYPE_SUSPICIOUS_USER,
				sprintf(
					/* translators: username */
					__( 'Administrator username is numeric: %s', 'durabl' ),
					$user->user_login
				),
				__( 'A numeric username is trivial to enumerate. Rename the account to a non-obvious username.', 'durabl' ),
				array(
					'user_id'    => $user->ID,
					'user_login' => $user->user_login,
				)
			);
		}

		if ( mb_strlen( $login ) <= 3 ) {
			return $this->medium(
				CheckFinding::TYPE_SUSPICIOUS_USER,
				sprintf(
					/* translators: username */
					__( 'Administrator username is too short: %s', 'durabl' ),
					$user->user_login
				),
				__( 'A very short username is easy to guess. Use a longer, less predictable username.', 'durabl' ),
				array(
					'user_id'    => $user->ID,
					'user_login' => $user->user_login,
				)
			);
		}

		if (
			( '' !== $site_name && $login === $site_name ) ||
			( '' !== $site_domain && $login === $site_domain )
		) {
			return $this->medium(
				CheckFinding::TYPE_SUSPICIOUS_USER,
				sprintf(
					/* translators: username */
					__( 'Administrator username matches site name or domain: %s', 'durabl' ),
					$user->user_login
				),
				__( 'Using the site name or domain as a username makes it easy for attackers to guess. Choose a less predictable username.', 'durabl' ),
				array(
					'user_id'    => $user->ID,
					'user_login' => $user->user_login,
				)
			);
		}

		return null;
	}

	/**
	 * Whether a login is one this check reports as high-risk: `admin` or a name from
	 * the brute-force dictionary. The rename action refuses such a name as the new one.
	 */
	public static function is_risky_username( string $user_login ): bool {
		$login = mb_strtolower( $user_login, 'UTF-8' );
		return 'admin' === $login || in_array( $login, self::$suspicious_usernames, true );
	}

	private function matches_suspicious_pattern( string $user_login ): bool {
		foreach ( self::$suspicious_username_patterns as $pattern ) {
			if ( 1 === preg_match( $pattern, $user_login ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The generic-address heuristic over the admin email of the site this runs in.
	 *
	 * @return CheckFinding[]
	 */
	private function inspect_admin_email(): array {
		$email = (string) get_option( 'admin_email' );
		if ( '' === $email ) {
			return array();
		}

		$local = mb_strtolower( (string) strstr( $email, '@', true ), 'UTF-8' );

		$generic_locals = array(
			'admin',
			'administrator',
			'webmaster',
			'info',
			'contact',
			'noreply',
			'no-reply',
			'support',
			'hello',
			'mail',
			'postmaster',
		);

		if ( in_array( $local, $generic_locals, true ) ) {
			return array(
				$this->low(
					CheckFinding::TYPE_SUSPICIOUS_USER,
					sprintf(
						/* translators: email address */
						__( 'Site admin email uses a generic address: %s', 'durabl' ),
						$email
					),
					__( 'The site administrator email is set to a generic address. If this account is compromised or password reset emails go unnoticed, attackers may gain access. Set it to a monitored personal address.', 'durabl' ),
					array( 'admin_email' => $email )
				),
			);
		}

		return array();
	}

	/**
	 * A finding for an administrator inactive for 180 days or more, else null.
	 *
	 * @param \WP_User $user
	 */
	private function check_dormant_admin( $user ): ?CheckFinding {
		$last_login = get_user_meta( $user->ID, DURABL_LAST_LOGIN_META_KEY, true );

		if ( '' !== $last_login ) {
			// We have observed a real sign-in: measure inactivity from it.
			$anchor         = (int) $last_login;
			$login_observed = true;
		} else {
			// No sign-in recorded. Anchor to the later of account registration and
			// the moment monitoring began, so we never report inactivity for a
			// period the plugin could not have observed (avoids cold-start false
			// positives where every pre-install admin would look dormant at once).
			$registered     = strtotime( (string) ( $user->user_registered ?? '' ) );
			$anchor         = max( false === $registered ? 0 : $registered, $this->admin_monitor->monitoring_since() );
			$login_observed = false;
		}

		$days_inactive = (int) ( ( time() - $anchor ) / DAY_IN_SECONDS );
		if ( $days_inactive < 180 ) {
			return null;
		}

		$title = $login_observed
			? sprintf(
				/* translators: username */
				__( 'Administrator account has not logged in for over 180 days: %s', 'durabl' ),
				$user->user_login
			)
			: sprintf(
				/* translators: username */
				__( 'Administrator account has no recorded sign-in: %s', 'durabl' ),
				$user->user_login
			);

		$description = $login_observed
			? sprintf(
				/* translators: 1: username, 2: number of days */
				__( 'The administrator account "%1$s" has been inactive for %2$d days. Dormant admin accounts are a security risk — disable or delete accounts that are no longer in use.', 'durabl' ),
				$user->user_login,
				$days_inactive
			)
			: sprintf(
				/* translators: 1: username, 2: number of days */
				__( 'No sign-in has been observed for the administrator account "%1$s" in the %2$d days since monitoring began. Dormant admin accounts are a security risk — if this account is not in use, disable or delete it.', 'durabl' ),
				$user->user_login,
				$days_inactive
			);

		return $this->medium(
			CheckFinding::TYPE_SUSPICIOUS_USER,
			$title,
			$description,
			array(
				'user_id'        => $user->ID,
				'user_login'     => $user->user_login,
				'days_inactive'  => $days_inactive,
				'login_observed' => $login_observed,
			)
		);
	}
}
