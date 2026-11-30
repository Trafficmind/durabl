<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\DomainConnection;
use Durabl\Plugin\Client\SslConnection;
use Durabl\Plugin\Service\RemoteZoneService;
use Durabl\Plugin\Service\SecurityTasksService;
use Durabl\Plugin\Service\SslLabsService;
use Durabl\Plugin\Service\TrafficAnalyticsService;

defined( 'ABSPATH' ) || exit;

/**
 * SSL/TLS endpoints for the plugin's "SSL/TLS" admin
 * tabs. Configuration reads/writes are proxied to the platform per the bound
 * zone (`durabl_domain_id`), so the plugin performs the same operations as
 * the frontend-client SSL/TLS pages — no local WP-option storage.
 *
 * Reads:
 * - GET  /ssl/settings     — current edge/overview configuration, sourced from
 *   the platform domain `security` object (encryption mode, force_https,
 *   min TLS, TLS1.3, automatic HTTPS rewrites) + sync_ns / pending-cert flags.
 * - GET  /ssl/tls-stats    — TLS-version distribution of SSL-encrypted traffic
 *   over the last 24h — from the edge once connected, local request_logs before.
 * - GET  /ssl/labs         — the SSL Health check ({@see SslLabsService}):
 *   running assessment and last report; also advances a running assessment.
 * - POST /ssl/labs/scan    — starts an SSL Health check.
 *   Neither route requires the `ssl_tls` add-on.
 *
 * Writes (gated on the `ssl_tls` add-on via `$ssl_gate` in
 * {@see self::register_routes()}, not just a bare subscription) — each maps
 * 1:1 to a platform endpoint:
 * - PUT    /ssl/encryption-mode           { mode }
 * - PUT    /ssl/force-https               { enabled }
 * - PUT    /ssl/minimum-tls-version       { version }
 * - PUT    /ssl/tls-1-3                    { enabled }
 * - PUT    /ssl/automatic-https-rewrites  { enabled }
 */
class SslController extends RestController {
	use MapsApiException;

	/**
	 * Fallbacks for the settings snapshot when the platform omits a field.
	 * Mirror the frontend defaults.
	 *
	 * @var array<string, mixed>
	 */
	private const DEFAULT_SETTINGS = array(
		// Empty = "Off (Not Secure)". A nil/absent mode upstream must NOT
		// display as Flexible — it means encryption is not configured.
		'encryption_mode'          => '',
		'force_https'              => false,
		// The edge serves a domain with no stored value on TLS 1.2, the same
		// version a new domain is created with, so an absent value must not
		// display as the weaker one nobody selected.
		'minimum_tls_version'      => 'TLSv1.2',
		'use_tls_v1_3'             => true,
		'automatic_https_rewrites' => false,
	);

	/** Allowed enum values — mirror of the frontend ENCRYPTION_MODES / MIN_TLS_VERSIONS lists. */
	private const ENCRYPTION_MODES = array( '', 'flexible', 'full', 'full_strict' );
	private const MIN_TLS_VERSIONS = array( 'TLSv1.0', 'TLSv1.1', 'TLSv1.2', 'TLSv1.3' );

	/** @var SslConnection */
	private $ssl;
	/** @var DomainConnection */
	private $domain;
	/** @var TrafficAnalyticsService */
	private $analytics;
	/** @var RemoteZoneService */
	private $remote;
	/** @var SslLabsService */
	private $ssl_labs;

	public function __construct( SslConnection $ssl, DomainConnection $domain, TrafficAnalyticsService $analytics, RemoteZoneService $remote, SslLabsService $ssl_labs ) {
		parent::__construct();
		$this->rest_base = 'ssl';
		$this->ssl       = $ssl;
		$this->domain    = $domain;
		$this->analytics = $analytics;
		$this->remote    = $remote;
		$this->ssl_labs  = $ssl_labs;
	}

