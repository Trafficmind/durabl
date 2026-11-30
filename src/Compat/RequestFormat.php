<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Request format checks newer than WordPress 4.7.
 *
 * Each method calls core's function where it exists and otherwise runs core's own
 * body, copied from the release named in its docblock as WordPress 6.8 has it.
 */
final class RequestFormat {

	// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- core's bodies read $_SERVER exactly as core does.

	/**
	 * WordPress 5.6's wp_is_json_media_type(), as in 6.8.
	 *
	 * @param string $media_type A Content-Type or Accept header value.
	 * @return bool
	 */
	public static function is_json_media_type( $media_type ) {
		static $cache = array();

		if ( function_exists( 'wp_is_json_media_type' ) ) {
			return wp_is_json_media_type( $media_type );
		}

		if ( ! isset( $cache[ $media_type ] ) ) {
			$cache[ $media_type ] = (bool) preg_match( '/(^|\s|,)application\/([\w!#\$&-\^\.\+]+\+)?json(\+oembed)?($|\s|;|,)/i', $media_type );
		}

		return $cache[ $media_type ];
	}

	/**
	 * WordPress 5.0's wp_is_json_request(), as in 6.8.
	 *
	 * @return bool Whether the request accepts or carries JSON.
	 */
	public static function is_json_request() {
		if ( function_exists( 'wp_is_json_request' ) ) {
			return wp_is_json_request();
		}

		if ( isset( $_SERVER['HTTP_ACCEPT'] ) && self::is_json_media_type( $_SERVER['HTTP_ACCEPT'] ) ) {
			return true;
		}

		if ( isset( $_SERVER['CONTENT_TYPE'] ) && self::is_json_media_type( $_SERVER['CONTENT_TYPE'] ) ) {
			return true;
		}

		return false;
	}

	/**
	 * WordPress 5.2's wp_is_xml_request(), as in 6.8.
	 *
	 * @return bool Whether the request accepts or carries XML.
	 */
	public static function is_xml_request() {
		if ( function_exists( 'wp_is_xml_request' ) ) {
			return wp_is_xml_request();
		}

		$accepted = array(
			'text/xml',
			'application/rss+xml',
			'application/atom+xml',
			'application/rdf+xml',
			'text/xml+oembed',
			'application/xml+oembed',
		);

		if ( isset( $_SERVER['HTTP_ACCEPT'] ) ) {
			foreach ( $accepted as $type ) {
				if ( Str::contains( $_SERVER['HTTP_ACCEPT'], $type ) ) {
					return true;
				}
			}
		}

		if ( isset( $_SERVER['CONTENT_TYPE'] ) && in_array( $_SERVER['CONTENT_TYPE'], $accepted, true ) ) {
			return true;
		}

		return false;
	}

	// phpcs:enable
}
