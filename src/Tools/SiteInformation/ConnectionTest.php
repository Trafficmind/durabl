<?php

namespace Durabl\Plugin\Tools\SiteInformation;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Client\PluginBuild;
use Durabl\Plugin\Tools\LoopbackDetector;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Site Information → Connection test: one request from this server through
 * WordPress's HTTP API, on the transport WordPress picks or on the one chosen, answered
 * with the status, the time, the size and the TLS version.
 *
 * Only the fixed addresses can be asked for (`TARGETS`), the platform's ones resolved the
 * way the plugin resolves them for real calls, so the test checks the path those calls
 * take and nothing a caller types. A failed connection is an answer (`ok: false`), not an error,
 * and so is an answer outside 2xx: the connection was made, but the address did not
 * serve what the plugin's own calls expect, so `ok` is false and the status says why.
 */
class ConnectionTest {

	/**
	 * The addresses offered, in display order: public, unauthenticated GETs of the API that
	 * the plugin makes anyway, each answering a small JSON document, and WordPress.org.
	 */
	public const TARGETS = array( 'trusted_proxy_presets', 'crawler_ip_codes', 'reputation_providers', 'wordpress_org' );

	private const WORDPRESS_ORG = 'https://wordpress.org/';

	/** Each target's path under the API base. */
	private const PATHS = array(
		'trusted_proxy_presets' => '/plugin/v1/trusted-proxy-presets',
		'crawler_ip_codes'      => '/plugin/v1/crawler-ips/codes',
		'reputation_providers'  => '/plugin/v1/reputation-providers',
	);

	public const TRANSPORT_AUTO    = 'auto';
	public const TRANSPORT_CURL    = 'curl';
	public const TRANSPORT_STREAMS = 'streams';

	public const TRANSPORTS = array( self::TRANSPORT_AUTO, self::TRANSPORT_CURL, self::TRANSPORT_STREAMS );

	/** Requests' transport classes (Requests 2, bundled from WordPress 6.2). */
	private const TRANSPORT_CLASSES = array(
		self::TRANSPORT_CURL    => 'WpOrg\Requests\Transport\Curl',
		self::TRANSPORT_STREAMS => 'WpOrg\Requests\Transport\Fsockopen',
	);

	/** Seconds one request may take. */
	private const TIMEOUT = 10;

	/** Seconds each request of the connectivity check may take. */
	private const CHECK_TIMEOUT = 5;

	/** The public route answering the address a request came from. */
	private const CLIENT_ADDRESS_PATH = '/plugin/v1/client-address';

	/** Characters of a transport error shown. */
	private const ERROR_CHARS = 300;

	/** @var ApiClient */
	private $api;

	public function __construct( ApiClient $api ) {
		$this->api = $api;
	}

	/**
	 * The addresses the screen offers.
	 *
	 * @return array<int, array{key: string, url: string}>
	 */
	public function targets(): array {
		return array_map(
			/**
			 * One target with its address.
			 *
			 * @param string $key
			 */
			function ( string $key ): array {
				return array(
					'key' => $key,
					'url' => $this->url( $key ),
				);
			},
			self::TARGETS
		);
	}

