<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * PHP 8.0's string functions, for every PHP and WordPress the plugin supports.
 *
 * Each method calls PHP's function where it exists (PHP 8.0+, or WordPress 5.9+,
 * which polyfills them) and otherwise runs the same body WordPress's polyfill does.
 */
final class Str {

	/**
	 * PHP 8.0's str_contains().
	 *
	 * @param string $haystack The string to search in.
	 * @param string $needle   The substring to search for.
	 * @return bool
	 */
	public static function contains( $haystack, $needle ) {
		if ( function_exists( 'str_contains' ) ) {
			return str_contains( $haystack, $needle );
		}

		if ( '' === $needle ) {
			return true;
		}

		return false !== strpos( $haystack, $needle );
	}

	/**
	 * PHP 8.0's str_starts_with().
	 *
	 * @param string $haystack The string to search in.
	 * @param string $needle   The substring to search for.
	 * @return bool
	 */
	public static function starts_with( $haystack, $needle ) {
		if ( function_exists( 'str_starts_with' ) ) {
			return str_starts_with( $haystack, $needle );
		}

		if ( '' === $needle ) {
			return true;
		}

		return 0 === strpos( $haystack, $needle );
	}

	/**
	 * PHP 8.0's str_ends_with().
	 *
	 * @param string $haystack The string to search in.
	 * @param string $needle   The substring to search for.
	 * @return bool
	 */
	public static function ends_with( $haystack, $needle ) {
		if ( function_exists( 'str_ends_with' ) ) {
			return str_ends_with( $haystack, $needle );
		}

		if ( '' === $haystack ) {
			return '' === $needle;
		}

		$len = strlen( $needle );

		return substr( $haystack, -$len, $len ) === $needle;
	}
}
