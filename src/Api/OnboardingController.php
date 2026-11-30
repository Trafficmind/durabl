<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\OnboardingService;

defined( 'ABSPATH' ) || exit;

/**
 * The Dashboard's first-run checklist ({@see OnboardingService}).
 *
 * Network-scoped on every verb, reads included: the steps describe the one
 * firewall, scanner and privacy settings of the installation, and the Dashboard
 * that renders them is registered in the network admin only.
 */
class OnboardingController extends RestController {

	/** @var OnboardingService */
	private $service;

	public function __construct( OnboardingService $service ) {
		$this->service = $service;
		parent::__construct();
		$this->rest_base = 'onboarding';
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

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
					'args'                => array(
						'dismissed' => array(
							'type'              => 'boolean',
							'required'          => true,
							// (bool) "false" is true; the WP sanitizer maps it correctly.
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/privacy',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'confirm_privacy' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->status(), 200 );
	}

	public function update_item( $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->service->set_dismissed( (bool) $request->get_param( 'dismissed' ) ),
			200
		);
	}

	/**
	 * Records that the operator reviewed Privacy and data and kept every switch as it is.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function confirm_privacy( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->confirm_privacy_decided(), 200 );
	}
}