	/**
	 * Request one target through one transport.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function run( string $target, string $transport ) {
		if ( ! in_array( $target, self::TARGETS, true ) ) {
			return ApiError::validation( 'connection_test_unknown_target', __( 'Choose one of the listed addresses.', 'durabl' ) );
		}
		if ( ! in_array( $transport, self::TRANSPORTS, true ) ) {
			return ApiError::validation( 'connection_test_unknown_transport', __( 'Choose Automatic, cURL or PHP sockets.', 'durabl' ) );
		}

		$url     = $this->url( $target );
		$started = microtime( true );
		$result  = $this->request( $url, $transport );
		$elapsed = (int) round( ( microtime( true ) - $started ) * 1000 );

		// Null when the request never reached a transport, as with an unavailable one.
		$used = isset( $result['transport'] ) ? (string) $result['transport'] : null;
		if ( isset( $result['error'] ) ) {
			return array(
				'ok'             => false,
				'error'          => mb_substr( (string) $result['error'], 0, self::ERROR_CHARS ),
				'duration_ms'    => $elapsed,
				'transport_used' => $used,
			);
		}

		$status = (int) $result['status'];

		return array(
			'ok'             => $status >= 200 && $status < 300,
			'status'         => $status,
			'status_text'    => (string) get_status_header_desc( $status ),
			'duration_ms'    => $elapsed,
			'bytes'          => (int) $result['bytes'],
			'tls'            => self::tls_version( (string) $result['log'] ),
			'transport_used' => $used,
		);
	}

	/**
	 * This server's clock against the platform's, read off the `Date` header of a public API
	 * answer. The header has whole seconds, so the offset is as good as a second.
	 *
	 * @return array<string, mixed>
	 */
	public function clock(): array {
		$started = microtime( true );
		$result  = $this->request( $this->url( self::TARGETS[0] ), self::TRANSPORT_AUTO );
		$ended   = microtime( true );
		$elapsed = (int) round( ( $ended - $started ) * 1000 );

		$network = isset( $result['date'] ) && '' !== $result['date'] ? strtotime( (string) $result['date'] ) : false;
		if ( isset( $result['error'] ) || false === $network ) {
			return array(
				'ok'          => false,
				'error'       => isset( $result['error'] ) ? mb_substr( (string) $result['error'], 0, self::ERROR_CHARS ) : __( 'The platform answered without its time.', 'durabl' ),
				'duration_ms' => $elapsed,
			);
		}

		// The answer was made about halfway through the request, and the header drops the
		// fraction of its second, so the platform's time is half a second past it on average.
		$server = ( $started + $ended ) / 2;

		return array(
			'ok'             => true,
			'server_time'    => gmdate( 'c', (int) round( $server ) ),
			'network_time'   => gmdate( 'c', $network ),
			// Positive when this server's clock is ahead.
			'offset_seconds' => (int) round( $server - ( $network + 0.5 ) ),
			'duration_ms'    => $elapsed,
		);
	}

	/**
	 * The checks of this server's connections that need a request: a request to the site
	 * itself (loopback), once more over IPv6, the site's addresses in DNS, and this server's
	 * public addresses as the platform sees them. A check that cannot run here is null.
	 *
	 * An IP version is chosen only by `CURLOPT_IPRESOLVE`, set on the `http_api_curl` hook,
	 * so a request is held to a version only when that hook fired for it (`fetch()`'s
	 * `forced`). Whether it fires is known only once the request was made: cURL may be
	 * present and still not run it, as when `curl_exec` is disabled and WordPress falls back
	 * to sockets. The model:
	 *
	 * - `loopback` asks for no version and is reported as it went.
	 * - `loopback_ipv6` is reported only when the hook held its request to IPv6; otherwise it
	 *   is null, as without cURL, because an unforced request says nothing about IPv6.
	 * - `server_ips` files an address under its own family, which shows the version the
	 *   request came over. When the hook did not force the first request, it is the one
	 *   unforced request of a server without cURL, and the second one is not made.
	 *
	 * @return array<string, mixed>
	 */
	public function connectivity(): array {
		$host = (string) wp_parse_url( Scope::network_installation() ? network_home_url() : home_url(), PHP_URL_HOST );

		return array(
			'loopback'      => $this->loopback( null ),
			'loopback_ipv6' => self::can_pick_ip_version() ? $this->loopback( 6 ) : null,
			'site_ipv4'     => $this->dns( $host, DNS_A ),
			'site_ipv6'     => $this->dns( $host, DNS_AAAA ),
			'server_ips'    => $this->server_ips(),
		);
	}

