<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Request format checks, called through the names the plugin has always used.
 *
 * Every function here is in core from before the supported minimum (WordPress 6.2), so
 * each method is a direct call.
 */
final class RequestFormat {

	/**
	 * Core's wp_is_json_media_type() (5.6).
	 *
	 * @param string $media_type A Content-Type or Accept header value.
	 * @return bool
	 */
	public static function is_json_media_type( $media_type ) {
		return wp_is_json_media_type( $media_type );
	}

	/**
	 * Core's wp_is_json_request() (5.0).
	 *
	 * @return bool Whether the request accepts or carries JSON.
	 */
	public static function is_json_request() {
		return wp_is_json_request();
	}

	/**
	 * Core's wp_is_xml_request() (5.2).
	 *
	 * @return bool Whether the request accepts or carries XML.
	 */
	public static function is_xml_request() {
		return wp_is_xml_request();
	}
}
