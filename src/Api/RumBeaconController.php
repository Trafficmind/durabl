<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Service\MetricLogService;
use Durabl\Plugin\Http\Request;

defined( 'ABSPATH' ) || exit;

/**
 * Public REST endpoint that receives RUM beacon payloads from the JS collector.
 *
 * Route: POST durabl/v1/rum-beacon
 * Auth: public (no manage_options required — called from unauthenticated browser contexts).
 *
 * Accepts two event types:
 *   eventType=1 — Navigation Timing V2 via timingsV2 object
 *   eventType=3 — Core Web Vitals (LCP, INP, CLS) via vitals objects
 *
 * Both events share the same requestId and are merged into a single row in
 * durabl_metric_logs via INSERT IGNORE + UPDATE in the repository layer.
 */
class RumBeaconController extends RestController {

	/** @var MetricLogService */
	private $service;

	public function __construct( MetricLogService $service ) {
		parent::__construct();
		$this->service = $service;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/rum-beacon',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		if ( strlen( $request->get_body() ) > 10000 ) {
			return new \WP_REST_Response( null, 204 );
		}

		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			return new \WP_REST_Response( null, 204 );
		}

		$ip         = Request::instance()->get_ip();
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		$this->service->handle_beacon( $payload, $ip, $user_agent );

		return new \WP_REST_Response( null, 204 );
	}
}
