<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\SettingsResetService;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /settings/reset` — Settings → General's "Reset Durabl settings"
 * ({@see SettingsResetService}). Network-scoped: the settings it writes are the
 * installation's, and the Settings page is registered in the network admin only.
 */
class SettingsResetController extends RestController {

	/** @var SettingsResetService */
	private $service;

	public function __construct( SettingsResetService $service ) {
		parent::__construct();
		$this->rest_base = 'settings/reset';
		$this->service   = $service;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reset' ),
					'permission_callback' => $this->require_all( Scope::requires( Scope::NETWORK ) ),
				),
			)
		);
	}

	/**
	 * Reset; a scan in progress is refused before anything is written, and a part that
	 * failed is answered as `settings_reset_incomplete`, with the rest of the reset applied.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reset( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$error = $this->service->reset();

		return null !== $error ? $error : new \WP_REST_Response( array( 'reset' => true ), 200 );
	}
}
