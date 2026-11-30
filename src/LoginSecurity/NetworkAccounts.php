<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

/**
 * Which accounts belong to the current network, for the screens that act on accounts
 * read from the installation-wide user tables (Login Security → Activity → Logged-in
 * users).
 *
 * On an installation with several networks the user tables are shared, while a network
 * administrator governs only their own network. An account belongs to this network when
 * it holds a role on one of the network's blogs, or is one of its super administrators —
 * the same membership {@see \Durabl\Plugin\QuickActions\AdminAccounts} reads, for every
 * role rather than the admin ones. It is checked per account, from the capability keys of
 * the account's own user meta, so the cost follows the accounts asked about and not the
 * size of the network. With one network every account belongs to it.
 */
final class NetworkAccounts {

	/**
	 * The ids of `$user_ids` that belong to this network, in their order.
	 *
	 * @param int[] $user_ids
	 * @return int[]
	 */
	public static function of_network( array $user_ids ): array {
		if ( array() === $user_ids || ! BlogScope::multi_network() ) {
			return $user_ids;
		}

		global $wpdb;

		cache_users( $user_ids );
		$super_admins = get_super_admins();
		$pattern      = '/^' . preg_quote( (string) $wpdb->base_prefix, '/' ) . '(?:(\d+)_)?capabilities$/';

		$blogs_of = array();
		$blogs    = array();
		foreach ( $user_ids as $user_id ) {
			$blogs_of[ $user_id ] = array();
			$meta                 = get_user_meta( $user_id );
			foreach ( array_keys( is_array( $meta ) ? $meta : array() ) as $key ) {
				// Core's own reading of a role key (`get_blogs_of_user()`): the main blog's has no number.
				if ( 1 === preg_match( $pattern, (string) $key, $match ) ) {
					$blog_id                          = '' !== ( $match[1] ?? '' ) ? (int) $match[1] : 1;
					$blogs_of[ $user_id ][ $blog_id ] = true;
					$blogs[ $blog_id ]                = true;
				}
			}
		}

		$ours = array() === $blogs ? array() : array_flip(
			array_map(
				'intval',
				(array) get_sites(
					array(
						'site__in'   => array_keys( $blogs ),
						'network_id' => get_current_network_id(),
						'fields'     => 'ids',
						'number'     => count( $blogs ),
					)
				)
			)
		);

		$members = array();
		foreach ( $user_ids as $user_id ) {
			if ( array() !== array_intersect_key( $blogs_of[ $user_id ], $ours ) ) {
				$members[] = $user_id;
				continue;
			}

			$user = get_userdata( $user_id );
			if ( $user instanceof \WP_User && in_array( $user->user_login, $super_admins, true ) ) {
				$members[] = $user_id;
			}
		}

		return $members;
	}

	/** Whether one account belongs to this network ({@see self::of_network()}). */
	public static function belongs( int $user_id ): bool {
		return array() !== self::of_network( array( $user_id ) );
	}
}
