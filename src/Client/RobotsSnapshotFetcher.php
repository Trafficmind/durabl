<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\RobotsSnapshotRequest;

defined( 'ABSPATH' ) || exit;

/** Unauthenticated, address-pinned fetches of the configured site's robots policy. */
class RobotsSnapshotFetcher {
	/**
	 * Classified as an unknown bot by the parser, which is why the AI crawler layer
	 * recognises the signed request instead ({@see \Durabl\Plugin\Waf\AiCrawler\AiCrawlerFirewall}).
	 */
	public const USER_AGENT = 'DurablRobotsSnapshot/1.0';

	public const MAX_BYTES     = 512 * 1024;
	private const MAX_HEADERS  = 32768;
	private const HTTP_SECONDS = 10;

	/** Request argument naming the call that {@see self::hooks()} acts on. */
	public const REQUEST_MARKER = 'durabl_robots_snapshot';

	/**
	 * The configured origin a request reached, keyed the way snapshots are
	 * ({@see self::configured_origin()}), or '' for another host or port.
	 *
	 * The scheme is the configured one, not the request's: behind a TLS terminator
	 * that does not pass HTTPS on, `is_ssl()` reads false for every visitor, and an
	 * event keyed `http://` would never meet the `https://` snapshot it is evaluated
	 * against. Host and port still have to match `home`, so no other site's traffic
	 * is attributed to it. Recording an observed address authorizes no outbound
	 * request to it.
	 */
	public static function observed_origin( string $authority ): string {
		$home     = wp_parse_url( (string) get_option( 'home', '' ) );
		$incoming = wp_parse_url( 'http://' . strtolower( $authority ) );
		if ( ! is_array( $home ) || ! is_array( $incoming ) || isset( $home['user'] ) || isset( $home['pass'] )
			|| isset( $incoming['user'] ) || isset( $incoming['pass'] ) || isset( $incoming['path'] ) || isset( $incoming['query'] ) || isset( $incoming['fragment'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $home['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $home['host'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || 1 !== preg_match( '/^[a-z0-9.\-\[\]:]+$/D', $host ) || strtolower( (string) ( $incoming['host'] ?? '' ) ) !== $host ) {
			return '';
		}
		$expected_port = (int) ( $home['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		$actual_port   = (int) ( $incoming['port'] ?? ( 'https' === $scheme ? 443 : 80 ) );
		if ( $expected_port < 1 || $expected_port > 65535 || $actual_port !== $expected_port ) {
			return '';
		}
		$port   = isset( $incoming['port'] ) && ( 'https' === $scheme ? 443 : 80 ) !== $incoming['port'] ? ':' . $incoming['port'] : '';
		$origin = $scheme . '://' . $host . $port;
		return strlen( $origin ) <= 255 ? $origin : '';
	}

	/** Never derive the origin from a visitor's Host header or a report parameter. */
	public static function configured_origin(): string {
		$parts = wp_parse_url( (string) get_option( 'home', '' ) );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || ! self::hostname( $host ) ) {
			return '';
		}
		$port = 'https' === $scheme ? 443 : 80;
		if ( isset( $parts['port'] ) && $port !== $parts['port'] ) {
			return '';
		}
		$origin = $scheme . '://' . $host;
		return strlen( $origin ) <= 255 ? $origin : '';
	}

	/**
	 * Retrieve a bounded current observation using a configured origin.
	 *
	 * @return array{outcome:string,http_status:int,body:string,source_url:string,ttl:int,content_type:string}
	 */
	public function fetch( string $origin ): array {
		$url      = $origin . '/robots.txt';
		$deadline = microtime( true ) + self::HTTP_SECONDS;
		for ( $hop = 0; $hop <= 2; ++$hop ) {
			if ( ! self::allowed_url( $url, $origin ) ) {
				return self::failure( 'unsafe_target' );
			}
			if ( ! $this->outbound_allowed( $url ) ) {
				return self::failure( 'outbound_blocked' );
			}
			$host = (string) wp_parse_url( $url, PHP_URL_HOST );
			$ips  = $this->resolve( $host );
			if ( array() === $ips || count( $ips ) > 32 ) {
				return self::failure( 'dns_unavailable' );
			}
			foreach ( $ips as $ip ) {
				if ( ! self::public_address( $ip ) ) {
					return self::failure( 'unsafe_target' );
				}
			}
			$remaining = (int) floor( ( $deadline - microtime( true ) ) * 1000 );
			if ( $remaining <= 0 ) {
				return self::failure( 'fetch_timeout' );
			}
			$response = $this->exchange( $url, $ips[0], $remaining );
			if ( isset( $response['outcome'] ) ) {
				return self::failure( $response['outcome'] );
			}
			$status  = $response['status'];
			$headers = $response['headers'];
			if ( in_array( $status, array( 301, 302, 303, 307, 308 ), true ) ) {
				if ( 2 === $hop || empty( $headers['location'] ) ) {
					return self::failure( 'redirect_limit', $status );
				}
				$next = $this->redirect_target( $headers['location'], $url );
				if ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && 'https' !== wp_parse_url( $next, PHP_URL_SCHEME ) ) {
					return self::failure( 'unsafe_target' );
				}
				$url = $next;
				continue;
			}
			if ( 200 === $status ) {
				if ( 1 === preg_match( '/(?:^|,)\s*no-store\b/i', $headers['cache-control'] ?? '' ) ) {
					return self::failure( 'uncacheable', $status, $url );
				}
				return array(
					'outcome'      => 'fetched',
					'http_status'  => $status,
					'body'         => $response['body'],
					'source_url'   => $url,
					'ttl'          => self::cache_ttl( $headers ),
					'content_type' => (string) substr( strtolower( trim( explode( ';', $headers['content-type'] ?? '' )[0] ) ), 0, 128 ),
				);
			}
			return self::failure( in_array( $status, array( 404, 410 ), true ) ? 'absent' : 'http_error', $status, $url );
		}
		return self::failure( 'redirect_limit' );
	}

	/**
	 * Same host and scheme, or a one-way upgrade to HTTPS. No private URL components.
	 *
	 * @phpstan-assert-if-true non-empty-string $url
	 */
	public static function allowed_url( string $url, string $origin ): bool {
		if ( strlen( $url ) > 2048 || 1 === preg_match( '/[^\x21-\x7e]|\\\\/', $url ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		$base  = wp_parse_url( $origin );
		if ( ! is_array( $parts ) || ! is_array( $base ) ) {
			return false;
		}
		foreach ( array( 'user', 'pass', 'query', 'fragment' ) as $component ) {
			if ( isset( $parts[ $component ] ) ) {
				return false;
			}
		}
		$scheme    = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host      = strtolower( (string) ( $parts['host'] ?? '' ) );
		$base_host = $base['host'] ?? '';
		$port      = 'https' === $scheme ? 443 : 80;
		return self::hostname( $host ) && $host === $base_host
			&& in_array( $scheme, array( $base['scheme'] ?? '', 'https' ), true )
			&& in_array( $scheme, array( 'http', 'https' ), true )
			&& ( ! isset( $parts['port'] ) || $parts['port'] === $port );
	}

	protected function redirect_target( string $location, string $current ): string {
		return \WP_Http::make_absolute_url( $location, $current );
	}

	/** Conservative global-unicast-only IPv6 and explicit IPv4 special-use exclusions. */
	public static function public_address( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		if ( false !== strpos( $ip, ':' ) ) {
			return IpUtil::cidr_contains( '2000::/3', $ip )
				&& ! IpUtil::in_ranges( $ip, array( '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20' ) );
		}
		return ! IpUtil::in_ranges( $ip, array( '0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3' ) );
	}

	private static function hostname( string $host ): bool {
		return strlen( $host ) <= 253 && false !== strpos( $host, '.' )
			&& 1 === preg_match( '/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+\z/D', $host );
	}

	/**
	 * Resolve once; the HTTP connection must use exactly one of these validated addresses.
	 *
	 * @return list<string>
	 */
	protected function resolve( string $host ): array {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return array();
		}
		// OS resolver timeouts apply separately from the HTTP deadline; no visitor runs this.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- resolver failures are recorded as a fixed outcome.
		$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
		$ips     = array();
		foreach ( is_array( $records ) ? $records : array() as $record ) {
			$ip = $record['ip'] ?? $record['ipv6'] ?? '';
			if ( is_string( $ip ) && '' !== $ip ) {
				$ips[] = $ip;
			}
		}
		return array_values( array_unique( $ips ) );
	}

	protected function outbound_allowed( string $url ): bool {
		if ( ( new \WP_Http() )->block_request( $url ) ) {
			return false;
		}
		$proxy = new \WP_HTTP_Proxy();
		// A forward proxy may resolve the hostname again; never bypass a required proxy.
		return ! $proxy->is_enabled() || ! $proxy->send_through_proxy( $url );
	}

	/**
	 * One GET through the WordPress HTTP API, pinned to `$ip` by the scoped hooks of {@see self::hooks()}.
	 *
	 * @return array{outcome:string}|array{status:int,body:string,headers:array<string,string>}
	 */
	protected function exchange( string $url, string $ip, int $milliseconds ): array {
		if ( ! $this->curl_available( $url ) ) {
			return array( 'outcome' => 'transport_unavailable' );
		}
		$state = array(
			'pinned'   => false,
			'overflow' => false,
			'encoded'  => false,
		);
		$args  = self::request_args( $milliseconds, bin2hex( random_bytes( 16 ) ), RobotsSnapshotRequest::sign( $url ) );
		$hooks = $this->hooks( $url, $ip, $milliseconds, $args, $state );
		foreach ( $hooks as $hook ) {
			if ( 'action' === $hook[0] ) {
				// @phpstan-ignore return.void (an 'action' entry carries a void callback, see hooks(); the tagged union is not narrowed through the list.)
				add_action( $hook[1], $hook[2], PHP_INT_MAX, $hook[3] );
			} else {
				add_filter( $hook[1], $hook[2], PHP_INT_MAX, $hook[3] );
			}
		}
		try {
			$response = $this->request( $url, $args );
		} finally {
			foreach ( $hooks as list( $type, $tag, $callback ) ) {
				if ( 'action' === $type ) {
					remove_action( $tag, $callback, PHP_INT_MAX );
				} else {
					remove_filter( $tag, $callback, PHP_INT_MAX );
				}
			}
		}
		return self::interpret( $response, $state );
	}

	/**
	 * Send the request with `wp_safe_remote_get()`. The target is always the `home` host, which
	 * its URL check accepts without a DNS lookup of its own, so the check adds only its scheme
	 * and credential rules.
	 *
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>|\WP_Error
	 */
	protected function request( string $url, array $args ) {
		return wp_safe_remote_get( $url, $args );
	}

	/**
	 * Requests picks its cURL transport whenever this holds, so no unpinned socket is opened.
	 * The test is Requests' own: `WpOrg\Requests` from WordPress 6.2, `Requests` before it.
	 */
	protected function curl_available( string $url ): bool {
		if ( ! defined( 'CURLOPT_RESOLVE' ) ) {
			return false;
		}
		$class = class_exists( 'WpOrg\Requests\Transport\Curl' ) ? 'WpOrg\Requests\Transport\Curl' : 'Requests_Transport_cURL';
		$test  = array( $class, 'test' );
		return class_exists( $class ) && is_callable( $test )
			&& (bool) call_user_func( $test, array( 'ssl' => 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ) );
	}

	/**
	 * Arguments the request is sent with; {@see self::hooks()} re-imposes them over every other filter.
	 *
	 * @return array<string,mixed>
	 */
	public static function request_args( int $milliseconds, string $marker, string $signature ): array {
		$headers = array(
			'Accept'          => 'text/plain',
			'Accept-Encoding' => 'identity',
		);
		if ( '' !== $signature ) {
			$headers[ RobotsSnapshotRequest::HEADER ] = $signature;
		}
		return array(
			'method'              => 'GET',
			'timeout'             => $milliseconds / 1000,
			'redirection'         => 0,
			'httpversion'         => '1.1',
			'user-agent'          => self::USER_AGENT,
			'reject_unsafe_urls'  => true,
			'blocking'            => true,
			'headers'             => $headers,
			'cookies'             => array(),
			'body'                => null,
			'compress'            => false,
			'sslverify'           => true,
			'stream'              => false,
			'filename'            => null,
			'limit_response_size' => self::MAX_BYTES + 1,
			self::REQUEST_MARKER  => $marker,
		);
	}

	/**
	 * The scoped hooks around one request, as `[type, tag, callback, accepted args]`, all at `PHP_INT_MAX`:
	 * - `http_request_args` restores this request's arguments (cookies, headers, TLS, no redirects);
	 * - `https_ssl_verify` keeps verification on with WordPress's CA bundle;
	 * - `http_api_curl` pins the address on the handle of the request carrying the marker;
	 * - `requests-requests.before_parse` drops an encoded body, which Requests would inflate without a limit.
	 *
	 * @param array<string,mixed>                             $args
	 * @param array{pinned:bool,overflow:bool,encoded:bool} $state Written by the callbacks.
	 * @return array<int,array{0:'filter',1:string,2:callable(mixed, mixed=):mixed,3:int}|array{0:'action',1:string,2:callable(mixed, mixed=, mixed=):void,3:int}>
	 */
	protected function hooks( string $url, string $ip, int $milliseconds, array $args, array &$state ): array {
		$bundle = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		$ca     = is_file( $bundle ) ? $bundle : true;
		$marker = (string) $args[ self::REQUEST_MARKER ];
		$lock   = static function ( $parsed, $target = '' ) use ( $url, $args ) {
			return $target === $url && is_array( $parsed ) ? array_merge( $parsed, $args ) : $parsed;
		};
		// WordPress before 5.1 passes no URL; the scope is this one call either way.
		$verify   = static function ( $value, $target = null ) use ( $url, $ca ) {
			return null === $target || $target === $url ? $ca : $value;
		};
		$progress = static function ( $handle, $expected, $received ) use ( &$state ): int {
			if ( $expected > self::MAX_BYTES || $received > self::MAX_BYTES ) {
				$state['overflow'] = true;
				return 1;
			}
			return 0;
		};
		$pin      = static function ( $handle, $parsed = array(), $target = '' ) use ( $url, $ip, $milliseconds, $marker, $progress, &$state ): void {
			// A resource on PHP 7, a CurlHandle from 8.0; the class is checked before use.
			// phpcs:ignore PHPCompatibility.Classes.NewClasses.curlhandleFound
			$curl = is_resource( $handle ) || ( class_exists( \CurlHandle::class ) && $handle instanceof \CurlHandle );
			if ( ! $curl || $target !== $url || ! is_array( $parsed ) || ( $parsed[ self::REQUEST_MARKER ] ?? null ) !== $marker ) {
				return;
			}
			foreach ( self::curl_options( $url, $ip, $milliseconds, $progress ) as $option => $value ) {
				if ( ! self::set_option( $handle, $option, $value ) ) {
					// An empty URL fails before connecting, so a partly pinned handle never connects.
					self::set_option( $handle, CURLOPT_URL, '' );
					return;
				}
			}
			$state['pinned'] = true;
		};
		$strip    = static function ( &$raw, $target = '' ) use ( $url, &$state ): void {
			$end = is_string( $raw ) && $target === $url ? strpos( $raw, "\r\n\r\n" ) : false;
			if ( false !== $end && 1 === preg_match( '/^content-encoding[ \t]*:/im', (string) substr( $raw, 0, $end ) ) ) {
				$raw              = substr( $raw, 0, $end + 4 );
				$state['encoded'] = true;
			}
		};
		return array(
			array( 'filter', 'http_request_args', $lock, 2 ),
			array( 'filter', 'https_ssl_verify', $verify, 2 ),
			array( 'action', 'http_api_curl', $pin, 3 ),
			array( 'action', 'requests-requests.before_parse', $strip, 2 ),
		);
	}

	/**
	 * Options set on the handle after Requests configured it; TLS verification and
	 * the CA bundle are applied by Requests afterwards, from {@see self::hooks()}'s filters.
	 *
	 * @param callable(mixed, mixed, mixed):int $progress
	 * @return array<int,mixed>
	 */
	public static function curl_options( string $url, string $ip, int $milliseconds, callable $progress ): array {
		$host    = (string) wp_parse_url( $url, PHP_URL_HOST );
		$port    = 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? 443 : 80;
		$options = array(
			CURLOPT_RESOLVE           => array( $host . ':' . $port . ':' . ( false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip ) ),
			CURLOPT_PROXY             => '',
			CURLOPT_FOLLOWLOCATION    => false,
			CURLOPT_MAXREDIRS         => 0,
			CURLOPT_CONNECTTIMEOUT_MS => min( 3000, $milliseconds ),
			CURLOPT_TIMEOUT_MS        => $milliseconds,
			CURLOPT_SSL_VERIFYPEER    => true,
			CURLOPT_SSL_VERIFYHOST    => 2,
			CURLOPT_NOPROGRESS        => false,
			CURLOPT_PROGRESSFUNCTION  => $progress,
		);
		if ( defined( 'CURLOPT_NOPROXY' ) ) {
			$options[ CURLOPT_NOPROXY ] = '*';
		}
		if ( defined( 'CURLOPT_CONNECT_TO' ) ) {
			$options[ CURLOPT_CONNECT_TO ] = array();
		}
		if ( defined( 'CURLOPT_HTTP_CONTENT_DECODING' ) ) {
			// Raw bytes only: nothing is decoded, so no decoding error makes Requests send the request again.
			$options[ CURLOPT_HTTP_CONTENT_DECODING ] = false;
		}
		return $options;
	}

	/**
	 * Set one option on the handle WordPress passed to `http_api_curl`.
	 *
	 * @param resource|object $handle A resource on PHP 7, a CurlHandle from 8.0.
	 * @param mixed           $value
	 */
	private static function set_option( $handle, int $option, $value ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- WordPress exposes the pinning options only through the http_api_curl hook.
		return curl_setopt( $handle, $option, $value ); // @phpstan-ignore argument.type (a resource on PHP 7, a CurlHandle from 8.0; the analysis reads one version's signature.)
	}

	/**
	 * The fixed outcome for an HTTP API answer, or the answer itself. Transport errors
	 * never pass through, and an answer the pin did not cover is discarded.
	 *
	 * @param array<string,mixed>|\WP_Error|mixed           $response
	 * @param array{pinned:bool,overflow:bool,encoded:bool} $state
	 * @return array{outcome:string}|array{status:int,body:string,headers:array<string,string>}
	 */
	public static function interpret( $response, array $state ): array {
		if ( is_wp_error( $response ) ) {
			if ( $state['overflow'] ) {
				return array( 'outcome' => 'response_too_large' );
			}
			return array( 'outcome' => 'http_request_not_executed' === $response->get_error_code() ? 'outbound_blocked' : 'fetch_failed' );
		}
		if ( ! is_array( $response ) || ! $state['pinned'] ) {
			return array( 'outcome' => 'transport_unavailable' );
		}
		$headers = self::combine_headers( wp_remote_retrieve_headers( $response ) );
		$body    = (string) wp_remote_retrieve_body( $response );
		if ( null === $headers || $state['overflow'] || strlen( $body ) > self::MAX_BYTES ) {
			return array( 'outcome' => 'response_too_large' );
		}
		if ( $state['encoded'] || isset( $headers['content-encoding'] ) ) {
			return array( 'outcome' => 'unsupported_encoding' );
		}
		if ( isset( $headers['content-range'] ) ) {
			return array( 'outcome' => 'partial_response' );
		}
		return array(
			'status'  => (int) wp_remote_retrieve_response_code( $response ),
			'body'    => $body,
			'headers' => $headers,
		);
	}

	/**
	 * Lower-cased names, repeated headers joined with ", "; null past {@see self::MAX_HEADERS}.
	 *
	 * @param mixed $raw An array or Requests' case-insensitive dictionary.
	 * @return array<string,string>|null
	 */
	public static function combine_headers( $raw ): ?array {
		$headers = array();
		$bytes   = 0;
		foreach ( is_iterable( $raw ) ? $raw : array() as $name => $values ) {
			$name = strtolower( trim( (string) $name ) );
			foreach ( (array) $values as $value ) {
				$value            = trim( (string) $value );
				$bytes           += strlen( $name ) + strlen( $value ) + 4;
				$headers[ $name ] = isset( $headers[ $name ] ) ? $headers[ $name ] . ', ' . $value : $value;
			}
		}
		return $bytes > self::MAX_HEADERS ? null : $headers;
	}

	/**
	 * Cache directives can shorten applicability, never increase the six-hour ceiling.
	 *
	 * @param array<string, string> $headers Lowercase header names.
	 */
	public static function cache_ttl( array $headers ): int {
		$control = strtolower( $headers['cache-control'] ?? '' );
		if ( 1 === preg_match( '/(?:^|,)\s*(?:no-cache|no-store)\b/', $control ) ) {
			return 0;
		}
		$ttl = 6 * HOUR_IN_SECONDS;
		if ( (bool) preg_match_all( '/(?:^|,)\s*max-age\s*=\s*"?(\d+)"?\s*(?=,|$)/', $control, $matches ) ) {
			$ttl = min( $ttl, min( array_map( 'intval', $matches[1] ) ) );
		} elseif ( false !== strpos( $control, 'max-age' ) ) {
			return 0;
		}
		return max( 0, $ttl - max( 0, (int) ( $headers['age'] ?? 0 ) ) );
	}

	/**
	 * An observation that fetched nothing, with the outcome that says why.
	 *
	 * @return array{outcome:string,http_status:int,body:string,source_url:string,ttl:int,content_type:string}
	 */
	private static function failure( string $outcome, int $status = 0, string $url = '' ): array {
		return array(
			'outcome'      => $outcome,
			'http_status'  => $status,
			'body'         => '',
			'source_url'   => $url,
			'ttl'          => 0,
			'content_type' => '',
		);
	}
}
