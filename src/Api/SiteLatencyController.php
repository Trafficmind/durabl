<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Service\SiteLatencyService;

defined( 'ABSPATH' ) || exit;

/**
 * Round trip from visitor countries to this blog's own server and to the edge
 * (`GET /site-latency?countries=CA,DE`), whatever the plan. The host measured
 * is the current blog's `home_url()`. Network-scoped: its screens
 * are the network-only Dashboard and CDN page, and every read spends the
 * installation's probe budget.
 */
class SiteLatencyController extends RestController {
	use MapsApiException;

	/** @var SiteLatencyService */
	private $service;

	public function __construct( SiteLatencyService $service ) {
		parent::__construct();
		$this->rest_base = 'site-latency';
		$this->service   = $service;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_latency' ),
					'permission_callback' => $this->require_all( Scope::requires( Scope::NETWORK ) ),
					'args'                => array(
						'countries' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'refresh'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
	}

	/**
	 * Return the round trip per requested country.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_latency( \WP_REST_Request $request ) {
		$countries = explode( ',', (string) $request->get_param( 'countries' ) );

		try {
			return new \WP_REST_Response( $this->service->for_countries( $countries, (bool) $request->get_param( 'refresh' ) ), 200 );
		} catch ( ApiException $e ) {
			return $this->api_error( $e, 'site_latency_failed', 'Site latency' );
		}
	}
}
