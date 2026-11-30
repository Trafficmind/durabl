<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The request-path half of the CORS policy: the headers front-end pages and REST
 * responses carry while the policy is switched on **and** its Allowed origins row is
 * ticked and serves at least one origin ({@see self::allowed_origins()}). Without that
 * row the policy does nothing at all, and core's REST answer stays as it is.
 *
 * - Front-end pages (`send_headers`): the ticked rows, a header already set by the
 *   theme, another plugin or core left alone. When the policy sends its own
 *   `Access-Control-Allow-Origin`, any `Access-Control-Allow-Credentials` already set is
 *   removed. A preflight (`OPTIONS` with `Origin` and `Access-Control-Request-Method`)
 *   the policy allows an origin for is answered here with `204` and no page; any other
 *   preflight carries on to WordPress.
 * - REST responses (`rest_pre_serve_request`, after core's `rest_send_cors_headers()`):
 *   the policy replaces core's answer, which echoes any origin with credentials allowed.
 *   Every `Access-Control-*` header is removed and only the ticked rows are sent. An
 *   origin core itself trusts ({@see self::core_trusts()}: the home and admin hosts plus
 *   the `allowed_http_origins` filter) keeps core's answer untouched: wp-admin may run on
 *   another origin than the REST API (`www` or not, a mapped domain), and the block
 *   editor needs core's credentialed answer there. Core still answers the REST preflight
 *   itself (`rest_handle_options_request()`).
 * - wp-admin, `admin-ajax.php`, `wp-login.php` and `xmlrpc.php` are not covered: none
 *   runs `send_headers` or the REST server.
 *
 * `Access-Control-Allow-Origin` holds one value: `*`, or the request's own origin when
 * it is on the list (with `Vary: Origin`, also sent when it is not, so a cache keeps the
 * answers apart). An origin not on the list gets no CORS header at all.
 * Allowed methods, allowed headers and the preflight cache time are preflight headers;
 * exposed headers belong on the actual response.
 *
 * `Access-Control-Allow-Credentials: true` goes on REST responses only, and only beside
 * an origin this policy echoed from its list. A front-end page carries nonces a
 * signed-in visitor's cookies unlock, so it is never readable cross-origin with them.
 */
final class CorsHeaders {

	/** After core's `rest_send_cors_headers()`, which runs at the default priority. */
	private const REST_PRIORITY = 11;

	private const DEFAULT_PORTS = array(
		'http'  => 80,
		'https' => 443,
	);

	public static function register_hooks(): void {
		if ( ! SecurityHeaderSettings::enabled( SecurityHeaderSettings::POLICY_CORS )
			|| array() === self::allowed_origins( SecurityHeaderSettings::cors() )
		) {
			return;
		}

		add_action( 'send_headers', array( self::class, 'send_front_headers' ) );
		add_filter( 'rest_pre_serve_request', array( self::class, 'send_rest_headers' ), self::REST_PRIORITY );
	}

	/**
	 * `send_headers`. A preflight this policy answers ends the request here: WordPress
	 * would otherwise render the page for an `OPTIONS` request.
	 */
	public static function send_front_headers(): void {
		if ( headers_sent() ) {
			return;
		}

		$preflight = self::is_preflight( self::preflight_fields() );
		$plan      = self::plan( SecurityHeaderSettings::cors(), (string) get_http_origin(), $preflight, ResponseHeaders::present(), false );

		self::apply( $plan );

		if ( $preflight && self::answers_preflight( $plan ) ) {
			status_header( 204 );
			exit;
		}
	}

	/**
	 * `rest_pre_serve_request`: replace core's CORS headers with the policy's, except
	 * for an origin core itself trusts.
	 *
	 * @param mixed $served
	 * @return mixed
	 */
	public static function send_rest_headers( $served ) {
		$origin = (string) get_http_origin();

		if ( ! headers_sent() && ! self::core_trusts( $origin ) ) {
			$preflight = self::is_preflight( self::preflight_fields() );

			self::apply( self::plan( SecurityHeaderSettings::cors(), $origin, $preflight, ResponseHeaders::present(), true ) );
		}

		return $served;
	}

	/**
	 * Whether a REST request comes from an origin core trusts: `get_allowed_http_origins()`,
	 * the home and admin hosts plus any the `allowed_http_origins` filter adds. Compared as
	 * {@see self::is_listed()} compares. Not `is_allowed_http_origin()`: its singular
	 * `allowed_http_origin` filter can answer yes for every origin, which would leave
	 * core's echo-any-origin answer on every request.
	 */
	public static function core_trusts( string $origin ): bool {
		$trusted = get_allowed_http_origins();

		return is_array( $trusted ) && self::is_listed( $origin, array_filter( $trusted, 'is_string' ) );
	}

	/**
	 * The origins the Allowed origins row serves: `[ '*' ]`, or the listed origins that
	 * parse. Empty while the policy is off, the row is unticked or refused, or no listed
	 * origin parses — the policy then sends nothing and leaves core's REST answer alone.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return string[]
	 */
	public static function allowed_origins( array $policy ): array {
		$row = $policy['fields'][ CorsPolicy::ALLOW_ORIGIN ];
		if ( ! $policy['enabled'] || ! $row['send'] ) {
			return array();
		}

		$error = CorsPolicy::errors( $policy )[ CorsPolicy::ALLOW_ORIGIN ] ?? null;
		if ( null !== $error && CorsPolicy::ERROR_ORIGIN !== $error ) {
			return array();
		}

		$listed = trim( (string) $row['value'] );
		if ( '*' === $listed ) {
			return array( '*' );
		}

		// A list saved before the rules matched the matcher's grammar keeps serving the
		// origins in it that parse; the others could never match a request. The card shows
		// the error until it is corrected.
		return array_values( array_filter( CorsPolicy::words( $listed ), array( CorsPolicy::class, 'is_origin' ) ) );
	}

	/**
	 * Whether a front-end preflight is this policy's to answer: only when the plan sends
	 * an `Access-Control-Allow-Origin`. A preflight it allows nothing for is left to
	 * WordPress and any other handler.
	 *
	 * @param array{remove: string[], send: array<int, array{0: string, 1: string, 2: bool}>} $plan
	 */
	public static function answers_preflight( array $plan ): bool {
		return self::sends_allow_origin( $plan['send'] );
	}

	/**
	 * Whether the headers to send include `Access-Control-Allow-Origin`.
	 *
	 * @param array<int, array{0: string, 1: string, 2: bool}> $send
	 */
	private static function sends_allow_origin( array $send ): bool {
		foreach ( $send as $header ) {
			if ( CorsPolicy::HEADERS[ CorsPolicy::ALLOW_ORIGIN ] === $header[0] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The three request fields {@see self::is_preflight()} reads.
	 *
	 * @return array<string,string>
	 */
	private static function preflight_fields(): array {
		$fields = array();
		foreach ( array( 'REQUEST_METHOD', 'HTTP_ORIGIN', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' ) as $key ) {
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$fields[ $key ] = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
			}
		}

		return $fields;
	}

	/**
	 * Whether a request is a CORS preflight.
	 *
	 * @param array<string, mixed> $server The request fields, as {@see self::preflight_fields()} reads them.
	 */
	public static function is_preflight( array $server ): bool {
		return 'OPTIONS' === ( $server['REQUEST_METHOD'] ?? '' )
			&& ! empty( $server['HTTP_ORIGIN'] )
			&& ! empty( $server['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] );
	}

	/**
	 * What to change on the response: the headers to remove and the ones to send, each as
	 * `[ name, value, replace ]`. On REST (`$override`) every `Access-Control-*` header is
	 * removed, but only when the policy serves an origin. On a front-end page only an
	 * `Access-Control-Allow-Credentials` is removed, and only beside the policy's own
	 * `Access-Control-Allow-Origin`.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @param array<string, string[]>                                                      $present Values by lowercase header name.
	 * @return array{remove: string[], send: array<int, array{0: string, 1: string, 2: bool}>}
	 */
	public static function plan( array $policy, string $origin, bool $preflight, array $present, bool $override ): array {
		$remove = $override && array() !== self::allowed_origins( $policy ) ? array_values( CorsPolicy::HEADERS ) : array();
		foreach ( $remove as $name ) {
			unset( $present[ strtolower( $name ) ] );
		}

		$send = array();
		foreach ( self::headers( $policy, $origin, $preflight, $override ) as $name => $value ) {
			if ( 'Vary' === $name ) {
				if ( ! self::varies_by_origin( $present['vary'] ?? array() ) ) {
					$send[] = array( $name, $value, false );
				}
				continue;
			}

			if ( ! isset( $present[ strtolower( $name ) ] ) ) {
				$send[] = array( $name, $value, true );
			}
		}

		// A credentials header someone else set must not make a front-end page readable
		// with cookies from the origin this policy allowed.
		if ( ! $override && self::sends_allow_origin( $send ) ) {
			$remove[] = CorsPolicy::HEADERS[ CorsPolicy::ALLOW_CREDENTIALS ];
		}

		return array(
			'remove' => $remove,
			'send'   => $send,
		);
	}

	/**
	 * The CORS headers a request gets under a policy: only ticked, valid rows, and none
	 * while the policy is off or serves no origin ({@see self::allowed_origins()}).
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @param bool                                                                         $credentials Whether this response may allow credentials (REST only).
	 * @return array<string, string>
	 */
	public static function headers( array $policy, string $origin, bool $preflight, bool $credentials = false ): array {
		$origins = self::allowed_origins( $policy );
		if ( array() === $origins ) {
			return array();
		}

		$errors = CorsPolicy::errors( $policy );
		$fields = array();
		foreach ( $policy['fields'] as $key => $entry ) {
			if ( $entry['send'] && ! isset( $errors[ $key ] ) ) {
				$fields[ $key ] = $entry['value'];
			}
		}

		$headers = array();
		$vary    = false;

		if ( array( '*' ) === $origins ) {
			$headers['Access-Control-Allow-Origin'] = '*';
		} else {
			if ( ! self::is_listed( $origin, $origins ) ) {
				return array( 'Vary' => 'Origin' );
			}

			$headers['Access-Control-Allow-Origin'] = $origin;
			$vary                                   = true;
		}

		if ( $credentials && $vary && true === ( $fields[ CorsPolicy::ALLOW_CREDENTIALS ] ?? false ) ) {
			$headers['Access-Control-Allow-Credentials'] = 'true';
		}

		if ( $preflight ) {
			if ( isset( $fields[ CorsPolicy::ALLOW_METHODS ] ) ) {
				$headers['Access-Control-Allow-Methods'] = implode( ', ', $fields[ CorsPolicy::ALLOW_METHODS ] );
			}
			if ( isset( $fields[ CorsPolicy::ALLOW_HEADERS ] ) ) {
				$headers['Access-Control-Allow-Headers'] = implode( ', ', CorsPolicy::words( (string) $fields[ CorsPolicy::ALLOW_HEADERS ] ) );
			}
			if ( isset( $fields[ CorsPolicy::MAX_AGE ] ) ) {
				$headers['Access-Control-Max-Age'] = (string) CorsPolicy::seconds( (string) $fields[ CorsPolicy::MAX_AGE ] );
			}
		} elseif ( isset( $fields[ CorsPolicy::EXPOSE_HEADERS ] ) ) {
			$headers['Access-Control-Expose-Headers'] = implode( ', ', CorsPolicy::words( (string) $fields[ CorsPolicy::EXPOSE_HEADERS ] ) );
		}

		if ( $vary ) {
			$headers['Vary'] = 'Origin';
		}

		return $headers;
	}

	/**
	 * Whether a request's origin is one of the listed ones: scheme, host and port equal,
	 * the scheme and host compared case-insensitively and a default port matching its
	 * absence.
	 *
	 * @param string[] $listed
	 */
	public static function is_listed( string $origin, array $listed ): bool {
		$key = self::origin_key( $origin );
		if ( null === $key ) {
			return false;
		}

		foreach ( $listed as $candidate ) {
			if ( self::origin_key( $candidate ) === $key ) {
				return true;
			}
		}

		return false;
	}

	private static function origin_key( string $origin ): ?string {
		$parts = CorsPolicy::origin_parts( $origin );
		if ( null === $parts ) {
			return null;
		}

		return $parts[0] . '://' . $parts[1] . ':' . ( $parts[2] ?? self::DEFAULT_PORTS[ $parts[0] ] );
	}

	/**
	 * Whether the response already varies by origin (or by everything).
	 *
	 * @param string[] $values Every `Vary` value the response carries.
	 */
	private static function varies_by_origin( array $values ): bool {
		foreach ( $values as $value ) {
			foreach ( explode( ',', strtolower( $value ) ) as $token ) {
				$token = trim( $token );
				if ( 'origin' === $token || '*' === $token ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Carry out a {@see self::plan()} on the response.
	 *
	 * @param array{remove: string[], send: array<int, array{0: string, 1: string, 2: bool}>} $plan
	 */
	private static function apply( array $plan ): void {
		foreach ( $plan['remove'] as $name ) {
			header_remove( $name );
		}

		foreach ( $plan['send'] as $header ) {
			ResponseHeaders::send( $header[0], $header[1], $header[2] );
		}
	}
}
