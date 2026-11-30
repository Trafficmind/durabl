<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * User functions newer than WordPress 4.7, or defined on multisite only before 6.0.
 *
 * Each method calls core's function where it exists and otherwise runs core's own
 * body, copied from the release named in its docblock as WordPress 6.8 has it and
 * changed only where it reaches for something older releases lack.
 */
final class Users {

	// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- _doing_it_wrong() messages exactly as core passes them.

	/**
	 * WordPress 6.0's get_user_count(), as in 6.8.
	 *
	 * Before 6.0 the function exists on multisite only (ms-functions.php), so this
	 * body runs on a single site. Nothing there maintains `user_count` before 6.0,
	 * so it answers -1 — the same "not counted yet" a 6.0+ site gives until core
	 * first stamps the option, and what the plugin's callers already handle.
	 *
	 * @param int|null $network_id Network ID; null for the current one.
	 * @return int Number of users, or -1 if not counted.
	 */
	public static function count( $network_id = null ) {
		if ( function_exists( 'get_user_count' ) ) {
			return get_user_count( ...func_get_args() );
		}

		if ( ! is_multisite() && null !== $network_id ) {
			_doing_it_wrong(
				'get_user_count',
				sprintf(
					/* translators: %s: $network_id */
					__( 'Unable to pass %s if not using multisite.', 'durabl' ),
					'<code>$network_id</code>'
				),
				'6.0.0'
			);
		}

		return (int) get_network_option( $network_id, 'user_count', -1 );
	}

	/**
	 * WordPress 6.0's wp_is_large_user_count(), as in 6.8.
	 *
	 * @param int|null $network_id Network ID; null for the current one.
	 * @return bool Whether the installation has more than 10,000 users.
	 */
	public static function is_large_count( $network_id = null ) {
		if ( function_exists( 'wp_is_large_user_count' ) ) {
			return wp_is_large_user_count( ...func_get_args() );
		}

		if ( ! is_multisite() && null !== $network_id ) {
			_doing_it_wrong(
				'wp_is_large_user_count',
				sprintf(
					/* translators: %s: $network_id */
					__( 'Unable to pass %s if not using multisite.', 'durabl' ),
					'<code>$network_id</code>'
				),
				'6.0.0'
			);
		}

		$count = self::count( $network_id );

		/** This filter is documented in wp-includes/user.php (WordPress 6.0+). */
		return apply_filters( 'wp_is_large_user_count', $count > 10000, $count, $network_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook.
	}

	/**
	 * WordPress 6.2's switch_to_user_locale(), as in 6.8.
	 *
	 * One change: WP_Locale_Switcher::switch_to_user_locale() is 6.2's too, so this
	 * body switches to the account's locale with switch_to_locale() (4.7). What it
	 * does not carry is the user ID 6.2 records beside the locale, which only
	 * determine_locale() and the `change_locale` listeners of 6.2+ read; the
	 * translations loaded are the same.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether the locale was switched.
	 */
	public static function switch_locale( $user_id ) {
		global $wp_locale_switcher;

		if ( function_exists( 'switch_to_user_locale' ) ) {
			return switch_to_user_locale( $user_id );
		}

		if ( ! $wp_locale_switcher ) {
			return false;
		}

		return $wp_locale_switcher->switch_to_locale( get_user_locale( $user_id ) );
	}

	// phpcs:enable
}
