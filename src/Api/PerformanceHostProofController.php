<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Service\PerformanceHostVerification;

defined( 'ABSPATH' ) || exit;

/**
 * Public proof route of the performance host verification
 * (`POST performance-verify/v1/proof`). The panel calls it back on the address this
 * blog sent with `POST /performance-scan/hosts`, with a nonce, and the answer proves
 * that the site at that address holds the credential the benchmark runs under
 * ({@see PerformanceHostVerification} has the protocol).
 *
 * Public by necessity: the caller is the panel, which cannot sign in here. It
 * answers `{ proof }` and nothing else, changes nothing, and never registers a key
 * or calls the panel. The answers, in the order they are decided:
 *
 * 1. **No verification in flight on this blog**
 *    ({@see PerformanceHostVerification::verification_in_flight()}): 404, whatever the
 *    body, before the nonce is read and without computing an HMAC or writing anything.
 *    The nonce is therefore validated here rather than through route `args`, which
 *    WordPress checks before the callback runs.
 * 2. A nonce that is not 64 lower-case hex characters: 400.
 * 3. A site with no usable credential (not connected, and the restricted key not
 *    registered): 404, since it has nothing to prove.
 * 4. Otherwise `200 { proof }`.
 *
 * Not throttled per client address: every callback comes from the panel's egress
 * address, so a per-address budget let anyone who asked the panel to verify this
 * site's address spend the budget this site's own verification needs. The in-flight
 * gate takes its place (the model is in {@see PerformanceHostVerification}).
 */
class PerformanceHostProofController extends RestController {

	/** @var PerformanceHostVerification */
	private $hosts;

	public function __construct( PerformanceHostVerification $hosts ) {
		parent::__construct();
		$this->hosts = $hosts;
	}

	public function register_routes(): void {
		register_rest_route(
			PerformanceHostVerification::PROOF_NAMESPACE,
			PerformanceHostVerification::PROOF_ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'prove' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Answer the proof for the panel's nonce.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function prove( $request ) {
		if ( ! PerformanceHostVerification::verification_in_flight() ) {
			return ApiError::not_found(
				'performance_host_proof_unavailable',
				__( 'This site has no performance host verification in progress.', 'durabl' )
			);
		}

		$nonce = $request->get_param( 'nonce' );
		if ( ! is_string( $nonce ) || 1 !== preg_match( PerformanceHostVerification::NONCE_PATTERN, $nonce ) ) {
			return ApiError::validation(
				'performance_host_proof_invalid_nonce',
				__( 'The nonce must be 64 lower-case hexadecimal characters.', 'durabl' )
			);
		}

		$proof = $this->hosts->proof( $nonce );
		if ( null === $proof ) {
			return ApiError::not_found(
				'performance_host_proof_unavailable',
				__( 'This site has no performance credential to prove its address with.', 'durabl' )
			);
		}

		return new \WP_REST_Response( array( 'proof' => $proof ), 200 );
	}
}
