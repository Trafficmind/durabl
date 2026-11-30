<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Lifecycle\NetworkSites;

defined( 'ABSPATH' ) || exit;

/**
 * The accounts that can work in wp-admin: the targets of the quick actions. Shop
 * customers and subscribers are left out.
 *
 * An account counts when one of its roles, on any blog of this network, grants a
 * capability WooCommerce lets into wp-admin (`edit_posts`, `manage_woocommerce`,
 * `view_admin_dashboard`), and every super administrator counts. A capability granted
 * to a single account rather than through a role is not seen.
 */
class AdminAccounts {

	public const ADMIN_CAPS = array( 'edit_posts', 'manage_woocommerce', 'view_admin_dashboard' );

	/**
	 * Ids of the admin accounts, optionally narrowed to some roles. `null` when the
	 * network is too large to walk.
	 *
	 * @param string[] $roles Only these roles, or every admin role when empty.
	 * @return int[]|null
	 */
	public function ids( array $roles = array() ): ?array {
		$ids = array();

		$walked = NetworkSites::each_blog(
			function ( int $blog_id ) use ( $roles, &$ids ): void {
				$admin_roles = $this->admin_roles();
				if ( array() !== $roles ) {
					$admin_roles = array_values( array_intersect( $admin_roles, $roles ) );
				}
				if ( array() === $admin_roles ) {
					return;
				}

				$found = get_users(
					array(
						'blog_id'  => $blog_id,
						'role__in' => $admin_roles,
						'fields'   => 'ID',
					)
				);
				foreach ( $found as $id ) {
					$ids[ (int) $id ] = true;
				}
			},
			'quick_actions'
		);

		if ( null === $walked ) {
			return null;
		}

		// A super administrator holds every capability whatever their roles say.
		if ( is_multisite() && ( array() === $roles || in_array( 'administrator', $roles, true ) ) ) {
			foreach ( get_super_admins() as $login ) {
				$user = get_user_by( 'login', $login );
				if ( $user instanceof \WP_User ) {
					$ids[ (int) $user->ID ] = true;
				}
			}
		}

		$ids = array_keys( $ids );
		sort( $ids );

		return $ids;
	}

	/**
	 * Roles of the current blog that open wp-admin.
	 *
	 * @return string[]
	 */
	public function admin_roles(): array {
		$roles = array();
		foreach ( wp_roles()->role_objects as $name => $role ) {
			foreach ( self::ADMIN_CAPS as $cap ) {
				if ( $role->has_cap( $cap ) ) {
					$roles[] = (string) $name;
					break;
				}
			}
		}

		return $roles;
	}

	/**
	 * The admin roles as the role picker lists them: name and translated label, from every
	 * blog of this network — a role a plugin adds on one subsite only is still a role
	 * `ids()` finds accounts in. Past a network too large to walk, the current blog's.
	 *
	 * @return array<int, array{role: string, name: string}>
	 */
	public function role_choices(): array {
		$labels  = array();
		$collect = function () use ( &$labels ): void {
			$names = wp_roles()->role_names;
			foreach ( $this->admin_roles() as $role ) {
				if ( ! isset( $labels[ $role ] ) ) {
					$labels[ $role ] = (string) ( $names[ $role ] ?? $role );
				}
			}
		};

		if ( null === NetworkSites::each_blog( $collect, 'quick_actions' ) ) {
			$collect();
		}

		$choices = array();
		foreach ( $labels as $role => $label ) {
			$choices[] = array(
				// @phpstan-ignore cast.useless (a numeric role name is an int array key at runtime.)
				'role' => (string) $role,
				'name' => translate_user_role( $label ),
			);
		}

		return $choices;
	}
}
