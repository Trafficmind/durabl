<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Service\WebhookService;

defined( 'ABSPATH' ) || exit;

/**
 * Inbound webhook receiver — the platform pushes state changes here in
 * real time (NS synced, domain assigned, SSL issued, entitlement/abuse-flag changes)
 * instead of the plugin waiting up to an hour for the next heartbeat poll.
 *
 * Public, in its own namespace (`durabl-webhook/v1`), exactly like
 * `detect-proxy/v1/callback`: the caller is the panel, not a logged-in admin, so
 * `permission_callback` is `__return_true` and all authenticity is enforced by the
 * per-installation HMAC signature verified in {@see WebhookService} — never by a WP
 * role/nonce. A `RestThrottle` rule (per-IP) shields the route before the signature
 * is even computed.
 */
class WebhookController extends RestController {

	/** Dedicated public namespace — not `durabl/v1` (which is role-gated). */
	public const WEBHOOK_NAMESPACE = 'durabl-webhook/v1';

	/** Route within {@see self::WEBHOOK_NAMESPACE}. */
	public const WEBHOOK_ROUTE = '/events';

	/**
	 * The full route as {@see \WP_REST_Request::get_route()} reports it — the key a
	 * {@see RestThrottle} RULES entry uses. A const (not a method) so it can key the
	 * throttle's own const array.
	 */
	public const WEBHOOK_ROUTE_PATH = '/' . self::WEBHOOK_NAMESPACE . self::WEBHOOK_ROUTE;

	/** @var WebhookService */
	private $service;

	public function __construct( WebhookService $service ) {
		$this->service = $service;
		parent::__construct();
	}

	public function register_routes(): void {
		register_rest_route(
			self::WEBHOOK_NAMESPACE,
			self::WEBHOOK_ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'events' ),
				// Public: authenticity is the HMAC signature, verified in the service.
				'permission_callback' => '__return_true',
			)
		);
	}

	public function events( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->service->handle( $request );
	}
}
