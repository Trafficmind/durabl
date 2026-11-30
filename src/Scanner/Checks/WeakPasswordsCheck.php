<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Scanner\WeakPasswordRules;

defined( 'ABSPATH' ) || exit;

/**
 * Brute-forces a small candidate list against every account of the installation.
 *
 * Accounts, not memberships: `wp_users` is shared and `wp-login.php` accepts a password
 * on any blog, so the walk is over users once. The *role* is per blog, so severity comes
 * from the union across the network ({@see ScanSites::roles_anywhere()}).
 *
 * The dictionary and the role → severity mapping live in {@see WeakPasswordRules}, shared
 * with the check run when a password is set; {@see self::finding_for()} is the one place
 * the finding is worded, so both produce the same row.
 */
class WeakPasswordsCheck extends AbstractCheck {

	const USERS_BATCH_SIZE = 50;

	public function id(): string {
		return ScanSettings::CHECK_WEAK_PASSWORDS;
	}

	public function label(): string {
		return __( 'Scanning all accounts for weak passwords', 'durabl' );
	}

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		// The previous step's pause() wrote both as integers.
		$user_offset      = (int) ( $state['user_offset'] ?? 0 );
		$candidate_offset = (int) ( $state['candidate_offset'] ?? 0 );
		$findings         = array();

		$users = get_users(
			ScanSites::user_query_reach() + array(
				'fields'  => 'all',
				'number'  => self::USERS_BATCH_SIZE,
				'offset'  => $user_offset,
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);

		foreach ( $users as $user ) {
			if ( null !== $this->timer && $this->timer->exceeded() ) {
				return $this->pause( $findings, $user_offset, $candidate_offset );
			}

			$roles    = ScanSites::roles_anywhere( (int) $user->ID, (array) $user->roles );
			$is_admin = in_array( 'administrator', $roles, true );

			// Non-admins on bcrypt are skipped: bcrypt is too slow to brute-force the
			// candidate list, and only admins justify the CPU cost.
			if ( ! $is_admin && Str::starts_with( $user->user_pass, '$wp' ) ) {
				++$user_offset;
				$candidate_offset = 0; // stale offset belonged to the previous user
				continue;
			}

			$email_local = strstr( $user->user_email, '@', true );
			$candidates  = array_values(
				array_unique(
					array_merge(
						array_filter(
							array(
								$user->user_login,
								strtolower( $user->user_login ),
								$user->user_email,
								strtolower( $user->user_email ),
								$email_local,
								strtolower( (string) $email_local ),
							),
							/**
							 * Keeps the values a bare array_filter() keeps.
							 *
							 * @param string|false $value
							 */
							static function ( $value ): bool {
								return false !== $value && '' !== $value && '0' !== $value;
							}
						),
						WeakPasswordRules::COMMON_PASSWORDS
					)
				)
			);

			foreach ( array_slice( $candidates, $candidate_offset ) as $i => $candidate ) {
				$k = $candidate_offset + $i;

				if ( null !== $this->timer && $this->timer->exceeded() ) {
					return $this->pause( $findings, $user_offset, $k );
				}

				if ( wp_check_password( $candidate, $user->user_pass, $user->ID ) ) {
					$findings[] = self::finding_for( $user, $roles );
					break;
				}

				// bcrypt/argon2 can exhaust the budget in one call; k+1 avoids a re-test on resume.
				if ( null !== $this->timer && $this->timer->exceeded() ) {
					return $this->pause( $findings, $user_offset, $k + 1 );
				}
			}

			++$user_offset;
			$candidate_offset = 0;
		}

		if ( count( $users ) >= self::USERS_BATCH_SIZE ) {
			return $this->pause( $findings, $user_offset, 0 );
		}

		$this->log_info(
			'users_scanned',
			sprintf(
				/* translators: %d: total number of user accounts checked */
				__( 'Checked %d user account(s) for weak passwords', 'durabl' ),
				$user_offset
			),
			array( 'users' => $user_offset )
		);

		return $this->complete( $findings );
	}

	/**
	 * The weak-password finding for one account — the scan's and the one recorded when
	 * a password is set, so the scan page renders both alike and the ignore identity
	 * (the login) matches across them. Carries no password, and no hash.
	 *
	 * **The description never says why the password is weak.** Each reason narrows the
	 * password for whoever reads the finding — "the same as the username" *is* the
	 * password, and "shorter than 8" beside "a sequence of digits" leaves two guesses —
	 * so the scan page would hand another account's credentials to its reader, whose
	 * only sanctioned way in (a reset) is otherwise visible to the owner. The reader's
	 * job is to have the password changed, which the severity alone prioritises; the
	 * owner sees why it is weak where they choose the next one.
	 *
	 * @param \WP_User $user  `ID`, `user_login` and `user_email` are read.
	 * @param string[] $roles Every role the account holds on the installation.
	 */
	public static function finding_for( $user, array $roles ): CheckFinding {
		return new CheckFinding(
			CheckFinding::TYPE_WEAK_PASSWORD,
			WeakPasswordRules::severity_for_roles( $roles ),
			sprintf(
				/* translators: username */
				__( 'Weak password detected for user: %s', 'durabl' ),
				$user->user_login
			),
			__( 'This account uses a weak password that is easy to guess. Ask the account owner to change it.', 'durabl' ),
			array(
				'user_id'    => $user->ID,
				'user_login' => $user->user_login,
				'user_email' => $user->user_email,
				'roles'      => $roles,
			)
		);
	}

	/**
	 * Builds a paused CheckRunResult that resumes at ($user_offset, $candidate_offset).
	 *
	 * @param CheckFinding[] $findings
	 */
	private function pause( array $findings, int $user_offset, int $candidate_offset ): CheckRunResult {
		return new CheckRunResult(
			$findings,
			array(
				'user_offset'      => $user_offset,
				'candidate_offset' => $candidate_offset,
			)
		);
	}
}