	/**
	 * The connectivity check as it may leave the site: every address replaced.
	 *
	 * @param array<string, mixed> $result {@see self::connectivity()}
	 * @return array<string, mixed>
	 */
	public static function masked( array $result ): array {
		foreach ( array( 'site_ipv4', 'site_ipv6' ) as $key ) {
			if ( is_array( $result[ $key ] ) ) {
				$result[ $key ] = array_fill( 0, count( $result[ $key ] ), SiteInformation::MASK );
			}
		}
		foreach ( $result['server_ips'] as $version => $ip ) {
			if ( null !== $ip ) {
				$result['server_ips'][ $version ] = SiteInformation::MASK;
			}
		}
		foreach ( array( 'loopback', 'loopback_ipv6' ) as $key ) {
			if ( isset( $result[ $key ]['error'] ) ) {
				// A connection error names the address it failed on.
				$result[ $key ]['error'] = (string) preg_replace( '/\b\d{1,3}(?:\.\d{1,3}){3}\b|\b[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}\b/i', SiteInformation::MASK, (string) $result[ $key ]['error'] );
			}
		}

		return $result;
	}

	/**
	 * One request to the site's own admin-ajax.php, answered by the plugin's ping, as
	 * WordPress's Site Health makes its loopback test.
	 *
	 * @param int|null $version 6 to connect over IPv6 only; null for the version the system picks.
	 * @return array{ok: bool, error: ?string, duration_ms: int}|null Null when the request could not be held to `$version`.
	 */
	private function loopback( ?int $version ): ?array {
		$url     = admin_url( 'admin-ajax.php' ) . '?action=' . DURABL_AJAX_PING;
		$started = microtime( true );
		$result  = $this->fetch(
			$url,
			$version,
			array(
				// The firewall lets the plugin's own loopback through.
				'headers'   => LoopbackDetector::loopback_header( $url ),
				'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
			)
		);
		$elapsed = (int) round( ( microtime( true ) - $started ) * 1000 );

		// The request went out on the version the system picked, so it tested no particular one.
		if ( null !== $version && empty( $result['forced'] ) ) {
			return null;
		}

		if ( isset( $result['error'] ) ) {
			return array(
				'ok'          => false,
				'error'       => mb_substr( (string) $result['error'], 0, self::ERROR_CHARS ),
				'duration_ms' => $elapsed,
			);
		}

		$ok = 200 === $result['status'] && false !== strpos( (string) $result['body'], DURABL_AJAX_PING . ':ok' );

		return array(
			'ok'          => $ok,
			/* translators: %d: HTTP status code. */
			'error'       => $ok ? null : sprintf( __( 'The site answered with HTTP %d instead of the plugin.', 'durabl' ), (int) $result['status'] ),
			'duration_ms' => $elapsed,
		);
	}

	/**
	 * This server's public IPv4 and IPv6 address: the address a request to the platform
	 * arrives from, asked over each version. Where the version cannot be chosen, one
	 * request fills the one it came over.
	 *
	 * @return array{ipv4: ?string, ipv6: ?string}
	 */
	private function server_ips(): array {
		$ips = array(
			'ipv4' => null,
			'ipv6' => null,
		);
		$url = untrailingslashit( $this->api->base() ) . self::CLIENT_ADDRESS_PATH;
		foreach ( self::can_pick_ip_version() ? array( 4, 6 ) : array( null ) as $version ) {
			$result = $this->fetch( $url, $version, array( 'user-agent' => PluginBuild::user_agent() ) );
			$ip     = self::public_address( $result );
			if ( null !== $ip ) {
				$is_ipv6 = false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );

				$ips[ $is_ipv6 ? 'ipv6' : 'ipv4' ] = $ip;
			}
			// Not held to the version asked for: cURL did not run the request, and it would
			// not run the next one either.
			if ( null !== $version && empty( $result['forced'] ) ) {
				break;
			}
		}

