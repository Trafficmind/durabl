<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Service\DomainVerificationService;
use Durabl\Plugin\Tools\TrafficmindProbe;

defined( 'ABSPATH' ) || exit;

/**
 * Public token endpoint for domain verification. The platform fetches it on
 * the *entered* domain during {@see DomainVerificationService::verify()}; a
 * matching token proves the domain routes here. Public by necessity (called
 * unauthenticated from outside) — only ever exposes the short-lived one-shot
 * token of an in-flight verification.
 *
 * It also reports **how the request arrived** (`via_edge`), which is what lets one
 * round-trip answer the host probe
 * ({@see \Durabl\Plugin\Service\NetworkSiteProbeService}): the token proves the
 * host resolves here, `via_edge` whether it came through the Trafficmind edge. The
 * field adds no disclosure — it states a fact about the caller's own address against
 * publicly published ranges.
 */
class DomainVerifyController extends RestController {

	/** @var DomainVerificationService */
	private $service;

	public function __construct( DomainVerificationService $service ) {
		parent::__construct();
		$this->service = $service;
	}

	public function register_routes(): void {
		register_rest_route(
			DomainVerificationService::VERIFY_NAMESPACE,
			'/' . DomainVerificationService::VERIFY_REST_BASE,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_token' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Answer the token of the verification in progress and whether the request came through the edge.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_token( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response(
			array(
				'token'    => $this->service->peek_token(),
				'via_edge' => TrafficmindProbe::peer_is_platform(),
			),
			200
		);
	}
}
