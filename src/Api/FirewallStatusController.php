<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\FirewallStatusService;

defined( 'ABSPATH' ) || exit;

class FirewallStatusController extends RestController {

	/** @var FirewallStatusService */
	private $service;

	public function __construct( FirewallStatusService $service ) {
		$this->service = $service;
		parent::__construct();
		$this->rest_base = 'firewall/status';
	}

	public function register_routes(): void {
		// Readiness of the network's one firewall, counted over the shared rule set.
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
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->status(), 200 );
	}
}
