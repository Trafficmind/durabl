<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Lifecycle\SetupConsent;
use Durabl\Plugin\Waf\FirewallOverride;

defined( 'ABSPATH' ) || exit;

/**
 * Site Health test: which requests the plugin's firewall checks.
 *
 * The firewall runs at `plugins_loaded`. A page cache answers before that: a caching
 * plugin's `advanced-cache.php` drop-in runs early in `wp-settings.php`, and a server
 * cache or a CDN in front of the site never starts PHP at all. A request served from
 * either is not checked by any layer and is not logged. The test reports that and,
 * off the Trafficmind edge, the emergency switch ({@see FirewallOverride}) before
 * anything else.
 *
 * The drop-in is read from the filesystem; when it is found, nothing else is checked.
 * A server cache or a CDN is only visible in the response, so the home page is
 * requested twice over loopback, signed out, and the headers caches mark a hit with
 * are read: the first request may be the one that fills the cache. A cache that marks
 * nothing is not found. When neither request is answered, a cache cannot be ruled out
 * and the test says so.
 *
 * An **async** test, for the reason {@see PrivateStorageHealthCheck} gives: it makes
 * loopback requests. No Scope gate on the registration, for the same reason.
 */
class FirewallCoverageHealthCheck {

	/** Key of the test in core's `site_status_tests` list. */
	public const TEST = 'durabl_firewall_coverage';

	/** Core replaces only the first underscore of the test with a hyphen, so the slug carries none. */
	public const AJAX_SLUG = 'durabl-firewall-coverage';

	/** Nonce action of core's `SiteHealth.nonce.site_status`, which the script sends. */
	private const NONCE_ACTION = 'health-check-site-status';

	private const PROBE_TIMEOUT_SECONDS = 10;