	public function register_routes(): void {
		// TLS policy belongs to the network's single bound domain.
		$network  = $this->require_all( Scope::requires( Scope::NETWORK ) );
		$ssl_gate = $this->require_all( Scope::requires( Scope::NETWORK ), AccessGate::require_feature( FeaturesState::SSL_TLS ) );
		$base     = '/' . $this->rest_base;
		$bool     = array(
			'enabled' => array(
				'type'              => 'boolean',
				'required'          => true,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
		);

		register_rest_route(
			$this->namespace,
			$base . '/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/tls-stats',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_tls_stats' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/served-over-ssl',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_served_over_ssl' ),
					'permission_callback' => $ssl_gate,
					'args'                => array(
						'period' => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => '24h',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/encryption-mode',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_encryption_mode' ),
					'permission_callback' => $ssl_gate,
					'args'                => array(
						'mode' => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => self::ENCRYPTION_MODES,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/force-https',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_force_https' ),
					'permission_callback' => $ssl_gate,
					'args'                => $bool,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/minimum-tls-version',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_minimum_tls_version' ),
					'permission_callback' => $ssl_gate,
					'args'                => array(
						'version' => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => self::MIN_TLS_VERSIONS,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/tls-1-3',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_tls_1_3' ),
					'permission_callback' => $ssl_gate,
					'args'                => $bool,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/automatic-https-rewrites',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_automatic_https_rewrites' ),
					'permission_callback' => $ssl_gate,
					'args'                => $bool,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/labs',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_ssl_labs' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/labs/scan',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start_ssl_labs_scan' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	// ── Reads ────────────────────────────────────────────────────────────────

	/**
	 * Current SSL/TLS configuration, projected from the platform domain
	 * `security` object so both pages can map fields 1:1 with the frontend-client.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_settings() {
		$zone = $this->remote->zone_or_error();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		try {
			$resource = $this->domain->get_zone( $zone );
		} catch ( ApiException $e ) {
			return $this->api_error( $e, 'ssl_settings_failed', 'SSL settings' );
		}

		$security = isset( $resource['security'] ) && is_array( $resource['security'] )
			? $resource['security']
			: array();

		$minimum_tls_version = isset( $security['minimum_tls_version'] )
			? sanitize_text_field( (string) $security['minimum_tls_version'] )
			: self::DEFAULT_SETTINGS['minimum_tls_version'];

		return new \WP_REST_Response(
			array(
				'encryption_mode'            => (string) ( $security['ssl_tls_encryption_mode'] ?? self::DEFAULT_SETTINGS['encryption_mode'] ),
				'force_https'                => (bool) ( $security['force_https'] ?? self::DEFAULT_SETTINGS['force_https'] ),
				'minimum_tls_version'        => $minimum_tls_version,
				'use_tls_v1_3'               => (bool) ( $security['use_tls_v1_3'] ?? self::DEFAULT_SETTINGS['use_tls_v1_3'] ),
				'automatic_https_rewrites'   => (bool) ( $security['automatic_https_rewrites'] ?? self::DEFAULT_SETTINGS['automatic_https_rewrites'] ),
				'is_ssl_certificate_pending' => (bool) ( $security['is_ssl_certificate_pending'] ?? false ),
				'sync_ns'                    => (bool) ( $resource['sync_ns'] ?? true ),
			),
			200
		);
	}

	/**
	 * TLS-version distribution of SSL-encrypted traffic over the last 24h.
	 * Shape: [{ name, value (percent), total_requests }].
	 *
	 * Once the domain is connected to Trafficmind, this reflects "SSL-Encrypted
	 * Traffic Served by Trafficmind" — fetched from the platform edge stats, with
	 * an upstream failure answered as an error, not local numbers. Before
	 * connection it reads the site's local request_logs. Empty list → the UI
	 * renders its own empty state.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_tls_stats() {
		$zone = $this->remote->zone_id();

		if ( null !== $zone ) {
			try {
				$served = $this->ssl->get_served_over_ssl( $zone, '24h' );
			} catch ( ApiException $e ) {
				return $this->api_error( $e, 'tls_stats_failed', 'SSL TLS stats' );
			}

			return new \WP_REST_Response( array_values( $served ), 200 );
		}

		$stats = apply_filters( 'durabl_tls_stats', $this->analytics->tls_stats( '24h' ) );

		return new \WP_REST_Response( is_array( $stats ) ? array_values( $stats ) : array(), 200 );
	}

	/**
	 * "SSL-Encrypted Traffic Served by Trafficmind" — TLS-version distribution of
	 * edge-served traffic for the bound zone. Mirrors the platform
	 * served-over-ssl endpoint (distinct from /ssl/tls-stats, which reads local
	 * request_logs when the domain is not connected).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_served_over_ssl( \WP_REST_Request $request ) {
		$zone = $this->remote->zone_or_error();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		$period = (string) $request->get_param( 'period' );
		$period = sanitize_text_field( '' !== $period ? $period : '24h' );

		try {
			$stats = $this->ssl->get_served_over_ssl( $zone, $period );
		} catch ( ApiException $e ) {
			return $this->api_error( $e, 'served_over_ssl_failed', 'SSL served-over-ssl stats' );
		}

		return new \WP_REST_Response( array_values( $stats ), 200 );
	}

	// ── Writes (ssl_tls add-on) ─────────────────────────────────────────────────

	/**
	 * Update the SSL encryption mode of the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_encryption_mode( \WP_REST_Request $request ) {
		$zone = $this->resolve_zone();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		try {
			$resource = $this->ssl->update_ssl_encryption_mode( $zone, (string) $request->get_param( 'mode' ) );
		} catch ( ApiException $e ) {
			return $this->api_error( $e, 'ssl_update_failed', 'SSL encryption mode update' );
		}

		return new \WP_REST_Response( $resource, 200 );
	}

	/**
	 * Enable or disable forced HTTPS on the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_force_https( \WP_REST_Request $request ) {
		$zone = $this->resolve_zone();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		try {
			$resource = $this->ssl->update_force_https( $zone, (bool) $request->get_param( 'enabled' ) );
		} catch ( ApiException $e ) {
			return $this->api_error( $e, 'ssl_update_failed', 'SSL force-HTTPS update' );
		}
		SecurityTasksService::forget_zone_security();

		return new \WP_REST_Response( $resource, 200 );
	}

	/**
	 * Update the minimum TLS version of the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_minimum_tls_version( \WP_REST_Request $request ) {
		$zone = $this->resolve_zone();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		try {
			$resource = $this->ssl->update_minimum_tls_version( $zone, (string) $request->get_param( 'version' ) );
		} catch ( ApiException $e ) {
			return $this->api_error( $e, 'ssl_update_failed', 'SSL minimum TLS version update' );
		}
		SecurityTasksService::forget_zone_security();

		return new \WP_REST_Response( $resource, 200 );
	}

	/**
	 * Enable or disable TLS 1.3 on the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_tls_1_3( \WP_REST_Request $request ) {
		$zone = $this->resolve_zone();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		try {
			$resource = $this->ssl->update_tls_1_3( $zone, (bool) $request->get_param( 'enabled' ) );
		} catch ( ApiException $e ) {
			return $this->api_error( $e, 'ssl_update_failed', 'SSL TLS 1.3 update' );
		}

		return new \WP_REST_Response( $resource, 200 );
	}

	/**
	 * Enable or disable automatic HTTPS rewrites on the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_automatic_https_rewrites( \WP_REST_Request $request ) {
		$zone = $this->resolve_zone();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		try {
			$resource = $this->ssl->update_automatic_https_rewrites( $zone, (bool) $request->get_param( 'enabled' ) );
		} catch ( ApiException $e ) {
			return $this->api_error( $e, 'ssl_update_failed', 'SSL automatic HTTPS rewrites update' );
		}

		return new \WP_REST_Response( $resource, 200 );
	}

	// ── SSL Health (Qualys SSL Labs) ───────────────────────────────────────────

	/**
	 * Running assessment and last report; advances a running assessment.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_ssl_labs() {
		return new \WP_REST_Response( $this->ssl_labs->state(), 200 );
	}

	/**
	 * Start a fresh SSL Labs assessment of this installation's host.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start_ssl_labs_scan() {
		$state = $this->ssl_labs->start();

		return is_wp_error( $state ) ? $state : new \WP_REST_Response( $state, 202 );
	}

	// ── Helpers ────────────────────────────────────────────────────────────────

	/**
	 * Zone resolution for write endpoints. The feature gate lives at the route
	 * level now ({@see self::register_routes()}'s `$ssl_gate`), so this is
	 * just zone lookup — kept as a named helper since every write handler
	 * needs it.
	 *
	 * @return string|\WP_Error
	 */
	private function resolve_zone() {
		return $this->remote->zone_or_error();
	}
}
