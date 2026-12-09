<?php

namespace Durabl\Plugin\Compat;

use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * REST helper functions, called through the names the plugin has always used.
 *
 * Every function here is in core from before the supported minimum (WordPress 6.2), so
 * each method is a direct call with the caller's arguments forwarded as given.
 */
final class Rest {

	/**
	 * Core's rest_convert_error_to_response() (5.7).
	 *
	 * @param WP_Error $error The error to convert.
	 * @return WP_REST_Response
	 */
	public static function convert_error_to_response( $error ) {
		return rest_convert_error_to_response( $error );
	}
}
