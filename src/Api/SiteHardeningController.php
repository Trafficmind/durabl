<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\Service\SiteHardeningService;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Site hardening.
 *
 * Network-scoped on both verbs: the switches act on files and capabilities every blog
 * shares, and the Settings page is registered in the network admin only.
 */
class SiteHardeningController extends RestController {

	/** @var SiteHardeningService */
	private $service;

	public function __construct( SiteHardeningService $service ) {
		parent::__construct();
		$this->rest_base = 'settings/hardening';
		$this->service   = $service;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		$args = array();
		foreach ( HardeningSettings::SWITCHES as $name ) {
			$args[ $name ] = array( 'type' => 'boolean' );
		}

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
					'args'                => $args,
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->get(), 200 );
	}

	/**
	 * Change the switches the request names; the others keep their state.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$changes = array();
		foreach ( HardeningSettings::SWITCHES as $name ) {
			$value = $request->get_param( $name );
			if ( is_bool( $value ) || is_int( $value ) || is_string( $value ) ) {
				$changes[ $name ] = rest_sanitize_boolean( $value );
			}
		}

		if ( array() === $changes ) {
			return ApiError::validation(
				'site_hardening_empty',
				__( 'No Site Hardening setting was provided', 'durabl' )
			);
		}

		$state = $this->service->update( $changes );

		return is_wp_error( $state ) ? $state : new \WP_REST_Response( $state, 200 );
	}
}
