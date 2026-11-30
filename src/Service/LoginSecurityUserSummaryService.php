<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Users;
use Durabl\Plugin\LoginSecurity\EnrollmentStatsProvider;
use Durabl\Plugin\LoginSecurity\EnrollmentStatsRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security's User Summary: how many accounts there are, per role, and how
 * many of them have each sign-in method active.
 *
 * **`total_users` counts accounts, not blog memberships, on every branch.**
 * `wp_users` is one table per installation and a passkey or a 2FA secret belongs
 * to the account, so what this page protects is the account — whatever blog it
 * holds a role on. That figure is therefore always `get_user_count()` (core's
 * cached network-wide count; on single-site the same set `count_users()` sees),
 * and `count_users()` is read for the **per-role breakdown alone**, which is the
 * current blog's roles because roles are per blog. The two deliberately disagree
 * on a network: the role rows sum to less than the total, which is what the
 * card's footnote says. Reading `get_user_count()` on one branch and
 * `count_users()['total_users']` on the other made one field mean two things —
 * network-wide above core's threshold, main-site-only below it — with nothing on
 * the wire saying which.
 *
 * Enrollment comes only from {@see EnrollmentStatsProvider}s, so a method without
 * one is `available: false` with a null count — never a zero nobody measured, and
 * a provider counts the same accounts (see that interface). Aggregates only: no
 * user record leaves this class.
 *
 * Uncached on purpose: below core's large-network threshold `count_users()` is
 * the query `users.php` itself runs on every load for its role views. Above it,
 * the per-role breakdown is withheld (`roles: null`) instead of being computed.
 * Roles no user holds are left out of the breakdown.
 */
class LoginSecurityUserSummaryService {

	/** @var EnrollmentStatsRegistry */
	private $registry;

	public function __construct( EnrollmentStatsRegistry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * The whole summary, as the REST route answers it.
	 *
	 * @return array{
	 *     total_users: int,
	 *     two_factor: array{available: bool, active_users: int|null},
	 *     passkeys: array{available: bool, active_users: int|null},
	 *     roles: array<int, array<string, mixed>>|null
	 * }
	 */
	public function summary(): array {
		$providers  = $this->registry->providers();
		$two_factor = $providers[ EnrollmentStatsProvider::TWO_FACTOR ] ?? null;
		$passkeys   = $providers[ EnrollmentStatsProvider::PASSKEYS ] ?? null;

		// `count_users()` scans the users table, which is exactly what a large
		// installation is spared — the total it would have supplied is the one
		// `get_user_count()` already holds.
		if ( Users::is_large_count() ) {
			return array(
				'total_users' => self::total_users( array() ),
				'two_factor'  => self::active(
					$two_factor,
					static function ( $p ) {
						return $p->count_enrolled();
					}
				),
				'passkeys'    => self::active(
					$passkeys,
					static function ( $p ) {
						return $p->count_enrolled();
					}
				),
				'roles'       => null,
			);
		}

		$counts        = count_users();
		$by_role       = (array) ( $counts['avail_roles'] ?? array() );
		$two_by_role   = self::by_role( $two_factor );
		$passkeys_role = self::by_role( $passkeys );

		$roles = array();
		foreach ( wp_roles()->get_names() as $slug => $name ) {
			// A role nobody holds says nothing about adoption, and nobody holding it
			// means nobody is enrolled under it either.
			if ( empty( $by_role[ $slug ] ) ) {
				continue;
			}

			$roles[] = array(
				'role'        => (string) $slug,
				'title'       => translate_user_role( $name ),
				'total_users' => (int) ( $by_role[ $slug ] ?? 0 ),
				'two_factor'  => self::active(
					$two_factor,
					static function () use ( $two_by_role, $slug ) {
						return (int) ( $two_by_role[ $slug ] ?? 0 );
					}
				),
				'passkeys'    => self::active(
					$passkeys,
					static function () use ( $passkeys_role, $slug ) {
						return (int) ( $passkeys_role[ $slug ] ?? 0 );
					}
				),
			);
		}

		return array(
			'total_users' => self::total_users( $counts ),
			'two_factor'  => self::active(
				$two_factor,
				static function ( $p ) {
					return $p->count_enrolled();
				}
			),
			'passkeys'    => self::active(
				$passkeys,
				static function ( $p ) {
					return $p->count_enrolled();
				}
			),
			'roles'       => $roles,
		);
	}

	/**
	 * One method's active-user figure: unavailable without a provider, zero while
	 * the method is switched off, otherwise whatever `$count` reads.
	 *
	 * @param callable(EnrollmentStatsProvider): int $count
	 * @return array{available: bool, active_users: int|null}
	 */
	private static function active( ?EnrollmentStatsProvider $provider, callable $count ): array {
		if ( null === $provider ) {
			return array(
				'available'    => false,
				'active_users' => null,
			);
		}

		return array(
			'available'    => true,
			'active_users' => $provider->enabled() ? $count( $provider ) : 0,
		);
	}

	/**
	 * Every account that can sign in, on either branch.
	 *
	 * `get_user_count()` answers `-1` until core has primed `user_count` (it
	 * stamps it on registration below the threshold, and from the daily network
	 * cron above it), so a fresh or just-migrated installation would report a
	 * negative total. There `count_users()` — already paid for on the branch
	 * that has it — stands in; above the threshold the count cannot be `-1`,
	 * since `wp_is_large_user_count()` reads that same figure to get there.
	 *
	 * @param array<string, mixed> $counts `count_users()`, or empty when it was not run.
	 */
	private static function total_users( array $counts ): int {
		$accounts = (int) Users::count();

		return $accounts >= 0 ? $accounts : (int) ( $counts['total_users'] ?? 0 );
	}

	/**
	 * Asked once per request, not once per role.
	 *
	 * @return array<string, int>
	 */
	private static function by_role( ?EnrollmentStatsProvider $provider ): array {
		return null !== $provider && $provider->enabled() ? $provider->count_enrolled_by_role() : array();
	}
}
