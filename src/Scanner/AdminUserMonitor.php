<?php
namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\LoginSecurity\MethodPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks administrator accounts that were promoted through WordPress hooks.
 *
 * The baseline is network-scoped because the set it describes is:
 * {@see self::get_current_admins()} spans every blog plus the super admins, while the
 * hooks maintaining it fire in whichever blog's context the change happened. Per blog it
 * would hold a fraction of what it is compared against, and `suspicious_admins` would
 * report every other blog's administrator as "created outside WordPress" on each scan.
 */
class AdminUserMonitor {

	const OPTION_ADMIN_USER_LIST = DURABL_PREFIX . 'admin_user_list';
	const OPTION_MONITOR_SINCE   = DURABL_PREFIX . 'admin_monitor_since';

	/** Accounts {@see self::admins_named()} reads per query. */
	private const NAMED_PAGE = 50;

	/** Queries {@see self::admins_named()} runs at most; accounts past them are left out. */
	private const NAMED_PAGES = 20;

	/**
	 * `{ name: [ { ID, user_login, display_name } ] }` — {@see self::admins_named()}'s
	 * answers, kept network-wide for {@see self::NAMED_CACHE_SECONDS}: its search reads an
	 * unindexed column. Dropped by every membership and deletion change
	 * ({@see self::forget_named()}), by a change to the administrator role
	 * ({@see self::forget_named_for_role()}) and by an account write that can touch an
	 * answer ({@see self::forget_named_for_account()}).
	 */
	public const NAMED_TRANSIENT = DURABL_PREFIX . 'admins_named';

	private const NAMED_CACHE_SECONDS = 300;

	/** The membership and deletion changes that can change who is an administrator. */
	private const NAMED_INVALIDATING_HOOKS = array(
		'delete_user',
		'deleted_user',
		'wpmu_delete_user',
		'remove_user_from_blog',
		'grant_super_admin',
		'revoke_super_admin',
	);

	/** The role changes {@see self::forget_named_for_role()} judges by the roles involved. */
	private const NAMED_ROLE_HOOKS = array(
		'set_user_role',
		'add_user_role',
		'remove_user_role',
	);

	/** The account writes {@see self::forget_named_for_account()} judges one account at a time. */
	private const NAMED_ACCOUNT_HOOKS = array(
		'profile_update',
		'user_register',
	);

	/**
	 * Cached current administrator users keyed by user ID.
	 *
	 * @var array<int, \WP_User>|null
	 */
	private $current_admins;

	public static function register_hooks(): void {
		$monitor = new self();

		add_action( 'set_user_role', array( $monitor, 'update_to_user_role' ), 10, 3 );
		add_action( 'grant_super_admin', array( $monitor, 'grant_super_admin' ), 10, 1 );
		add_action( 'revoke_super_admin', array( $monitor, 'revoke_super_admin' ), 10, 1 );

		foreach ( self::NAMED_INVALIDATING_HOOKS as $hook ) {
			add_action( $hook, array( self::class, 'forget_named' ), 10, 0 );
		}
		foreach ( self::NAMED_ACCOUNT_HOOKS as $hook ) {
			add_action( $hook, array( self::class, 'forget_named_for_account' ), 10, 2 );
		}
		foreach ( self::NAMED_ROLE_HOOKS as $hook ) {
			add_action( $hook, array( self::class, 'forget_named_for_role' ), 10, 3 );
		}
	}

	/** Drop the cached {@see self::admins_named()} answers. */
	public static function forget_named(): void {
		delete_site_transient( self::NAMED_TRANSIENT );
	}

	/**
	 * Drop the cached {@see self::admins_named()} answers when a role change gives or takes
	 * the administrator role; a customer's registration or a role change below it keeps them.
	 *
	 * @param int|string $user_id
	 * @param mixed      $role      the role set, added or removed
	 * @param mixed      $old_roles the roles before `set_user_role`; absent for the other two
	 */
	public static function forget_named_for_role( $user_id, $role = '', $old_roles = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$roles   = is_array( $old_roles ) ? array_map( 'strval', $old_roles ) : array();
		$roles[] = (string) $role;
		if ( in_array( 'administrator', $roles, true ) ) {
			self::forget_named();
		}
	}

