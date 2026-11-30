<?php

namespace Durabl\Plugin\Compat;

use WP_Error;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Functions the REST layer and its pre-5.6 schema validator ({@see RestSchema}) call
 * that WordPress 4.7 lacks.
 *
 * Each method calls core's function where it exists and otherwise runs core's own
 * body, copied from the release named in its docblock as WordPress 6.8 has it and
 * changed only where it reaches for something older releases lack.
 */
final class Rest {

	/**
	 * WordPress 5.7's rest_convert_error_to_response(), as in 6.8.
	 *
	 * One change: WP_Error::get_all_error_data() is 5.6's, and before it a WP_Error
	 * held one data value per code, so each code's data is read with
	 * get_error_data( $code ) and no `additional_data` can exist. The codes and
	 * messages are read through the methods rather than the `errors` property,
	 * which yields the same pairs in the same order.
	 *
	 * @param WP_Error $error The error to convert.
	 * @return WP_REST_Response
	 */
	public static function convert_error_to_response( $error ) {
		if ( function_exists( 'rest_convert_error_to_response' ) ) {
			return rest_convert_error_to_response( $error );
		}

		$status = 500;
		foreach ( $error->get_error_codes() as $code ) {
			$error_data = $error->get_error_data( $code );
			if ( is_array( $error_data ) && isset( $error_data['status'] ) ) {
				$status = $error_data['status'];
			}
		}

		$errors = array();

		foreach ( $error->get_error_codes() as $code ) {
			$last_data = $error->get_error_data( $code );

			foreach ( $error->get_error_messages( $code ) as $message ) {
				$errors[] = array(
					'code'    => $code,
					'message' => $message,
					'data'    => $last_data,
				);
			}
		}

		$data = $errors[0];
		if ( count( $errors ) > 1 ) {
			// Remove the primary error.
			array_shift( $errors );
			$data['additional_errors'] = $errors;
		}

		return new WP_REST_Response( $data, $status );
	}

	/**
	 * WordPress 5.4's rest_parse_hex_color(), as in 6.8.
	 *
	 * @param string $color 3 or 6 digit hex color (with #).
	 * @return string|false Color value on success, false on failure.
	 */
	public static function parse_hex_color( $color ) {
		if ( function_exists( 'rest_parse_hex_color' ) ) {
			return rest_parse_hex_color( $color );
		}

		$regex = '|^#([A-Fa-f0-9]{3}){1,2}$|';
		if ( 1 !== preg_match( $regex, $color, $matches ) ) {
			return false;
		}

		return $color;
	}

	/**
	 * WordPress 5.1's wp_parse_list(), as in 6.8.
	 *
	 * Changed: a preg_split() failure answers an empty list, where core returns the
	 * false it got. This pattern raises no PCRE error, so it does not happen.
	 *
	 * @param array<mixed>|string $input_list List of values.
	 * @return array<mixed> Array of values.
	 */
	public static function parse_list( $input_list ) {
		if ( function_exists( 'wp_parse_list' ) ) {
			return wp_parse_list( $input_list );
		}

		if ( ! is_array( $input_list ) ) {
			$values = preg_split( '/[\s,]+/', $input_list, -1, PREG_SPLIT_NO_EMPTY );

			return false === $values ? array() : $values;
		}

		// Validate all entries of the list are scalar.
		$input_list = array_filter( $input_list, 'is_scalar' );

		return $input_list;
	}

	/**
	 * WordPress 4.9's wp_is_uuid(), as in 6.8.
	 *
	 * @param mixed    $uuid    UUID to check.
	 * @param int|null $version The UUID version to accept: null for any, otherwise only 4.
	 * @return bool Whether the string is a valid UUID.
	 */
	public static function is_uuid( $uuid, $version = null ) {
		if ( function_exists( 'wp_is_uuid' ) ) {
			return wp_is_uuid( ...func_get_args() );
		}

		if ( ! is_string( $uuid ) ) {
			return false;
		}

		if ( is_numeric( $version ) ) {
			if ( 4 !== (int) $version ) {
				_doing_it_wrong( 'wp_is_uuid', __( 'Only UUID V4 is supported at this time.', 'durabl' ), '4.9.0' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- _doing_it_wrong() message exactly as core passes it.
				return false;
			}
			$regex = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';
		} else {
			$regex = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
		}

		return (bool) preg_match( $regex, $uuid );
	}
}
