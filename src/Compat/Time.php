<?php

namespace Durabl\Plugin\Compat;

use DateTimeZone;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- The parameters state core's signature; the arguments are forwarded as the caller gave them.

/**
 * Date and time zone functions, called through the names the plugin has always used.
 *
 * Every function here is in core from before the supported minimum (WordPress 6.2), so
 * each method is a direct call with the caller's arguments forwarded as given.
 */
final class Time {

	/**
	 * Core's wp_timezone_string() (5.3).
	 *
	 * @return string PHP timezone name or a ±HH:MM offset.
	 */
	public static function timezone_string() {
		return wp_timezone_string();
	}

	/**
	 * Core's wp_timezone() (5.3).
	 *
	 * @return DateTimeZone The site's timezone.
	 */
	public static function timezone() {
		return wp_timezone();
	}

	/**
	 * Core's wp_date() (5.3).
	 *
	 * @param string            $format    PHP date format.
	 * @param int|null          $timestamp Unix timestamp. Defaults to now.
	 * @param DateTimeZone|null $timezone  Timezone to output in. Defaults to the site's.
	 * @return string|false The date, or false for a non-numeric timestamp.
	 */
	public static function date( $format, $timestamp = null, $timezone = null ) {
		return wp_date( ...func_get_args() );
	}
}
