<?php

namespace Durabl\Plugin\LoginSecurity;

defined( 'ABSPATH' ) || exit;

/**
 * Whom a password rule applies to, for the guards that refuse a password when it is
 * saved ({@see CompromisedPasswordGuard}, {@see StrongPasswordGuard}).
 */
final class PasswordScope {

	/**
	 * Whether the account holds the capability: as a super administrator, on the blog
	 * serving the request or on any other blog it belongs to, or through a role granted
	 * in this save. A new account with no role named gets the site's default role.
	 *
	 * The other blogs count because a password is the installation's, not the blog's:
	 * core sends every reset link to the main site and Network Admin edits accounts in
	 * its context, so the blog serving the save is often one the account does not
	 * administer.
	 *
	 * @param int      $user_id 0 for an account not created yet.
	 * @param string[] $roles   Roles granted in the same save.
	 */
	public static function covers( int $user_id, array $roles, string $capability ): bool {
		if ( $user_id <= 0 && array() === $roles ) {
			$roles = array( (string) get_option( 'default_role', 'subscriber' ) );
		}

		foreach ( $roles as $role ) {
			$object = get_role( $role );
			if ( null !== $object && $object->has_cap( $capability ) ) {
				return true;
			}
		}

		if ( $user_id <= 0 ) {
			return false;
		}

		if ( user_can( $user_id, $capability ) ) {
			return true;
		}

		if ( ! is_multisite() ) {
			return false;
		}

		return is_super_admin( $user_id ) || self::can_on_another_blog( $user_id, $capability );
	}

	/**
	 * Whether core will let the caller grant these roles in this REST save — the same two
	 * rules the users controller applies later: an update naming roles needs
	 * `promote_user` on that account (`update_item_permissions_check()`), and every role
	 * named must be one the caller may hand out (`check_role_update()`, via
	 * `get_editable_roles()`). Either refusal fails the whole request, so nothing would be
	 * saved and nothing is worth judging. No roles named is always fine.
	 *
	 * @param string[] $roles
	 */
	public static function may_grant( int $user_id, array $roles ): bool {
		if ( array() === $roles ) {
			return true;
		}

		if ( $user_id > 0 && ! current_user_can( 'promote_user', $user_id ) ) {
			return false;
		}

		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$editable = get_editable_roles();
		foreach ( $roles as $role ) {
			if ( empty( $editable[ $role ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the account holds the capability on a blog of the network other than the
	 * current one. Each blog is read switched into it, so its own role definitions apply.
	 * On single-site the account's one blog is the current one, so nothing is switched.
	 * Shared with {@see NewDeviceAlert::is_administrator()}: one answer to "administers
	 * some blog of the network".
	 */
	public static function can_on_another_blog( int $user_id, string $capability ): bool {
		$current = get_current_blog_id();

		foreach ( array_keys( get_blogs_of_user( $user_id ) ) as $blog_id ) {
			if ( (int) $blog_id === $current ) {
				continue;
			}

			switch_to_blog( (int) $blog_id );
			try {
				$can = user_can( $user_id, $capability );
			} finally {
				restore_current_blog();
			}

			if ( $can ) {
				return true;
			}
		}

		return false;
	}
}
