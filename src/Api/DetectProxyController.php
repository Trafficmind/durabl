<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\OriginAuthKeys;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Cron\Heartbeat;
use Durabl\Plugin\Service\DetectProxyService;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\OriginAuth;
use Durabl\Plugin\Waf\LoginLimit\UndeclaredProxySignal;
use Durabl\Plugin\Waf\OriginLock;

defined( 'ABSPATH' ) || exit;

/**
 * Proxy-detection endpoints.
 *
 *   - POST  durabl/v1/detect-proxy          — start the round-trip      (auth)
 *   - GET   durabl/v1/detect-proxy/settings — read the IP-detection conf (auth)
 *   - PATCH durabl/v1/detect-proxy/settings — update the conf            (auth)
 *   - GET   durabl/v1/detect-proxy/origin-protection — edge IPs + WP path for the origin manual (auth)
 *   - GET/PUT durabl/v1/detect-proxy/origin-lock — the origin lock switch (auth)
 *   - POST  detect-proxy/v1/callback             — panel callback receiver  (public)
 *
 * The receiver lives in its own public namespace and is guarded by the one-time
 * nonce minted in `initiate()`, so the platform can reach it without the
 * plugin API token.
 */
class DetectProxyController extends RestController {
	/** @var DetectProxyService */
	private $service;

	use MapsApiException;

	/** Network transient: when this network last asked the panel for its keys out of band. */
	public const KEYS_FETCH_THROTTLE = DURABL_PREFIX . 'origin_auth_keys_fetch';

	public function __construct( DetectProxyService $service ) {
		$this->service = $service;
		parent::__construct();
	}