		return $ips;
	}

	/**
	 * The address the platform saw a request come from, or null when it did not answer with one.
	 *
	 * @param array<string, mixed> $result {@see self::fetch()}
	 */
	private static function public_address( array $result ): ?string {
		if ( isset( $result['error'] ) || 200 !== $result['status'] ) {
			return null;
		}
		$body = json_decode( (string) $result['body'], true );
		$ip   = is_array( $body ) ? ( $body['payload']['resource']['ip'] ?? null ) : null;

		return is_string( $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : null;
	}

	/**
	 * The addresses DNS gives the site's host, or null when the lookup failed.
	 *
	 * @param int $type DNS_A or DNS_AAAA.
	 * @return string[]|null
	 */
	protected function dns( string $host, int $type ): ?array {
		if ( '' === $host || ! function_exists( 'dns_get_record' ) ) {
			return null;
		}
		$records = @dns_get_record( $host, $type ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup warns; it is answered as null.
		if ( ! is_array( $records ) ) {
			return null;
		}

		$key = DNS_AAAA === $type ? 'ipv6' : 'ip';
		$ips = array();
		foreach ( $records as $record ) {
			if ( isset( $record[ $key ] ) && is_string( $record[ $key ] ) ) {
				$ips[] = $record[ $key ];
			}
		}

		return array_values( array_unique( $ips ) );
	}

	/**
	 * A GET through WordPress's HTTP API, over one IP version when asked.
	 *
	 * `forced` is true only when a version was asked for and the `http_api_curl` hook set it
	 * on the request's cURL handle. Without that, the request went out on the version the
	 * system picked: cURL is missing or did not run it, or WordPress answered before any
	 * transport did.
	 *
	 * @param int|null             $version 4 or 6, or null for the version the system picks.
	 * @param array<string, mixed> $args    Request arguments.
	 * @return array<string, mixed> `status`, `body` — or `error` — and `forced`
	 */
	protected function fetch( string $url, ?int $version, array $args = array() ): array {
		$pick   = null;
		$forced = false;
		if ( null !== $version ) {
			$pick = static function ( $handle ) use ( $version, &$forced ): void {
				// A resource on PHP 7, a CurlHandle from 8.0; the class is checked before use.
				// phpcs:ignore PHPCompatibility.Classes.NewClasses.curlhandleFound
				if ( is_resource( $handle ) || ( class_exists( \CurlHandle::class ) && $handle instanceof \CurlHandle ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WP exposes CURLOPT_IPRESOLVE only through the http_api_curl hook.
					curl_setopt( $handle, CURLOPT_IPRESOLVE, 6 === $version ? CURL_IPRESOLVE_V6 : CURL_IPRESOLVE_V4 ); // @phpstan-ignore argument.type (a resource on PHP 7, a CurlHandle from 8.0; the analysis reads one version's signature.)
					$forced = true;
				}
			};
			add_action( 'http_api_curl', $pick );
		}

		try {
			$response = wp_remote_get(
				$url,
				$args + array(
					'timeout'     => self::CHECK_TIMEOUT,
					'redirection' => 0,
				)
			);
		} finally {
			if ( null !== $pick ) {
				remove_action( 'http_api_curl', $pick );
			}
		}

		if ( is_wp_error( $response ) ) {
			return array(
				'error'  => $response->get_error_message(),
				'forced' => $forced,
			);
		}

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
			'forced' => $forced,
		);
	}

	/**
	 * Whether a request may be held to one IP version: only cURL lets WordPress choose it.
	 * Whether it was is known only after the request, from `fetch()`'s `forced`.
	 */
	private static function can_pick_ip_version(): bool {
		return function_exists( 'curl_version' ) && defined( 'CURLOPT_IPRESOLVE' ) && defined( 'CURL_IPRESOLVE_V6' );
	}

	/**
	 * A target's address: WordPress.org, or one on the API resolved as every platform call resolves it.
	 *
	 * @param string $target One of {@see self::TARGETS}.
	 */
	private function url( string $target ): string {
		if ( ! isset( self::PATHS[ $target ] ) ) {
			return self::WORDPRESS_ORG;
		}

		return untrailingslashit( $this->api->base() ) . self::PATHS[ $target ];
	}

	/**
	 * Through WordPress's HTTP API, as every platform call is made, on the chosen transport.
	 * When it runs on cURL, the handle is asked for its connection log, which is where the
	 * TLS version is.
	 *
	 * @return array<string, mixed> `status`, `bytes`, `log`, `date` — or `error` — and the `transport` it went on
	 */
	protected function request( string $url, string $transport ): array {
		$class = null;
		if ( self::TRANSPORT_AUTO !== $transport ) {
			$class = self::transport_class( $transport, $url );
			if ( null === $class ) {
				return array( 'error' => __( 'This transport is not available on this server', 'durabl' ) );
			}
		}

		$log = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory stream for cURL's log.
		// Null while no transport has the request: WordPress can refuse it before Requests runs.
		$used    = null;
		$capture = static function ( $handle ) use ( $log, &$used ): void {
			// The hook runs only for a request cURL makes.
			$used = self::TRANSPORT_CURL;
			// Without a stream for the log the request is made without one, and no TLS version is read.
			if ( false === $log ) {
				return;
			}
			curl_setopt( $handle, CURLOPT_VERBOSE, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
			curl_setopt( $handle, CURLOPT_STDERR, $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt
		};
		// Requests reads its `transport` option right after this hook.
		$pick = static function ( $url, $headers, $data, $type, &$options ) use ( $class, &$used ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
			// Sockets unless the cURL hook says otherwise.
			$used = self::TRANSPORT_STREAMS;
			if ( null !== $class ) {
				$options['transport'] = $class;
			}
		};
		add_action( 'http_api_curl', $capture );
		add_action( 'requests-requests.before_request', $pick, 10, 5 );

		try {
			$response = wp_remote_get(
				$url,
				array(
					'timeout'     => self::TIMEOUT,
					'redirection' => 0,
					// The plugin's own, as every platform call sends; WordPress.org gets no site address either.
					'user-agent'  => PluginBuild::user_agent(),
				)
			);
		} finally {
			remove_action( 'http_api_curl', $capture );
			remove_action( 'requests-requests.before_request', $pick, 10 );
		}

		$text = self::read_log( $log );
		if ( is_wp_error( $response ) ) {
			return array(
				'error'     => $response->get_error_message(),
				'transport' => $used,
			);
		}
		// A header sent twice comes back as a list.
		$date = wp_remote_retrieve_header( $response, 'date' );

		return array(
			'status'    => (int) wp_remote_retrieve_response_code( $response ),
			'bytes'     => strlen( (string) wp_remote_retrieve_body( $response ) ),
			'log'       => $text,
			'date'      => is_array( $date ) ? (string) reset( $date ) : $date,
			'transport' => $used,
		);
	}

	/**
	 * The Requests class of a transport, when it can serve this address here.
	 */
	private static function transport_class( string $transport, string $url ): ?string {
		$class = self::TRANSPORT_CLASSES[ $transport ] ?? null;
		if ( null === $class || ! class_exists( $class ) ) {
			return null;
		}
		$ssl = array( 'ssl' => 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) );

		return call_user_func( array( $class, 'test' ), $ssl ) ? $class : null;
	}

	/**
	 * What a log stream holds, and the stream closed.
	 *
	 * @param resource|false $log
	 */
	private static function read_log( $log ): string {
		if ( ! is_resource( $log ) ) {
			return '';
		}
		rewind( $log );
		$text = (string) stream_get_contents( $log );
		fclose( $log ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $text;
	}

	/**
	 * The TLS version cURL negotiated, from its connection log ("SSL connection using
	 * TLSv1.3 / …"); null for plain HTTP or a transport that keeps no log.
	 */
	public static function tls_version( string $log ): ?string {
		if ( 1 !== preg_match( '/SSL connection using (TLSv|SSLv)([\d.]+)/', $log, $match ) ) {
			return null;
		}

		return ( 'TLSv' === $match[1] ? 'TLS ' : 'SSL ' ) . $match[2];
	}
}
