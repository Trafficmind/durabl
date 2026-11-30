<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\VpnPromoBannerService;
use Durabl\Plugin\Service\VpnPromoCodesService;

defined( 'ABSPATH' ) || exit;

/**
 * GET  /durabl/v1/vpn/promo-codes — the installation's ApexGuard VPN
 *                                promo codes: `{ total, available, codes: [...] }`.
 * POST /durabl/v1/vpn/promo-codes/{id}/reveal — reveal one code by its
 *                                ApexGuard id: the code is returned with `code`
 *                                and `redeem_url` filled, or as `redeemed`.
 * POST /durabl/v1/vpn/promo-banner/dismiss — hide the promo banner for the
 *                                requesting user's current WordPress session.
 *
 * The code routes proxy the panel through {@see VpnPromoCodesService}, which
 * whitelists the payload and returns a `WP_Error` built by an {@see ApiError}
 * factory on failure; the list registers the installation's key first when it
 * needs registering. The codes belong to the installation, and the VPN Security
 * page is served in the network admin only, so every route is network-scoped.
 */
class VpnPromoCodesController extends RestController {

	/** @var VpnPromoCodesService */
	private $service;

	public function __construct( VpnPromoCodesService $service ) {
		$this->service = $service;
		parent::__construct();
		$this->rest_base = 'vpn/promo-codes';
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>' . VpnPromoCodesService::ID_PATTERN . ')/reveal',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reveal' ),
					'permission_callback' => $network,
					'args'                => array(
						'id' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/vpn/promo-banner/dismiss',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'dismiss_promo_banner' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	/**
	 * GET /vpn/promo-codes.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$result = $this->service->list();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /vpn/promo-codes/{id}/reveal.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reveal( \WP_REST_Request $request ) {
		$result = $this->service->reveal( (string) $request->get_param( 'id' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $result, 200 );
	}

	public function dismiss_promo_banner( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( VpnPromoBannerService::dismiss(), 200 );
	}
}