	/** Response headers a cache sets to say it answered; a hit carries "hit" in the value. */
	private const HIT_HEADERS = array(
		'x-cache',
		'x-cache-status',
		'x-proxy-cache',
		'x-litespeed-cache',
		'x-nginx-cache',
		'x-fastcgi-cache',
		'x-varnish-cache',
		'x-srcache-fetch-status',
		'cf-cache-status',
	);

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
		add_action( 'wp_ajax_health-check-' . self::AJAX_SLUG, array( $this, 'ajax_run' ) );
	}

	/**
	 * List the test with core's async tests.
	 *
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public function add_test( $tests ): array {
		$tests = is_array( $tests ) ? $tests : array();

		$tests['async'][ self::TEST ] = array(
			'label'             => __( 'Durabl firewall', 'durabl' ),
			'test'              => self::AJAX_SLUG,
			'has_rest'          => false,
			'async_direct_test' => array( $this, 'run' ),
		);

		// Core's weekly scheduled check runs this test with nobody asking. Before the
		// first-run setup is accepted it must skip it (SetupConsent), and only `skip_cron`
		// does that: without `async_direct_test` core would post to admin-ajax instead. The
		// Site Health screen ignores `skip_cron` and still runs the test.
		if ( SetupConsent::pending() ) {
			$tests['async'][ self::TEST ]['skip_cron'] = true;
		}

		return $tests;
	}

	/** The admin-ajax answer core's Site Health script asks for, under `data`. */
	public function ajax_run(): void {
		check_ajax_referer( self::NONCE_ACTION );

		if ( ! current_user_can( 'view_site_health_checks' ) ) {
			wp_send_json_error( null, 403 );
		}

		wp_send_json_success( $this->run() );
	}

	/**
	 * The edge first, then the switch, then a page cache. Behind the edge the result is
	 * always the edge: it checks requests before any cache, and the switch takes only
	 * the opt-in missing header check off this server.
	 *
	 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	public function run(): array {
		if ( AccessGate::domain_proxied() ) {
			return self::result(
				'good',
				__( 'The firewall runs at the Trafficmind edge', 'durabl' ),
				array( __( 'This site is served through the Trafficmind edge, which checks requests before any page cache answers them', 'durabl' ) )
			);
		}

		$source = FirewallOverride::disabled_by();
		if ( null !== $source ) {
			return self::result(
				'critical',
				__( 'The Durabl firewall is switched off', 'durabl' ),
				array(
					__( 'No firewall rule is checked on this site: IP and country rules, rate limits, custom rules, the OWASP rules and the challenge do not apply to any request', 'durabl' ),
					FirewallOverride::explanation( $source ),
				)
			);
		}

		// A found drop-in answers the question, so no loopback request is made.
		$plugin_cache = self::has_cache_drop_in();
		$server_cache = $plugin_cache ? false : $this->server_cache_detected();

		if ( $plugin_cache || true === $server_cache ) {
			$found = $plugin_cache
				? __( 'A page caching plugin is active on this site.', 'durabl' )
				: __( 'The home page is served from a page cache in front of WordPress, on the server or at a CDN.', 'durabl' );

			return self::result(
				'recommended',
				__( 'Pages served from the page cache are not checked by the Durabl firewall', 'durabl' ),
				array(
					$found,
					__( 'A page served from the cache is answered before WordPress loads the Durabl firewall. IP and country rules, rate limits, custom rules, the OWASP rules and the challenge do not apply to it, and it does not appear in Live Traffic. Sign-in, the admin area, forms and other requests the cache passes to WordPress are checked as usual.', 'durabl' ),
					__( 'To check every request, serve the site through the Trafficmind edge, which applies the firewall before any cache, or exclude the pages that must be protected from the page cache', 'durabl' ),
				)
			);
		}

		if ( null === $server_cache ) {
			return self::result(
				'recommended',
				__( 'Durabl could not check for a page cache in front of the site', 'durabl' ),
				array(
					__( 'The request for the home page that looks for a page cache did not get an answer, so a server cache or a CDN in front of the site cannot be ruled out. Pages such a cache serves are answered before WordPress loads the Durabl firewall and are not checked by it.', 'durabl' ),
					__( 'To check every request, serve the site through the Trafficmind edge, which applies the firewall before any cache', 'durabl' ),
				)
			);
		}

		return self::result(
			'good',
			__( 'The Durabl firewall checks every request', 'durabl' ),
			array( __( 'No page cache was found, so every request to WordPress is checked by the Durabl firewall', 'durabl' ) )
		);
	}

	/** A caching plugin's drop-in, which WordPress runs before any plugin while WP_CACHE is on. */
	private static function has_cache_drop_in(): bool {
		return defined( 'WP_CACHE' ) && WP_CACHE && is_file( WP_CONTENT_DIR . '/advanced-cache.php' );
	}

	/**
	 * Whether a signed-out request for the home page was answered by a cache: `true` when
	 * one of two requests says so, `false` when both answered without, `null` when no
	 * request was answered.
	 */
	private function server_cache_detected(): ?bool {
		$answered = false;

		for ( $i = 0; $i < 2; $i++ ) {
			$headers = $this->home_headers();
			if ( null === $headers ) {
				continue;
			}

			$answered = true;
			if ( self::is_cache_hit( $headers ) ) {
				return true;
			}
		}

		return $answered ? false : null;
	}

	/**
	 * Lower-cased response headers of a signed-out loopback GET for the home page, or
	 * null when it failed. Protected so a test can stand in for the network.
	 *
	 * @return array<string, string|string[]>|null
	 */
	protected function home_headers(): ?array {
		$url      = home_url( '/' );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => self::PROBE_TIMEOUT_SECONDS,
				'redirection' => 3,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
			)
		);

		if ( is_wp_error( $response ) || 0 === (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$headers = wp_remote_retrieve_headers( $response );
		$headers = is_object( $headers ) && method_exists( $headers, 'getAll' ) ? $headers->getAll() : (array) $headers;

		return array_change_key_case( $headers, CASE_LOWER );
	}

	/**
	 * Whether the response says a cache answered it.
	 *
	 * @param array<string, string|string[]> $headers
	 */
	private static function is_cache_hit( array $headers ): bool {
		foreach ( self::HIT_HEADERS as $name ) {
			foreach ( (array) ( $headers[ $name ] ?? array() ) as $value ) {
				if ( false !== stripos( (string) $value, 'hit' ) ) {
					return true;
				}
			}
		}

		// A shared cache states how long it has held the copy it served.
		foreach ( (array) ( $headers['age'] ?? array() ) as $value ) {
			if ( is_numeric( $value ) && (int) $value > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A Site Health result with the paragraphs as its description.
	 *
	 * @param string[] $paragraphs
	 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
	 */
	private static function result( string $status, string $label, array $paragraphs ): array {
		$description = '';
		foreach ( $paragraphs as $paragraph ) {
			$description .= '<p>' . esc_html( $paragraph ) . '</p>';
		}

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Security', 'durabl' ),
				'color' => 'critical' === $status ? 'red' : 'blue',
			),
			'description' => $description,
			'actions'     => '',
			'test'        => self::TEST,
		);
	}
}
