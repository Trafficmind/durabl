<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Service\TrafficmindService;

defined( 'ABSPATH' ) || exit;

/**
 * Public nonce endpoint for the connect handshake. The panel fetches it on the
 * site_url we pushed with the authorization request
 * ({@see TrafficmindService::start_email_connect()});
 * a matching nonce proves we control that domain, which is what lets the panel
 * trust the redirect URI it derives from it. Public by necessity (called
 * unauthenticated from outside) — only ever exposes the short-lived one-shot
 * nonce of an in-flight handshake.
 */
class ConnectVerifyController extends RestController {

	/** @var TrafficmindService */
	private $service;

	public function __construct( TrafficmindService $service ) {
		parent::__construct();
		$this->service = $service;
	}

	public function register_routes(): void {
		register_rest_route(
			TrafficmindService::CONNECT_VERIFY_NAMESPACE,
			'/' . TrafficmindService::CONNECT_VERIFY_REST_BASE,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_token' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Answer the nonce of the connect handshake in progress, consuming it.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_token( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( array( 'token' => $this->service->consume_connect_nonce() ), 200 );
	}
}
