<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * UTF-8 checks for the request path, where mbstring cannot be assumed: WordPress
 * does not require it, and an undefined `mb_*` call there is an `\Error` the
 * recorder swallows — every row lost in silence rather than a visible fatal.
 */
final class Utf8 {

	/** Whether $value is valid UTF-8, via PCRE's own check (`mb_check_encoding()` without mbstring). */
	public static function valid( string $value ): bool {
		return 1 === preg_match( '//u', $value );
	}

	/**
	 * $value cut to at most $max_bytes without splitting a multibyte character —
	 * `mb_strcut()`'s answer for valid UTF-8, one implementation whether or not
	 * mbstring is loaded.
	 */
	public static function cut( string $value, int $max_bytes ): string {
		if ( strlen( $value ) <= $max_bytes ) {
			return $value;
		}

		$cut = (string) substr( $value, 0, $max_bytes );
		// A lead byte followed by fewer continuation bytes than it announces is a split character.
		if ( 1 === preg_match( '/[\xC0-\xF7][\x80-\xBF]{0,2}$/', $cut, $tail ) ) {
			$lead   = ord( $tail[0][0] );
			$length = $lead >= 0xF0 ? 4 : ( $lead >= 0xE0 ? 3 : 2 );
			if ( strlen( $tail[0] ) < $length ) {
				$cut = (string) substr( $cut, 0, -strlen( $tail[0] ) );
			}
		}

		return $cut;
	}

	/**
	 * $value as text a log may store: invalid bytes replaced with U+FFFD and control
	 * characters removed. Tags stay — a log has to show what was sent, and every
	 * screen escapes on output.
	 */
	public static function clean( string $value ): string {
		if ( ! self::valid( $value ) ) {
			$value = (string) preg_replace_callback(
				'/([\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})|./s',
				static function ( array $found ): string {
					// The first alternative's group is absent when the second one matched.
					return isset( $found[1] ) ? $found[1] : "\u{FFFD}";
				},
				$value
			);
		}

		return (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
	}

	/**
	 * Valid UTF-8 $value with every character past the Basic Multilingual Plane
	 * (four bytes: an emoji) replaced with U+FFFD, for a column whose charset may be
	 * the 3-byte `utf8` — there `wpdb` refuses the whole statement for one such character.
	 */
	public static function bmp( string $value ): string {
		return (string) preg_replace( '/[\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", $value );
	}
}
