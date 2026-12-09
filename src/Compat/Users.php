<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- The parameters state core's signature; the arguments are forwarded as the caller gave them.

/**
 * User functions, called through the names the plugin has always used.
 *
 * Every function here is in core, on a single site and on a network, from the supported
 * minimum (WordPress 6.2), so each method is a direct call with the caller's arguments
 * forwarded as given.
 */
final class Users {

	/**
	 * Core's get_user_count() (on a single site from 6.0).
	 *
	 * @param int|null $network_id Network ID; null for the current one.
	 * @return int Number of users, or -1 if not counted.
	 */
	public static function count( $network_id = null ) {
		return get_user_count( ...func_get_args() );
	}

	/**
	 * Core's wp_is_large_user_count() (6.0).
	 *
	 * @param int|null $network_id Network ID; null for the current one.
	 * @return bool Whether the installation has more than 10,000 users.
	 */
	public static function is_large_count( $network_id = null ) {
		return wp_is_large_user_count( ...func_get_args() );
	}

	/**
	 * Core's switch_to_user_locale() (6.2).
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether the locale was switched.
	 */
	public static function switch_locale( $user_id ) {
		return switch_to_user_locale( $user_id );
	}
}
