<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Users;
use Durabl\Plugin\LoginSecurity\ManagedAccount;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\Repository\LoginSecurityUsersRepository;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * The users tables of Login Security's 2FA and Passkeys tabs: one page of accounts with
 * each one's sign-in methods.
 *
 * Lists **accounts**, the population the User Summary's `total_users` counts — one
 * `wp_users` per installation, and a factor or a passkey belongs to the account — while
 * `role` is necessarily the current blog's, as in the summary's breakdown; an account
 * holding no role here has `null`.
 *
 * A page costs a fixed number of queries whatever its size: the ids, the users with all
 * their meta (`cache_users()`), the page's passkey counts and the installation's passkey
 * figure. The total is an exact count below core's large-user threshold and core's
 * cached `get_user_count()` above it, which can trail new accounts by up to a day.
 */
class LoginSecurityUsersService {

	/** @var LoginSecurityUsersRepository */
	private $users;

	/** @var PasskeyRepository */
	private $passkeys;

	/** @var TwoFactorService */
	private $two_factor;

	public function __construct(
		LoginSecurityUsersRepository $users,
		PasskeyRepository $passkeys,
		TwoFactorService $two_factor
	) {
		$this->users      = $users;
		$this->passkeys   = $passkeys;
		$this->two_factor = $two_factor;
	}

	/**
	 * One page, as the REST route answers it.
	 *
	 * `can_manage` on a row says whether `$actor` may act on that account
	 * ({@see ManagedAccount::manages()}), so the table offers only what its routes accept.
	 *
	 * @param int      $page     1-based.
	 * @param int      $per_page Page size.
	 * @param \WP_User $actor    The administrator viewing the table.
	 * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int, passkey_users: int}
	 */
	public function page( int $page, int $per_page, \WP_User $actor ): array {
		$page     = max( 1, $page );
		$per_page = max( 1, $per_page );
		$ids      = $this->users->page_ids( ( $page - 1 ) * $per_page, $per_page );

		return array(
			'items'         => $this->items( $ids, $actor ),
			'total'         => $this->total(),
			'page'          => $page,
			'per_page'      => $per_page,
			'passkey_users' => $this->passkeys->count_enrolled_users(),
		);
	}

	/**
	 * The page's rows, in the repository's order (latest sign-in first); an id whose
	 * account is gone is skipped.
	 *
	 * @param int[] $ids
	 * @return array<int, array<string, mixed>>
	 */
	private function items( array $ids, \WP_User $actor ): array {
		if ( array() === $ids ) {
			return array();
		}

		cache_users( $ids );
		$counts = $this->passkeys->counts_for_users( $ids );
		$names  = wp_roles()->get_names();

		$items = array();
		foreach ( $ids as $id ) {
			$user = get_userdata( $id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}

			$count = $counts[ $id ] ?? 0;
			$stamp = (int) get_user_meta( $id, DURABL_LAST_LOGIN_META_KEY, true );

			$items[] = array(
				'id'           => $id,
				'name'         => (string) $user->display_name,
				'email'        => (string) $user->user_email,
				'role'         => self::role_label( (array) $user->roles, $names ),
				'two_factor'   => array( 'method' => $this->two_factor->active_method( $id ) ),
				'passkeys'     => array(
					'count'           => $count,
					'password_backup' => PasskeyPolicy::password_auth_enabled( $user, $count > 0 ),
				),
				'last_sign_in' => $stamp > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $stamp ) : null,
				'can_manage'   => ManagedAccount::manages( $actor, $user ),
			);
		}

		return $items;
	}

	/**
	 * The account's roles on this blog, by their translated names.
	 *
	 * @param string[]              $roles
	 * @param array<string, string> $names role slug => name, from `wp_roles()`.
	 */
	public static function role_label( array $roles, array $names ): ?string {
		$labels = array();
		foreach ( $roles as $role ) {
			if ( isset( $names[ $role ] ) ) {
				$labels[] = translate_user_role( $names[ $role ] );
			}
		}

		return array() === $labels ? null : implode( ', ', $labels );
	}

	private function total(): int {
		if ( Users::is_large_count() ) {
			$accounts = (int) Users::count();
			if ( $accounts >= 0 ) {
				return $accounts;
			}
		}

		return $this->users->count();
	}
}
