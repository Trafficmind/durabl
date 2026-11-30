<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * The mbstring functions newer than PHP 7.1, and a UTF-8 fallback where mbstring is missing.
 */
final class Mb {

	/**
	 * PHP 7.2's mb_scrub(): every byte sequence invalid in the encoding becomes the
	 * mbstring substitute character. Below 7.2 this runs PHP's own implementation,
	 * which is exactly this conversion from the encoding to itself.
	 *
	 * Without the mbstring extension, UTF-8 (the default there) is scrubbed in PHP
	 * ({@see self::scrub_utf8()}); a string in any other encoding is returned unchanged.
	 *
	 * @param string      $str      The string to scrub.
	 * @param string|null $encoding The encoding; null for mbstring's internal encoding.
	 * @return string
	 */
	public static function scrub( $str, $encoding = null ) {
		if ( function_exists( 'mb_scrub' ) ) {
			return mb_scrub( ...func_get_args() ); // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.mb_scrubFound -- behind function_exists().
		}

		if ( ! function_exists( 'mb_convert_encoding' ) ) {
			return null === $encoding || 'UTF-8' === strtoupper( $encoding ) || 'UTF8' === strtoupper( $encoding )
				? self::scrub_utf8( $str )
				: (string) $str;
		}

		$encoding = null === $encoding ? mb_internal_encoding() : $encoding;

		return (string) mb_convert_encoding( $str, $encoding, $encoding );
	}

	/**
	 * Replaces every byte sequence that is not well-formed UTF-8 (a truncated or overlong
	 * sequence, a lone continuation byte, a surrogate code point, a value above U+10FFFF)
	 * with "?", mbstring's substitute character. Needs no extension.
	 *
	 * @param string $str The string to scrub.
	 * @return string
	 */
	public static function scrub_utf8( $str ) {
		$valid = '[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
			. '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}';

		// Each match is a valid sequence (kept) or one invalid byte (replaced), left to right.
		return (string) preg_replace_callback(
			'/(' . $valid . ')|[\x80-\xFF]/',
			static function ( $found ) {
				return isset( $found[1] ) ? $found[0] : '?';
			},
			(string) $str
		);
	}
}
