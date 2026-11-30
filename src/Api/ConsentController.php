<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\ConsentService;

defined( 'ABSPATH' ) || exit;

class ConsentController extends RestController {

	/** @var ConsentService */
	private $service;

	public function __construct( ConsentService $service ) {
		parent::__construct();
		$this->rest_base = 'consent';
		$this->service   = $service;
	}

	public function register_routes(): void {
		// Consent is account-level: one grant or revoke binds the whole network.
		// The read is scoped too — only Settings consumes it.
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

		// Writable ones only: the read discloses every consent, but the visitor
		// data-collection one is the panel's once a zone is bound, so it is written
		// through `PUT /analytics/web/metric-status` and mirrored from what the panel
		// stored. A second write path here would store an answer the edge never agreed to.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<agreement>' . implode( '|', ConsentService::WRITABLE_AGREEMENTS ) . ')',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $network,
					'args'                => $this->update_args(),
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->service->get(), 200 );
	}

	public function update_item( $request ): \WP_REST_Response {
		$agreement = (string) $request->get_param( 'agreement' );
		$granted   = (bool) $request->get_param( 'granted' );

		return new \WP_REST_Response( $this->service->set( $agreement, $granted ), 200 );
	}

	/**
	 * Arguments of the consent update route.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		return array(
			'granted' => array(
				'type'              => 'boolean',
				'required'          => true,
				// Use WP's boolean sanitizer, not a bare (bool) cast: (bool) "false"
				// and (bool) "0" are both true, so a string-encoded "false" (e.g. a
				// query-string param) would silently grant consent. rest_sanitize_boolean
				// maps "false"/"0"/"" to false correctly.
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
		);
	}
}
