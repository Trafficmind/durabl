<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Hardening\SecurityHeaderSettings;
use Durabl\Plugin\Service\SecurityHeadersService;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Security headers: each policy as `{ enabled, fields: { key: { send, value } } }`.
 *
 * Network-scoped on every verb, reads included: one policy answers for every blog, and
 * the Settings page is registered in the network admin only.
 */
class SecurityHeadersController extends RestController {

	/** @var SecurityHeadersService */
	private $service;

	public function __construct( SecurityHeadersService $service ) {
		parent::__construct();
		$this->rest_base = 'settings/security-headers';
		$this->service   = $service;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/defaults',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_defaults' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<policy>[a-z_]+)',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'update_item' ),
				'permission_callback' => $network,
				'args'                => array(
					'policy'  => array(
						'type'     => 'string',
						'enum'     => SecurityHeaderSettings::POLICIES,
						'required' => true,
					),
					// Untyped here: the service checks the body's shape, so every body
					// without it is refused with one code, `security_headers_malformed`.
					'enabled' => array(),
					'fields'  => array(),
				),
			)
		);
	}

	public function get_items( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->get(), 200 );
	}

	/**
	 * Read every policy's default values.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_defaults( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->defaults(), 200 );
	}

	/**
	 * Replace one policy with the body, as submitted; answers every policy as stored.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$state = $this->service->update(
			(string) $request->get_param( 'policy' ),
			array(
				'enabled' => $request->get_param( 'enabled' ),
				'fields'  => $request->get_param( 'fields' ),
			)
		);

		return is_wp_error( $state ) ? $state : new \WP_REST_Response( $state, 200 );
	}
}