	/**
	 * Drop the cached {@see self::admins_named()} answers when an account write can change
	 * one: the account's login or display name, before or after, is a name the cache
	 * answers (compared case-insensitively), the account is in an answer, or it is or was
	 * an administrator — which also covers a name the column's collation matches and this
	 * comparison does not. Any other write keeps the cache.
	 *
	 * @param int|string $user_id
	 * @param mixed      $old_user_data the account before the write (`profile_update`); anything else is ignored
	 */
	public static function forget_named_for_account( $user_id, $old_user_data = null ): void {
		$cached = get_site_transient( self::NAMED_TRANSIENT );
		if ( ! is_array( $cached ) || array() === $cached ) {
			return;
		}

		$user_id  = (int) $user_id;
		$accounts = array( get_userdata( $user_id ), $old_user_data );
		$names    = array();
		foreach ( array_keys( $cached ) as $name ) {
			$names[ strtolower( trim( (string) $name ) ) ] = true;
		}

		foreach ( $accounts as $account ) {
			if ( ! $account instanceof \WP_User ) {
				continue;
			}
			foreach ( array( $account->user_login, $account->display_name ) as $name ) {
				if ( isset( $names[ strtolower( trim( (string) $name ) ) ] ) ) {
					self::forget_named();
					return;
				}
			}
		}

		if ( self::named_in( $cached, $user_id ) || self::is_or_was_administrator( $user_id, $accounts ) ) {
			self::forget_named();
		}
	}

