<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\QuickActions\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Quick actions → Download diagnostics. A POST rather than a GET because every
 * download is confirmed and journaled; network-scoped because the report describes
 * the whole installation.
 */
class DiagnosticsController extends RestController {

	/** @var Diagnostics */
	private $diagnostics;

	public function __construct( Diagnostics $diagnostics ) {
		parent::__construct();
		$this->rest_base   = 'diagnostics';
		$this->diagnostics = $diagnostics;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'download' ),
				'permission_callback' => $this->require_all( Scope::requires( Scope::NETWORK ) ),
				'args'                => array(
					'confirm' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * The report. Nothing is built without an explicit `confirm: true`.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function download( $request ) {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return ApiError::validation( 'diagnostics_unconfirmed', __( 'Confirm the download to continue', 'durabl' ) );
		}

		return new \WP_REST_Response( $this->diagnostics->report(), 200 );
	}
}