	public function register_routes(): void {
		// IP-source method, trusted proxies and the detection machinery feed IpResolver for
		// every WAF layer on every site, so this is a network administrator's screen —
		// reads included. It used to answer reads to any administrator so the Tools tab
		// could show what was set; that tab is not offered to a subsite any more, and a
		// read left open would be the only way back to a screen nobody can act on.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/detect-proxy',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'detect' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/detect-proxy/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => $network,
					'args'                => array(
						'how_get_ips'          => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'trusted_proxies'      => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'trusted_proxy_preset' => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// What the Origin Protection manual (Settings → Origin protection) renders into its
		// nginx/Apache commands: the edge ranges and the WordPress folder. Network-scoped like the rest: one webserver config
		// serves every blog, and the card is offered to a network administrator only.
		register_rest_route(
			$this->namespace,
			'/detect-proxy/origin-protection',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_origin_protection' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/detect-proxy/origin-lock',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_origin_lock' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_origin_lock' ),
					'permission_callback' => $network,
					'args'                => array(
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			'detect-proxy/v1',
			'/callback',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'callback' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'nonce' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'ips'   => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	/**
	 * Start a proxy detection run through the panel.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function detect( \WP_REST_Request $request ) {
		try {
			return new \WP_REST_Response( $this->service->initiate(), 200 );
		} catch ( ApiException $e ) {
			return $this->api_error( $e, 'detect_proxy_failed', 'Trafficmind proxy-detection' );
		}
	}

	public function get_settings( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->service->get_settings(), 200 );
	}

	public function get_origin_lock( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( self::origin_lock_state( null ), 200 );
	}

	/**
	 * Switching off always works. Switching on is refused, with the reason, unless
	 * this very request proves edge traffic will pass — a 200 either way.
	 */
	public function update_origin_lock( \WP_REST_Request $request ): \WP_REST_Response {
		$enabled = (bool) $request->get_param( 'enabled' );
		$refused = $enabled ? OriginLock::refusal() : null;

		// The keys come with the hourly heartbeat; an admin switching the lock on
		// should not wait for it. If the edge had no key for this request either, it
		// arrived unsigned and the next one, in a minute, is signed.
		if ( 'no_keys' === $refused && self::fetch_origin_auth_keys() ) {
			$refused = OriginLock::refusal();
			if ( in_array( $refused, array( OriginAuth::MISSING, OriginAuth::UNKNOWN_KID ), true ) ) {
				$refused = 'keys_issued';
			}
		}

		if ( null === $refused ) {
			OriginLock::set_enabled( $enabled );
		}

		return new \WP_REST_Response( self::origin_lock_state( $refused ), 200 );
	}

	/**
	 * Send the heartbeat now and report whether it brought keys. At most once a
	 * minute per network, so repeated clicks cost the panel one request.
	 */
	private static function fetch_origin_auth_keys(): bool {
		if ( false !== get_site_transient( self::KEYS_FETCH_THROTTLE ) ) {
			return false;
		}
		set_site_transient( self::KEYS_FETCH_THROTTLE, time(), MINUTE_IN_SECONDS );

		Heartbeat::release_network_lease();
		do_action( Heartbeat::HEARTBEAT_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return array() !== OriginAuthKeys::keys();
	}

	/**
	 * The switch, and whether it is in force: switched on is not the same as
	 * protecting, while the domain is not proxied or the keys are gone.
	 *
	 * `plain_http`: this request came through the edge (its signature verifies) and
	 * reached the server over plain HTTP — SSL mode Flexible, so signatures travel
	 * unencrypted on that leg. A direct request says nothing about that leg, so it
	 * never sets the flag. A warning, not a refusal.
	 *
	 * `hosts`: the only hosts a request to this site passes on; edge traffic for any
	 * other domain of this WordPress is refused once the lock is on.
	 *
	 * @return array{enabled: bool, active: bool, inactive_reason: string|null, refused: string|null, plain_http: bool, hosts: string[]}
	 */
	private static function origin_lock_state( ?string $refused ): array {
		return array(
			'enabled'         => OriginLock::enabled(),
			'active'          => OriginLock::active(),
			'inactive_reason' => OriginLock::inactive_reason(),
			'refused'         => $refused,
			'plain_http'      => ! is_ssl() && OriginAuth::VALID === OriginAuth::verify_current_request(),
			'hosts'           => OriginAuth::site_hosts(),
		);
	}

	public function get_origin_protection( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->service->get_origin_protection(), 200 );
	}

	/**
	 * Store the IP detection settings the request carries.
	 *
	 * A trusted-proxy list with an entry that is not a valid IP or CIDR range is refused
	 * with a 400 that names the refused entries (`data.invalid_entries`), before anything
	 * is written: a list stored without them could be empty, which trusts every private
	 * peer ({@see DetectProxyService::set_trusted_proxies()}).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_settings( \WP_REST_Request $request ) {
		$trusted_proxies = $request->get_param( 'trusted_proxies' );
		if ( null !== $trusted_proxies ) {
			$invalid = IpUtil::invalid_proxy_entries( (string) $trusted_proxies );
			if ( array() !== $invalid ) {
				return self::invalid_trusted_proxies( $invalid );
			}
		}

		if ( null !== $request->get_param( 'how_get_ips' ) ) {
			if ( ! $this->service->set_how_get_ips( (string) $request->get_param( 'how_get_ips' ) ) ) {
				return new \WP_REST_Response(
					array( 'message' => __( 'Invalid IP detection method.', 'durabl' ) ),
					400
				);
			}
		}

		if ( null !== $request->get_param( 'trusted_proxy_preset' ) ) {
			if ( ! $this->service->set_trusted_proxy_preset( (string) $request->get_param( 'trusted_proxy_preset' ) ) ) {
				return new \WP_REST_Response(
					array( 'message' => __( 'Invalid trusted-proxy preset.', 'durabl' ) ),
					400
				);
			}
		}

		if ( null !== $trusted_proxies ) {
			$this->service->set_trusted_proxies( (string) $trusted_proxies );
		}

		// The operator has answered the undeclared-proxy notices, whichever way: every
		// preset's record and dismissal goes, and a proxy still undeclared after this
		// raises its notice again on its next failed sign-in.
		UndeclaredProxySignal::forget();

		return new \WP_REST_Response( $this->service->get_settings( true ), 200 );
	}

	/**
	 * The refusal of a trusted-proxy list, naming the entries that are not a valid IP or
	 * CIDR range. They are the administrator's own input, so the message may quote them.
	 *
	 * @param string[] $invalid The refused entries, as entered.
	 */
	private static function invalid_trusted_proxies( array $invalid ): \WP_Error {
		return ApiError::validation(
			'trusted_proxies_invalid',
			sprintf(
				/* translators: %s: the refused entries, separated by commas. */
				_n(
					'This trusted proxy is not a valid IP address or CIDR range: %s',
					'These trusted proxies are not valid IP addresses or CIDR ranges: %s',
					count( $invalid ),
					'durabl'
				),
				implode( ', ', $invalid )
			),
			array( 'invalid_entries' => $invalid )
		);
	}

	public function callback( \WP_REST_Request $request ): \WP_REST_Response {
		$nonce = (string) $request->get_param( 'nonce' );
		$ips   = array_map( 'strval', (array) $request->get_param( 'ips' ) );

		$result = $this->service->process_callback( $ips, $nonce );

		$status = ! empty( $result['ok'] ) ? 200 : 400;

		return new \WP_REST_Response( $result, $status );
	}
}
