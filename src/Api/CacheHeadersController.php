<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\CacheHeaders\CacheHeaderSettings;
use Durabl\Plugin\Service\CacheHeadersService;
use Durabl\Plugin\Service\RemoteZoneService;

defined( 'ABSPATH' ) || exit;

/**
 * Caching → Configuration → Page caching: `GET`/`PUT /cache-headers` and
 * `POST /cache-headers/edge-rule`.
 *
 * Network-scoped on every route, reads included — one answer for every blog, on a
 * page registered in the network admin only. The settings pair carries no `caching`
 * condition: the header itself is sent only with the add-on and a linked zone
 * ({@see \Durabl\Plugin\CacheHeaders\CacheHeaders::register_hooks()}), so without
 * them the stored settings do nothing. The edge rule writes the zone, so it carries
 * the entitlement like every other rule route.
 */
class CacheHeadersController extends RestController {

	use MapsRemoteResult;

	/** @var CacheHeadersService */
	private $service;

	public function __construct( CacheHeadersService $service, RemoteZoneService $remote ) {
		parent::__construct();
		$this->rest_base = 'cache-headers';
		$this->service   = $service;
		$this->remote    = $remote;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );
		$caching = $this->require_all( Scope::requires( Scope::NETWORK ), AccessGate::require_feature( FeaturesState::CACHING ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $network,
					'args'                => $this->update_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/edge-rule',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'ensure_edge_rule' ),
					'permission_callback' => $caching,
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->get(), 200 );
	}

	/**
	 * Partial update: any of the settings' fields.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$changes = array();
		foreach ( array_keys( CacheHeaderSettings::defaults() ) as $field ) {
			$value = $request->get_param( $field );
			if ( null !== $value ) {
				$changes[ $field ] = $value;
			}
		}

		$result = $this->service->update( $changes );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Create our edge rule, or switch it on, or return it. Takes no body: the rule's
	 * expression and parameters are the server's constants.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ensure_edge_rule( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_error( $this->service->ensure_edge_rule(), 'cache_headers:edge_rule' );
	}

	/**
	 * The update schema. The service validates the same rules again
	 * ({@see CacheHeaderSettings::errors()}) and is the source of truth.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		$args = array(
			CacheHeaderSettings::FIELD_TTL => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'maximum'  => CacheHeaderSettings::TTL_MAX_SECONDS,
				'required' => false,
			),
		);

		foreach ( CacheHeaderSettings::SWITCHES as $field ) {
			$args[ $field ] = array(
				'type'     => 'boolean',
				'required' => false,
			);
		}

		return $args;
	}
}
