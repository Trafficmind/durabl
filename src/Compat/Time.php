<?php

namespace Durabl\Plugin\Compat;

use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Date and time zone functions newer than WordPress 4.7.
 *
 * Each method calls core's function where it exists and otherwise runs core's own
 * body, copied from the release named in its docblock as WordPress 6.8 has it.
 */
final class Time {

	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's bodies fire core's own hooks.

	/**
	 * WordPress 5.3's wp_timezone_string(), as in 6.8.
	 *
	 * @return string PHP timezone name or a ±HH:MM offset.
	 */
	public static function timezone_string() {
		if ( function_exists( 'wp_timezone_string' ) ) {
			return wp_timezone_string();
		}

		$timezone_string = get_option( 'timezone_string' );

		if ( (bool) $timezone_string ) {
			return $timezone_string;
		}

		$offset  = (float) get_option( 'gmt_offset' );
		$hours   = (int) $offset;
		$minutes = ( $offset - $hours );

		$sign      = ( $offset < 0 ) ? '-' : '+';
		$abs_hour  = abs( $hours );
		$abs_mins  = abs( $minutes * 60 );
		$tz_offset = sprintf( '%s%02d:%02d', $sign, $abs_hour, $abs_mins );

		return $tz_offset;
	}

	/**
	 * WordPress 5.3's wp_timezone(), as in 6.8.
	 *
	 * @return DateTimeZone The site's timezone.
	 */
	public static function timezone() {
		if ( function_exists( 'wp_timezone' ) ) {
			return wp_timezone();
		}

		return new DateTimeZone( self::timezone_string() );
	}

	/**
	 * WordPress 5.3's wp_date(), as in 6.8.
	 *
	 * Three changes. wp_maybe_decline_date() is called with the date alone: its
	 * `$format` parameter arrived in 5.4, so on the releases this body runs on the
	 * function reads only the date, as it always did there. A timestamp date_create()
	 * cannot read returns false, the documented failure, where core calls a method on
	 * the false it got. The weekday number is passed to get_weekday() as an int, which
	 * indexes the same entry as the digit string core passes.
	 *
	 * @param string            $format    PHP date format.
	 * @param int|null          $timestamp Unix timestamp. Defaults to now.
	 * @param DateTimeZone|null $timezone  Timezone to output in. Defaults to the site's.
	 * @return string|false The date, or false for a non-numeric timestamp.
	 */
	public static function date( $format, $timestamp = null, $timezone = null ) {
		/** @var \WP_Locale|null $wp_locale */
		global $wp_locale;

		if ( function_exists( 'wp_date' ) ) {
			return wp_date( ...func_get_args() );
		}

		if ( null === $timestamp ) {
			$timestamp = time();
		} elseif ( ! is_numeric( $timestamp ) ) {
			return false;
		}

		if ( ! (bool) $timezone ) {
			$timezone = self::timezone();
		}

		$datetime = date_create( '@' . $timestamp );
		if ( false === $datetime ) {
			return false;
		}
		$datetime->setTimezone( $timezone );

		if ( empty( $wp_locale->month ) || empty( $wp_locale->weekday ) ) {
			$date = $datetime->format( $format );
		} else {
			// We need to unpack shorthand `r` format because it has parts that might be localized.
			$format = (string) preg_replace( '/(?<!\\\\)r/', DATE_RFC2822, $format );

			$new_format    = '';
			$format_length = strlen( $format );
			$month         = $wp_locale->get_month( $datetime->format( 'm' ) );
			$weekday       = $wp_locale->get_weekday( (int) $datetime->format( 'w' ) );

			for ( $i = 0; $i < $format_length; $i++ ) {
				switch ( $format[ $i ] ) {
					case 'D':
						$new_format .= addcslashes( $wp_locale->get_weekday_abbrev( $weekday ), '\\A..Za..z' );
						break;
					case 'F':
						$new_format .= addcslashes( $month, '\\A..Za..z' );
						break;
					case 'l':
						$new_format .= addcslashes( $weekday, '\\A..Za..z' );
						break;
					case 'M':
						$new_format .= addcslashes( $wp_locale->get_month_abbrev( $month ), '\\A..Za..z' );
						break;
					case 'a':
						// @phpstan-ignore argument.type (format( 'a' ) gives 'am' or 'pm'; narrowing it here would rewrite core's body.)
						$new_format .= addcslashes( $wp_locale->get_meridiem( $datetime->format( 'a' ) ), '\\A..Za..z' );
						break;
					case 'A':
						// @phpstan-ignore argument.type (format( 'A' ) gives 'AM' or 'PM'; narrowing it here would rewrite core's body.)
						$new_format .= addcslashes( $wp_locale->get_meridiem( $datetime->format( 'A' ) ), '\\A..Za..z' );
						break;
					case '\\':
						$new_format .= $format[ $i ];

						// If character follows a slash, we add it without translating.
						if ( $i < $format_length ) {
							$new_format .= $format[ ++$i ];
						}
						break;
					default:
						$new_format .= $format[ $i ];
						break;
				}
			}

			$date = $datetime->format( $new_format );
			$date = wp_maybe_decline_date( $date );
		}

		/** This filter is documented in wp-includes/functions.php (WordPress 5.3+). */
		$date = apply_filters( 'wp_date', $date, $format, $timestamp, $timezone );

		return $date;
	}

	// phpcs:enable
}