	/**
	 * Whether a cached answer lists the account.
	 *
	 * @param array<string, mixed> $cached
	 */
	private static function named_in( array $cached, int $user_id ): bool {
		foreach ( $cached as $admins ) {
			foreach ( is_array( $admins ) ? $admins : array() as $admin ) {
				if ( is_array( $admin ) && (int) ( $admin['ID'] ?? 0 ) === $user_id ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether the account is a super administrator or holds the administrator role on any
	 * blog, or held it on this blog before the write.
	 *
	 * @param array<int, mixed> $accounts the account after the write, then before it
	 */
	private static function is_or_was_administrator( int $user_id, array $accounts ): bool {
		if ( $user_id > 0 && is_super_admin( $user_id ) ) {
			return true;
		}
		if ( $accounts[0] instanceof \WP_User && in_array( 'administrator', MethodPolicy::roles_of( $accounts[0] ), true ) ) {
			return true;
		}

		return $accounts[1] instanceof \WP_User && in_array( 'administrator', (array) $accounts[1]->roles, true );
	}

	public function grant_super_admin( ?int $user_id = null ): void {
		if ( null !== $user_id && $user_id > 0 ) {
			$this->add_admin( $user_id );
		}
	}

	public function revoke_super_admin( ?int $user_id = null ): void {
		if ( null !== $user_id && $user_id > 0 ) {
			$this->remove_admin( $user_id );
		}
	}

	/**
	 * Updates the baseline after WordPress changes a user's role.
	 *
	 * @param string|null   $role
	 * @param string[]|null $old_roles
	 */
	public function update_to_user_role( ?int $user_id = null, ?string $role = null, $old_roles = array() ): void {
		unset( $old_roles );

		if ( null === $user_id || $user_id <= 0 ) {
			return;
		}

		$logged_admins = $this->get_logged_admins();
		if ( 'administrator' !== $role && array_key_exists( $user_id, $logged_admins ) ) {
			$this->remove_admin( $user_id );
			return;
		}

		if ( 'administrator' === $role ) {
			$this->add_admin( $user_id );
		}
	}

	/**
	 * Finds current administrators missing from the stored baseline.
	 *
	 * @return int[]
	 */
	public function check_new_admins(): array {
		$logged_admins     = $this->get_logged_admins();
		$current_admins    = $this->get_current_admins();
		$suspicious_admins = array();

		foreach ( $current_admins as $admin_id => $user ) {
			unset( $user );
			if ( ! array_key_exists( $admin_id, $logged_admins ) ) {
				$suspicious_admins[] = $admin_id;
			}
		}

		return $suspicious_admins;
	}

	public function is_admin_logged( int $user_id ): bool {
		return array_key_exists( $user_id, $this->get_logged_admins() );
	}

	/**
	 * Unix timestamp marking when admin activity monitoring began.
	 *
	 * Lazily initialised to "now" on first read so dormancy checks never claim
	 * inactivity for a period the plugin could not have observed (e.g. logins
	 * that happened before the plugin was installed). Seeded explicitly at
	 * install time by the Installer; this fallback covers upgraded sites.
	 */
	public function monitoring_since(): int {
		$since = NetworkOptions::get( self::OPTION_MONITOR_SINCE, null );
		if ( ! is_numeric( $since ) ) {
			$since = time();
			NetworkOptions::update( self::OPTION_MONITOR_SINCE, $since, false );
		}

		return (int) $since;
	}

	/**
	 * Returns current administrator users keyed by user ID.
	 *
	 * @return array<int, \WP_User>
	 */
	public function get_current_admins( bool $force_reload = false ): array {
		if ( null === $this->current_admins || $force_reload ) {
			$admins = array();

			if ( is_multisite() && ! $this->is_large_network() ) {
				// The scanner's own site list: current network, deleted blogs excluded —
				// their tables are gone, so a user query there would fail.
				foreach ( ScanSites::ids() as $site_id ) {
					foreach ( $this->get_site_admins( $site_id ) as $user ) {
						if ( $user instanceof \WP_User ) {
							$admins[ (int) $user->ID ] = $user;
						}
					}
				}
				foreach ( get_super_admins() as $login ) {
					$user = get_user_by( 'login', $login );
					if ( false !== $user ) {
						$admins[ (int) $user->ID ] = $user;
					}
				}
			} else {
				foreach ( $this->get_site_admins( get_current_blog_id() ) as $user ) {
					if ( $user instanceof \WP_User ) {
						$admins[ (int) $user->ID ] = $user;
					}
				}
				// A large network cannot be walked per blog, but the super admins are one
				// option read and administer every blog, so they belong in the answer
				// whichever branch produced it.
				if ( is_multisite() ) {
					foreach ( get_super_admins() as $login ) {
						$user = get_user_by( 'login', $login );
						if ( false !== $user ) {
							$admins[ (int) $user->ID ] = $user;
						}
					}
				}
			}

			$this->current_admins = $admins;
		}

		return $this->current_admins;
	}

	/**
	 * Administrators whose login or display name is exactly `$name` (case as the
	 * column's collation compares it) — a user query over the installation, paged so
	 * accounts without the role cannot crowd an administrator out, then a role check
	 * on the matches, instead of the per-blog walk of {@see self::get_current_admins()}.
	 * An account counts when it is a super administrator or holds the administrator
	 * role on any blog. Cached in {@see self::NAMED_TRANSIENT}.
	 *
	 * @return object[] each `{ ID, user_login, display_name }`
	 */
	public function admins_named( string $name ): array {
		$cached = get_site_transient( self::NAMED_TRANSIENT );
		$cached = is_array( $cached ) ? $cached : array();
		if ( isset( $cached[ $name ] ) && is_array( $cached[ $name ] ) ) {
			return array_map(
				static function ( $admin ) {
					return (object) $admin;
				},
				$cached[ $name ]
			);
		}

		$admins = array();
		for ( $page = 1; $page <= self::NAMED_PAGES; ++$page ) {
			$query = new \WP_User_Query(
				array(
					'blog_id'        => 0,
					'search'         => $name,
					'search_columns' => array( 'user_login', 'display_name' ),
					'orderby'        => 'ID',
					'number'         => self::NAMED_PAGE,
					'paged'          => $page,
					'count_total'    => false,
				)
			);
			$users = $query->get_results();
			$users = is_array( $users ) ? $users : array();

			foreach ( $users as $user ) {
				if ( ! $user instanceof \WP_User ) {
					continue;
				}
				if ( is_super_admin( $user->ID ) || in_array( 'administrator', MethodPolicy::roles_of( $user ), true ) ) {
					$admins[] = array(
						'ID'           => (int) $user->ID,
						'user_login'   => (string) $user->user_login,
						'display_name' => (string) $user->display_name,
					);
				}
			}

			if ( count( $users ) < self::NAMED_PAGE ) {
				break;
			}
		}

		$cached[ $name ] = $admins;
		set_site_transient( self::NAMED_TRANSIENT, $cached, self::NAMED_CACHE_SECONDS );

		return array_map(
			static function ( array $admin ) {
				return (object) $admin;
			},
			$admins
		);
	}

	/**
	 * Returns the stored administrator baseline keyed by user ID.
	 *
	 * @return array<int, int>
	 */
	public function get_logged_admins(): array {
		$logged_admins = NetworkOptions::get( self::OPTION_ADMIN_USER_LIST, null );
		if ( ! is_array( $logged_admins ) ) {
			$this->create_initial_list();
			$logged_admins = NetworkOptions::get( self::OPTION_ADMIN_USER_LIST, array() );
		}

		if ( ! is_array( $logged_admins ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $logged_admins as $user_id => $value ) {
			if ( is_numeric( $user_id ) ) {
				$normalized[ (int) $user_id ] = (int) $value;
			}
		}

		return $normalized;
	}

	public function add_admin( int $user_id ): void {
		$logged_admins = $this->get_logged_admins();
		if ( ! array_key_exists( $user_id, $logged_admins ) ) {
			$logged_admins[ $user_id ] = 1;
			NetworkOptions::update( self::OPTION_ADMIN_USER_LIST, $logged_admins, false );
		}
	}

	/**
	 * Drop an account from the baseline once it administers nothing.
	 *
	 * Skipped on a large network, where {@see self::get_current_admins()} can only answer
	 * for one blog: an administrator demoted there may still hold the role on another, and
	 * removing them would make the next scan report them as created outside WordPress. A
	 * stale entry costs nothing — the baseline is only ever consulted for accounts that are
	 * current but *not* in it.
	 */
	public function remove_admin( int $user_id ): void {
		if ( is_multisite() && $this->is_large_network() ) {
			return;
		}

		$logged_admins = $this->get_logged_admins();
		if ( array_key_exists( $user_id, $logged_admins ) && ! array_key_exists( $user_id, $this->get_current_admins( true ) ) ) {
			unset( $logged_admins[ $user_id ] );
			NetworkOptions::update( self::OPTION_ADMIN_USER_LIST, $logged_admins, false );
		}
	}

	private function create_initial_list(): void {
		$admin_user_list = array();
		foreach ( $this->get_current_admins() as $user_id => $user ) {
			unset( $user );
			$admin_user_list[ $user_id ] = 1;
		}

		NetworkOptions::update( self::OPTION_ADMIN_USER_LIST, $admin_user_list, false );
	}

	private function is_large_network(): bool {
		if ( ! function_exists( 'wp_is_large_network' ) ) {
			require_once ABSPATH . WPINC . '/ms-functions.php';
		}

		return wp_is_large_network( 'sites' ) || wp_is_large_network( 'users' );
	}

	/**
	 * Returns administrator users for one site.
	 *
	 * With the default `fields` (`all`), core builds a WP_User for every row, rows a
	 * `users_pre_query` filter supplied included. The callers still check each element,
	 * since the type is core's contract rather than one PHP enforces here.
	 *
	 * @return \WP_User[]
	 */
	private function get_site_admins( int $site_id ): array {
		if ( is_multisite() ) {
			$query = new \WP_User_Query(
				array(
					'blog_id' => $site_id,
					'role'    => 'administrator',
				)
			);
			$users = $query->get_results();
			return is_array( $users ) ? $users : array();
		}

		$users = get_users( array( 'role' => 'administrator' ) );
		return is_array( $users ) ? $users : array();
	}
}
