<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\WafEnforcementService;

defined( 'ABSPATH' ) || exit;

/**
 * Where the WAF rule set runs, and the state of its move into the zone.
 *
 * A pure local read ({@see WafEnforcementService}): who owns the configuration,
 * where it runs, the move's state, and whether this administrator still has a
 * lapsed subscription to be told about. No panel call — an unreachable platform
 * must not turn the status line into a blank screen — and no side effect: the WAF
 * page starts a pending move itself, through `POST /waf/export`
 * ({@see WafHandoverController}).
 *
 * Network-scoped on both verbs, reads included — one firewall for the network, and
 * a subsite gets no WAF page at all (`Admin::pages()`).
 */
class WafEnforcementController extends RestController {

	/** @var WafEnforcementService */
	private $service;

	public function __construct( WafEnforcementService $service ) {
		$this->service = $service;
		parent::__construct();
		$this->rest_base = 'waf/enforcement';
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
			'/' . $this->rest_base . '/dismiss',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'dismiss' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->state( get_current_user_id() ), 200 );
	}

	/**
	 * Close the lapse notice for the calling administrator.
	 *
	 * `dismissed: false` is a 200, not a refusal: the only way to get one is a
	 * subscription renewed between the banner rendering and the click, where there
	 * is nothing left to dismiss and nothing went wrong. The fresh state rides back
	 * with it so the screen settles on one answer instead of asking again.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function dismiss( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$user_id   = get_current_user_id();
		$dismissed = $this->service->dismiss_lapse_notice( $user_id );

		return new \WP_REST_Response(
			array_merge(
				array( 'dismissed' => $dismissed ),
				$this->service->state( $user_id )
			),
			200
		);
	}
}
