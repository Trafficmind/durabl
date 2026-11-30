<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\SettingsSetupService;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → General's Getting started block ({@see SettingsSetupService}): the
 * steps the onboarding status does not report, and the one-click actions.
 *
 * Network-scoped on both verbs, reads included: the steps describe the one
 * firewall, sign-in policy, scanner and security headers of the installation,
 * and the Settings page is registered in the network admin only.
 */
class SettingsSetupController extends RestController {

	/** @var SettingsSetupService */
	private $service;

	public function __construct( SettingsSetupService $service ) {
		parent::__construct();
		$this->rest_base = 'settings/setup';
		$this->service   = $service;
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
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<step>' . implode( '|', SettingsSetupService::ACTIONS ) . ')',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'apply' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->status(), 200 );
	}

	/**
	 * Run one step's action. The route pattern limits `step` to the actions, and
	 * the service ignores anything else as a second line.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function apply( $request ) {
		// The OWASP write's own error (a refusing or unreachable panel) and the
		// security headers save's (a busy lock, a refused row) are already
		// `ApiError` answers.
		$result = $this->service->apply( (string) $request->get_param( 'step' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}
}
