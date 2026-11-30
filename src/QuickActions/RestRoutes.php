<?php

namespace Durabl\Plugin\QuickActions;

defined( 'ABSPATH' ) || exit;

/**
 * Calls the plugin's own REST routes from PHP, the way the admin UI does: validated,
 * authorised as the current administrator and with the same side effects as the screen.
 */
class RestRoutes {

	private const NAMESPACE_PATH = '/durabl/v1';

	/**
	 * Run one request through the REST server. A GET takes `$params` as its query, any
	 * other method as a JSON body (routes reading `get_json_params()` see it too).
	 *
	 * @param array<string, mixed> $params
	 * @return array<mixed>|\WP_Error
	 */
	public function call( string $method, string $path, array $params = array() ) {
		$request = new \WP_REST_Request( $method, self::NAMESPACE_PATH . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} elseif ( array() !== $params ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		$response = rest_do_request( $request );
		if ( $response->is_error() ) {
			$error = $response->as_error();
			if ( null !== $error ) {
				return $error;
			}
		}

		// Through JSON, as the admin UI receives it: a route may answer with models, which
		// only become arrays when they are encoded.
		$data = json_decode( (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ) ), true );

		return is_array( $data ) ? $data : array();
	}
}
