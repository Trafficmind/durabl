<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Central HTTP client for all Trafficmind platform API calls.
 *
 * Thin shell around wp_remote_request(): builds URL, encodes JSON body, parses
 * JSON response, throws ApiException on transport/server errors. Pure transport
 * layer — no per-endpoint methods. Endpoints live in callers (services /
 * controllers) so the platform routing can evolve without touching this class.
 */
class ApiClient {
	/**
	 * Deployment config, **network-scoped** ({@see NetworkOptions}): one network
	 * talks to one panel. Read through {@see self::resolve_network_option()}, which keeps the env
	 * var and the PHP constant ahead of it.
	 */
	public const OPTION_BASE_URL = DURABL_PREFIX . 'api_base_url';

	/** Env var or `wp-config.php` constant overriding the base URL. */
	public const OVERRIDE_BASE_URL = 'DURABL_TM_API_BASE_URL';

	protected const DEFAULT_BASE_URL = 'https://api.durabl.net';
	protected const NAMESPACE_PATH   = '/plugin/v1';

	/**
	 * Ceiling on how long any single panel call can occupy the PHP request. Public
	 * because a caller that throttles its own calls has to know it: a floor shorter
	 * than this would expire mid-flight and stop being a floor (see
	 * {@see \Durabl\Plugin\Service\LicenseService::sync()}).
	 */
	public const TIMEOUT_SECONDS = 30;

	/**
	 * The default timeout of a call made while a person waits — the plugin's own REST
	 * routes, which every admin screen calls — so a panel that does not answer does not
	 * hold the screen for the host's whole time limit. Cron, WP-CLI and the background
	 * steps keep TIMEOUT_SECONDS. A timeout the caller chose for its screen (the Whois lookup's 12 s)
	 * is kept.
	 */
	public const ADMIN_TIMEOUT_SECONDS = 10;

	/**
	 * Site transient: the panel did not answer a call given the default timeout (a transport
	 * error, a timeout, a 502, 503 or 504 not in the panel's own envelope — {@see self::note_answer()}).
	 * For {@see self::UNAVAILABLE_SECONDS} a call made for an admin screen fails at once
	 * instead of waiting out its timeout again; background calls keep trying, and so does
	 * uninstall, which has no second chance to release what it holds on the panel.
	 */
	public const UNAVAILABLE_TRANSIENT = DURABL_PREFIX . 'panel_unavailable';

	/** The unavailability window, shared by every screen of the network. */
	public const UNAVAILABLE_SECONDS = 2 * MINUTE_IN_SECONDS;

	/**
	 * Whether this request dispatched one of the plugin's REST routes.
	 *
	 * @var bool
	 */
	private static $admin = false;

	/**
	 * The token {@see self::post_as()} sends in place of the stored one.
	 *
	 * @var string|null
	 */
	private $token_override;

	/**
	 * Whether the call in flight goes to a route that serves a refused token anonymously
	 * ({@see self::post_soft_auth()}), so its answer says nothing about the token.
	 *
	 * @var bool
	 */
	private $soft_auth = false;

	/**
	 * Whether the call in flight ignores the unavailability window ({@see self::post_teardown()}).
	 *
	 * @var bool
	 */
	private $teardown = false;

	/**
	 * A ceiling the request has lowered every call to ({@see self::cap_timeout()}).
	 *
	 * @var int|null
	 */
	private static $cap;

	/**
	 * HTTP statuses that mean the installation token was rejected.
	 *
	 * The platform auth contract returns 401 for an invalid or revoked token.
	 * 403 is intentionally excluded: the platform also uses it for
	 * permission/premium gates and its error envelope currently does not expose
	 * a token-specific machine-readable type.
	 */
	private const RECONNECT_STATUSES = array( 401 );

	// Hard cap on binary downloads. Keeps a buggy or hostile upstream from
	// streaming a multi-GB body into PHP memory through request_raw().
	private const MAX_RAW_RESPONSE_BYTES = 50 * 1024 * 1024;

	// Retry budget for request_raw() against transient transport errors and
	// 5xx responses. Stays low: snapshots fall back to the daily refresh tick,
	// so we don't want to compound a slow upstream by spinning on it.
	private const RAW_RETRY_ATTEMPTS = 2;
	private const RAW_RETRY_DELAY_US = 500000;

	/**
	 * File uploads carry more bytes than JSON calls, so they get a longer budget.
	 */
	private const MULTIPART_TIMEOUT_SECONDS = 60;

	/** Applies {@see self::ADMIN_TIMEOUT_SECONDS} to the plugin's own REST routes. */
	public static function register(): void {
		add_filter( 'rest_pre_dispatch', array( self::class, 'on_rest_dispatch' ), 10, 3 );
	}

	/**
	 * Both transports of the admin screens dispatch here: `/wp-json` and the admin-ajax
	 * proxy, whose `rest_do_request()` applies the same filter.
	 *
	 * @param mixed $result Passed through untouched.
	 * @return mixed
	 */
	public static function on_rest_dispatch( $result, \WP_REST_Server $server, \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		if ( 0 === strpos( strtolower( $request->get_route() ), '/durabl/v1/' ) ) {
			self::$admin = true;
		}

		return $result;
	}

	/**
	 * Lower the timeout ceiling for the rest of this request; a lower cap already set wins.
	 * Uninstall caps its panel calls, which share the host's time limit with the teardown.
	 */
	public static function cap_timeout( int $seconds ): void {
		self::$cap = null === self::$cap ? $seconds : min( self::$cap, $seconds );
	}

	/** Test seam: drop what {@see self::cap_timeout()} and {@see self::on_rest_dispatch()} set. */
	public static function reset_timeout_cap(): void {
		self::$admin = false;
		self::$cap   = null;
	}

	/** How long a JSON call left at the default timeout may take in this request. */
	public static function timeout_ceiling(): int {
		$ceiling = self::$admin ? self::ADMIN_TIMEOUT_SECONDS : self::TIMEOUT_SECONDS;

		return null !== self::$cap ? min( $ceiling, self::$cap ) : $ceiling;
	}

	/**
	 * Fail a call for an admin screen while the unavailability window is open: it would only wait
	 * out its timeout again. Thrown as a transport failure, which every caller already
	 * reports as "Trafficmind is unavailable".
	 */
	private static function refuse_while_unavailable(): void {
		if ( self::$admin && false !== get_site_transient( self::UNAVAILABLE_TRANSIENT ) ) {
			throw new ApiException( 'Trafficmind API request skipped: the panel did not answer a moment ago.' );
		}
	}

	/** Statuses that mean the panel itself is down, not that one route failed. */
	private const UNAVAILABLE_STATUSES = array( 502, 503, 504 );

	/**
	 * Open the unavailability window on an answer that means the panel is down: a
	 * transport error or a gateway status. Only a call given at least the default
	 * timeout counts: one that chose a shorter timeout for itself (the visitor's IP
	 * check, 2 s) times out on a panel that is merely slow, and a 500 is one route's
	 * failure, so either would shut every admin screen out of a working panel. So is
	 * a gateway status in the panel's own error envelope: the panel answered, and one
	 * route reports a service behind it down (the VPN promo codes, ApexGuard's outage).
	 *
	 * @param array<string, mixed>|\WP_Error $response
	 * @param bool                           $default_timeout Whether the call waited at least the default timeout.
	 */
	private static function note_answer( $response, bool $default_timeout ): void {
		if ( ! $default_timeout ) {
			return;
		}
		if ( is_wp_error( $response ) ) {
			set_site_transient( self::UNAVAILABLE_TRANSIENT, 1, self::UNAVAILABLE_SECONDS );
			return;
		}
		if ( in_array( (int) wp_remote_retrieve_response_code( $response ), self::UNAVAILABLE_STATUSES, true ) && ! self::panel_envelope( $response ) ) {
			set_site_transient( self::UNAVAILABLE_TRANSIENT, 1, self::UNAVAILABLE_SECONDS );
		}
	}

	/**
	 * Whether the body is the panel's error envelope — an `error.type`, as
	 * {@see self::error_from_response()} reads it. A proxy or ingress page in front of
	 * the panel, HTML or JSON, carries none.
	 *
	 * @param array<string, mixed> $response
	 */
	private static function panel_envelope( array $response ): bool {
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $data )
			&& isset( $data['error']['type'] )
			&& is_string( $data['error']['type'] )
			&& '' !== $data['error']['type'];
	}

	/** A call's timeout: the default follows {@see self::timeout_ceiling()}, a chosen one only the cap. */
	private static function timeout_for( int $timeout ): int {
		if ( self::TIMEOUT_SECONDS === $timeout ) {
			return self::timeout_ceiling();
		}

		return min( $timeout, null !== self::$cap ? self::$cap : self::TIMEOUT_SECONDS );
	}

	/**
	 * GET request.
	 *
	 * @param array<string, scalar> $query
	 * @return array<string, mixed>
	 */
	public function get( string $path, array $query = array(), bool $requires_auth = true ): array {
		return $this->request( 'GET', $path, null, $query, $requires_auth );
	}

	/**
	 * Conditional GET that surfaces the HTTP status so callers can honour a
	 * `304 Not Modified`. Unlike get(), a 304 is returned (not thrown) with an
	 * empty body; any other non-2xx still throws an ApiException.
	 *
	 * @param string|null $etag ETag value to echo back via If-None-Match (sent
	 *                          quoted); null/empty issues an unconditional GET.
	 * @return array{status:int, data:array<string, mixed>}
	 */
	public function get_conditional( string $path, ?string $etag = null, bool $requires_auth = true ): array {
		self::refuse_while_unavailable();

		$headers = array_merge(
			array(
				'Accept'     => 'application/json',
				'User-Agent' => $this->user_agent(),
			),
			PanelScope::headers( $path )
		);

		if ( null !== $etag && '' !== $etag ) {
			$headers['If-None-Match'] = '"' . trim( $etag, '"' ) . '"';
		}

		if ( $requires_auth ) {
			$headers = $this->apply_auth_headers( $headers );
		}

		$response = wp_remote_request(
			$this->build_url( $path, array(), $requires_auth ),
			array(
				'method'    => 'GET',
				'headers'   => $headers,
				'timeout'   => self::timeout_ceiling(),
				'sslverify' => true,
			)
		);
		self::note_answer( $response, true );

		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( 'Trafficmind API request failed: ' . $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$this->inspect_connection_status( $status, $requires_auth );

		if ( 304 === $status ) {
			return array(
				'status' => 304,
				'data'   => array(),
			);
		}

		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = '' === $raw ? array() : json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( "Trafficmind API returned an unexpected response shape [$status]: expected a JSON object, got " . gettype( $data ) . '.', $status );
		}

		if ( $status < 200 || $status >= 300 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw $this->error_from_response( $status, $data, $response );
		}

		return array(
			'status' => $status,
			'data'   => $data,
		);
	}

	/**
	 * POST request.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>
	 */
	public function post( string $path, ?array $body = null, bool $requires_auth = true ): array {
		return $this->request( 'POST', $path, $body, array(), $requires_auth );
	}

	/**
	 * POST under a given installation token instead of the stored one, for the one
	 * call made after the stored token is gone: repeating a disconnect the panel did
	 * not confirm. The call says nothing about the stored connection, so the
	 * reconnect flag is neither raised nor cleared by its answer.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>
	 */
	public function post_as( string $token, string $path, ?array $body = null ): array {
		$this->token_override = $token;
		try {
			return $this->post_teardown( $path, $body );
		} finally {
			$this->token_override = null;
		}
	}

	/**
	 * POST with the stored installation token to a route that also serves anonymous
	 * callers and answers a refused token as one, never with a 401. A 2xx there does
	 * not mean the token was accepted, so the reconnect flag is neither raised nor
	 * cleared by its answer: clearing it could undo a 401 another request just received.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>
	 */
	public function post_soft_auth( string $path, ?array $body = null ): array {
		$this->soft_auth = true;
		try {
			return $this->request( 'POST', $path, $body );
		} finally {
			$this->soft_auth = false;
		}
	}

	/**
	 * POST that ignores the unavailability window: the disconnect and its repeat. The
	 * window spares a screen a second wait, but a refused disconnect is no answer from
	 * the panel — it would be counted as a failed attempt, or a click on "Try again"
	 * would be refused without a request.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>
	 */
	public function post_teardown( string $path, ?array $body = null ): array {
		$this->teardown = true;
		try {
			return $this->request( 'POST', $path, $body );
		} finally {
			$this->teardown = false;
		}
	}

	/**
	 * PUT request.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>
	 */
	public function put( string $path, ?array $body = null, bool $requires_auth = true ): array {
		return $this->request( 'PUT', $path, $body, array(), $requires_auth );
	}

	/**
	 * PATCH request.
	 *
	 * @param array<string, mixed>|null $body
	 * @return array<string, mixed>
	 */
	public function patch( string $path, ?array $body = null, bool $requires_auth = true ): array {
		return $this->request( 'PATCH', $path, $body, array(), $requires_auth );
	}

	/**
	 * DELETE request.
	 *
	 * @return array<string, mixed>
	 */
	public function delete( string $path, bool $requires_auth = true ): array {
		return $this->request( 'DELETE', $path, null, array(), $requires_auth );
	}

	/**
	 * Low-level entry point. Verb-specific helpers above delegate here.
	 *
	 * @param array<string, mixed>|null $body
	 * @param array<string, scalar>     $query
	 * @param int                       $timeout Seconds; shorter than the default only for a
	 *                                           call made inside an interactive request that
	 *                                           degrades on failure (a password save).
	 * @return array<string, mixed>
	 */
	public function request(
		string $method,
		string $path,
		?array $body = null,
		array $query = array(),
		bool $requires_auth = true,
		int $timeout = self::TIMEOUT_SECONDS
	): array {
		return $this->request_with_status( $method, $path, $body, $query, $requires_auth, $timeout )['data'];
	}

	/**
	 * {@see self::request()}, answering the HTTP status beside the decoded body — for
	 * the one call whose answer differs by status alone: `POST /connect-domain` answers
	 * `201 Created` when it created the zone and `200 OK` when it bound one that
	 * already existed, with the same body shape either way. A non-2xx still throws.
	 *
	 * @param array<string, mixed>|null $body
	 * @param array<string, scalar>     $query
	 * @param int                       $timeout Seconds; see {@see self::request()}.
	 * @return array{status: int, data: array<string, mixed>}
	 */
	public function request_with_status(
		string $method,
		string $path,
		?array $body = null,
		array $query = array(),
		bool $requires_auth = true,
		int $timeout = self::TIMEOUT_SECONDS
	): array {
		if ( ! $this->teardown ) {
			self::refuse_while_unavailable();
		}

		$method    = strtoupper( $method );
		$body_json = null;
		if ( null !== $body ) {
			// Unescaped: the panel measures the bytes it receives (the audit log's
			// per-record limit), and an escaped non-ASCII character is six of them
			// where the character itself is two. Valid JSON either way.
			$encoded = wp_json_encode( $body, JSON_UNESCAPED_UNICODE );
			if ( false === $encoded ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new ApiException( 'Trafficmind API request body could not be JSON-encoded: ' . json_last_error_msg() );
			}
			$body_json = $encoded;
		}
		$url = $this->build_url( $path, $query, $requires_auth );

		$headers = array_merge(
			array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
				'User-Agent'   => $this->user_agent(),
			),
			PanelScope::headers( $path )
		);

		if ( $requires_auth ) {
			$headers = $this->apply_auth_headers( $headers );
		}

		$args = array(
			'method'    => $method,
			'headers'   => $headers,
			'timeout'   => self::timeout_for( $timeout ),
			'sslverify' => true,
		);

		if ( null !== $body_json && 'GET' !== $method ) {
			$args['body'] = $body_json;
		}

		$response = wp_remote_request( $url, $args );
		self::note_answer( $response, $timeout >= self::TIMEOUT_SECONDS );
		$data = $this->parse_response( $response, $requires_auth );

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'data'   => $data,
		);
	}

	/**
	 * Multipart/form-data POST for file uploads.
	 *
	 * WordPress' HTTP API does not assemble a multipart body with file parts from
	 * a `body` array (an array is encoded as application/x-www-form-urlencoded), so
	 * the body is built by hand here. URL building, auth, and response parsing are
	 * shared with request().
	 *
	 * @param array<string, scalar>                                                                       $fields Scalar form fields (name => value).
	 * @param array<int, array{name:string, filename:string, contents:string, content_type?:string}>      $files  File parts.
	 * @return array<string, mixed>
	 */
	public function post_multipart( string $path, array $fields = array(), array $files = array(), bool $requires_auth = true ): array {
		self::refuse_while_unavailable();

		$boundary = '----DurablBoundary' . bin2hex( random_bytes( 16 ) );
		$body     = $this->build_multipart_body( $boundary, $fields, $files );

		$headers = array_merge(
			array(
				'Accept'       => 'application/json',
				'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
				'User-Agent'   => $this->user_agent(),
			),
			PanelScope::headers( $path )
		);

		if ( $requires_auth ) {
			$headers = $this->apply_auth_headers( $headers );
		}

		$args = array(
			'method'    => 'POST',
			'headers'   => $headers,
			'body'      => $body,
			'timeout'   => self::MULTIPART_TIMEOUT_SECONDS,
			'sslverify' => true,
		);

		$response = wp_remote_request( $this->build_url( $path, array(), $requires_auth ), $args );
		self::note_answer( $response, true );

		return $this->parse_response( $response, $requires_auth );
	}

	/**
	 * Assemble a multipart/form-data body. The boundary is passed without the
	 * leading `--`; each part prepends it and the body closes with `--<boundary>--`.
	 * Line breaks are CRLF per RFC 7578.
	 *
	 * @param array<string, scalar>                                                                  $fields
	 * @param array<int, array{name:string, filename:string, contents:string, content_type?:string}> $files
	 */
	private function build_multipart_body( string $boundary, array $fields, array $files ): string {
		$eol  = "\r\n";
		$body = '';

		foreach ( $fields as $name => $value ) {
			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . $name . '"' . $eol . $eol;
			$body .= (string) $value . $eol;
		}

		foreach ( $files as $file ) {
			$field_name   = (string) ( $file['name'] ?? 'file' );
			$filename     = (string) ( $file['filename'] ?? '' );
			$content_type = (string) ( $file['content_type'] ?? 'application/octet-stream' );

			$body .= '--' . $boundary . $eol;
			$body .= 'Content-Disposition: form-data; name="' . $field_name . '"; filename="' . $filename . '"' . $eol;
			$body .= 'Content-Type: ' . $content_type . $eol . $eol;
			$body .= (string) ( $file['contents'] ?? '' ) . $eol;
		}

		$body .= '--' . $boundary . '--' . $eol;

		return $body;
	}

	/**
	 * Turn a wp_remote_request() result into a decoded JSON object, or throw an
	 * ApiException on transport failure, malformed body, or non-2xx status.
	 *
	 * @param array<string, mixed>|\WP_Error $response
	 * @return array<string, mixed>
	 */
	private function parse_response( $response, bool $requires_auth ): array {
		if ( is_wp_error( $response ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( 'Trafficmind API request failed: ' . $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$this->inspect_connection_status( $status, $requires_auth );

		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = '' === $raw ? array() : json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( "Trafficmind API returned an unexpected response shape [$status]: expected a JSON object, got " . gettype( $data ) . '.', $status );
		}

		if ( $status < 200 || $status >= 300 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw $this->error_from_response( $status, $data, $response );
		}

		return $data;
	}

	/**
	 * Request entry point for endpoints whose response body is a raw binary
	 * blob — e.g. snapshot downloads where JSON parsing would corrupt the
	 * payload. Returns the body verbatim and throws ApiException on transport
	 * errors or non-2xx status codes.
	 *
	 * When `$extra_headers` carries `If-Modified-Since` (or `If-None-Match`),
	 * the return type widens to `string|null`: a 304 Not Modified is treated
	 * as a successful no-change signal and returned as null, instead of
	 * throwing. Other 3xx codes still raise ApiException because they
	 * indicate a contract issue the caller can't transparently absorb.
	 *
	 * @param array<string, scalar> $query
	 * @param array<string, string> $extra_headers Optional request headers
	 *                                              (auth + UA are merged in
	 *                                              after these).
	 * @param int|null              $timeout       Per-call timeout in seconds;
	 *                                              null keeps TIMEOUT_SECONDS.
	 * @param bool                  $retry_transport_errors Whether a transport
	 *                                              error is retried. See
	 *                                              request_raw_with_meta().
	 */
	public function request_raw(
		string $method,
		string $path,
		array $query = array(),
		bool $requires_auth = true,
		array $extra_headers = array(),
		?int $timeout = null,
		bool $retry_transport_errors = true
	): ?string {
		$meta = $this->request_raw_with_meta( $method, $path, $query, $requires_auth, $extra_headers, $timeout, $retry_transport_errors );
		return $meta['body'];
	}

	/**
	 * Raw binary request that also exposes response status and headers.
	 *
	 * `$retry_transport_errors = false` is for a route the panel charges per
	 * request: a transport error is usually our own timeout, after which the
	 * panel still finishes the request and keeps the charge, so retrying it here
	 * spends the quota again. A 5xx is still retried — the panel refunds it.
	 *
	 * @param array<string, scalar> $query
	 * @param array<string, string> $extra_headers Optional request headers.
	 * @param int|null              $timeout       Per-call timeout in seconds;
	 *                                              null keeps TIMEOUT_SECONDS.
	 * @return array{status:int, body:?string, headers:array<string,string>}
	 */
	public function request_raw_with_meta(
		string $method,
		string $path,
		array $query = array(),
		bool $requires_auth = true,
		array $extra_headers = array(),
		?int $timeout = null,
		bool $retry_transport_errors = true
	): array {
		self::refuse_while_unavailable();

		$method = strtoupper( $method );
		$url    = $this->build_url( $path, $query, $requires_auth );

		$headers               = array_merge( $extra_headers, PanelScope::headers( $path ) );
		$headers['Accept']     = 'application/octet-stream';
		$headers['User-Agent'] = $this->user_agent();

		if ( $requires_auth ) {
			$headers = $this->apply_auth_headers( $headers );
		}

		$conditional = isset( $extra_headers['If-Modified-Since'] ) || isset( $extra_headers['If-None-Match'] );

		$args = array(
			'method'              => $method,
			'headers'             => $headers,
			'timeout'             => null !== $timeout ? $timeout : self::TIMEOUT_SECONDS,
			'sslverify'           => true,
			// Cap response body to keep an oversized or malicious upstream
			// from OOM-ing PHP when streamed through wp_remote_*.
			'limit_response_size' => self::MAX_RAW_RESPONSE_BYTES,
		);

		// Retry only on transient signals — transport errors and 5xx. 4xx
		// is a contract issue (auth, bad path, validation) and won't get
		// better by trying again, so we surface those immediately.
		//
		// Retries are gated on DOING_CRON: the sleep budget (up to 2×500ms
		// + 3×timeout) is fine for a cron tick but would blow a front-end
		// request's latency budget if request_raw() were reached from
		// elsewhere. Non-cron callers see failures immediately.
		// @phpstan-ignore phpstanWP.wpConstant.fetch (the constant, not wp_doing_cron(): its filter would let other code turn on the blocking retries in a front-end request.)
		$max_attempts = ( defined( 'DOING_CRON' ) && DOING_CRON ) ? self::RAW_RETRY_ATTEMPTS : 0;

		$response = null;
		$status   = 0;
		$body     = '';
		for ( $attempt = 0; $attempt <= $max_attempts; $attempt++ ) {
			$response = wp_remote_request( $url, $args );
			self::note_answer( $response, null === $timeout || $timeout >= self::TIMEOUT_SECONDS );

			if ( is_wp_error( $response ) ) {
				if ( $retry_transport_errors && $attempt < $max_attempts ) {
					usleep( self::RAW_RETRY_DELAY_US );
					continue;
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				throw new ApiException( 'Trafficmind API request failed: ' . $response->get_error_message() );
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$this->inspect_connection_status( $status, $requires_auth );

			$body = (string) wp_remote_retrieve_body( $response );

			if ( $status >= 500 && $attempt < $max_attempts ) {
				usleep( self::RAW_RETRY_DELAY_US );
				continue;
			}

			break;
		}

		// The last attempt either throws on a transport error or leaves a response.
		if ( ! is_array( $response ) ) {
			throw new ApiException( 'Trafficmind API request failed.' );
		}

		// Conditional-GET success: caller asked "give me the file only if it
		// changed", server says it hasn't. Return null instead of treating
		// 304 like an error.
		if ( 304 === $status && $conditional ) {
			return array(
				'status'  => 304,
				'body'    => null,
				'headers' => $this->response_headers( $response ),
			);
		}

		if ( $status < 200 || $status >= 300 ) {
			// Scrub non-printables from the upstream body before embedding.
			// The message lands in logs and (via IpBlacklistInstaller::log_error)
			// in admin notices, so a hostile or buggy upstream could otherwise
			// smuggle control characters / partial binary blobs into operator
			// dashboards.
			$snippet = '';
			if ( '' !== $body ) {
				$cleaned = preg_replace( '/[^\P{C}\t]/u', '?', substr( $body, 0, 256 ) );
				$snippet = ': ' . ( is_string( $cleaned ) ? $cleaned : '' );
			}
			// A 429 keeps its Retry-After: the snapshot download sizes its quota pause on
			// it (IpBlacklistInstaller), the way a JSON call's caller does through
			// error_from_response().
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( "Trafficmind API error [{$status}] from {$url}{$snippet}", $status, null, null, $this->retry_after( $status, $response ) );
		}

		// Reject any non-binary content-type smuggled in with a 2xx (CDN
		// error page, edge auth gateway, captive portal, RFC 7807 envelope).
		// Callers asked for a binary blob; text/* and any *json variant
		// (application/json, application/problem+json, application/ld+json,
		// application/vnd.api+json, …) cannot satisfy that contract.
		$ctype_header = wp_remote_retrieve_header( $response, 'content-type' );
		if ( is_array( $ctype_header ) ) {
			$ctype_header = end( $ctype_header );
		}
		$ctype = strtolower( (string) $ctype_header );
		if ( '' !== $ctype && ( Str::starts_with( $ctype, 'text/' ) || Str::contains( $ctype, 'json' ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( "Trafficmind API returned non-binary Content-Type [{$ctype}] from {$url}.", $status );
		}

		return array(
			'status'  => $status,
			'body'    => $body,
			'headers' => $this->response_headers( $response ),
		);
	}

	/**
	 * Inspect one platform response and maintain the local reconnect flag.
	 *
	 * Only authenticated calls that actually carried a token can trip it: a 401
	 * with no token is just "not connected". Any acceptance (status < 400,
	 * including a 304 Not Modified) clears a previously raised flag so the link
	 * self-heals once the token works again, while a status in
	 * {@see self::RECONNECT_STATUSES} raises it.
	 */
	protected function inspect_connection_status( int $status, bool $requires_auth ): void {
		if ( $this->soft_auth || null !== $this->token_override || ! $requires_auth || '' === $this->installation_token() ) {
			return;
		}

		if ( $status >= 200 && $status < 400 ) {
			InstallationTokenState::clear_reconnect_required();
			return;
		}

		if ( in_array( $status, self::RECONNECT_STATUSES, true ) ) {
			InstallationTokenState::mark_reconnect_required();
		}
	}

	/**
	 * Attach the installation credential for authenticated platform calls.
	 *
	 * The outgoing auth contract is
	 * `Authorization: Bearer <installation_token>`. Requests fired before the
	 * token exists go out without auth and the server decides whether to reject
	 * them.
	 *
	 * @param array<string, string> $headers
	 * @return array<string, string>
	 */
	private function apply_auth_headers( array $headers ): array {
		$token = $this->installation_token();

		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		return $headers;
	}

	/**
	 * Normalize WP HTTP response headers to a lowercase string map.
	 *
	 * @param array<string, mixed> $response
	 * @return array<string,string>
	 */
	private function response_headers( array $response ): array {
		$headers = array();
		if ( isset( $response['headers'] ) && is_object( $response['headers'] ) && method_exists( $response['headers'], 'getAll' ) ) {
			$raw = $response['headers']->getAll();
		} elseif ( isset( $response['headers'] ) && is_array( $response['headers'] ) ) {
			$raw = $response['headers'];
		} else {
			$raw = array();
		}

		foreach ( $raw as $name => $value ) {
			if ( is_array( $value ) ) {
				$value = end( $value );
			}
			$headers[ strtolower( (string) $name ) ] = (string) $value;
		}

		return $headers;
	}

	/**
	 * Build an ApiException from the platform error envelope:
	 *   { "status": { "code": "error", "message": "..." },
	 *     "error":  { "type": "...", "message": "...", "details": [...] } }
	 *
	 * Falls back gracefully when the response doesn't follow the envelope.
	 *
	 * @param array<string, mixed> $data
	 * @param array<string, mixed> $response The wp_remote_request() result.
	 */
	private function error_from_response( int $status, array $data, array $response ): ApiException {
		$message = "The Trafficmind service returned HTTP {$status}";
		$type    = null;

		if ( isset( $data['error'] ) && is_array( $data['error'] ) ) {
			if ( isset( $data['error']['message'] ) && is_string( $data['error']['message'] ) ) {
				$message = $data['error']['message'];
			}
			if ( isset( $data['error']['type'] ) && is_string( $data['error']['type'] ) ) {
				$type = $data['error']['type'];
			}
		} elseif ( isset( $data['error'] ) && is_string( $data['error'] ) ) {
			$message = $data['error'];
		} elseif ( isset( $data['status']['message'] ) && is_string( $data['status']['message'] ) ) {
			$message = $data['status']['message'];
		}

		return new ApiException( $message, $status, $data, $type, $this->retry_after( $status, $response ) );
	}

	/**
	 * A 429's `Retry-After` in delta-seconds (RFC 9110 §10.2.3). The HTTP-date
	 * form is not read: the panel never sends it, and honouring it would compare
	 * the panel's clock with this server's.
	 *
	 * @param array<string, mixed> $response
	 */
	private function retry_after( int $status, array $response ): ?int {
		if ( 429 !== $status ) {
			return null;
		}
		$value = trim( $this->response_headers( $response )['retry-after'] ?? '' );
		return ctype_digit( $value ) ? (int) $value : null;
	}

	/**
	 * Compose `<base>/<namespace>/<path>?<query>`.
	 *
	 * The site's clock rides along on authenticated calls only — see
	 * {@see SiteTimeZone} for why the public routes are left alone.
	 *
	 * @param array<string, scalar> $query
	 */
	private function build_url( string $path, array $query, bool $requires_auth = true ): string {
		$query = array_merge( $query, PanelScope::query( $path ) );

		if ( $requires_auth ) {
			$query = array_merge( $query, SiteTimeZone::query() );
		}

		$url = rtrim( $this->base_url(), '/' ) . static::NAMESPACE_PATH . '/' . ltrim( $path, '/' );
		if ( ! empty( $query ) ) {
			$url .= '?' . http_build_query( $query );
		}
		return $url;
	}

	/**
	 * The platform address every call goes to, for Tools → Site Information's
	 * connection test, which requests it outside this client.
	 */
	public function base(): string {
		return $this->base_url();
	}

	/**
	 * Lookup order (first non-empty wins):
	 *   1. `DURABL_TM_API_BASE_URL` env var (set via .env / docker-compose) — dev/test
	 *   2. `DURABL_TM_API_BASE_URL` PHP constant (wp-config.php) — ops override
	 *   3. `durabl_api_base_url` option (admin UI, future) — runtime config
	 *   4. Hardcoded production default
	 *
	 * Env/constant intentionally win over the DB option so a misconfigured
	 * stored value cannot override an explicit deployment-level setting.
	 */
	protected function base_url(): string {
		return $this->resolve_network_option( static::OVERRIDE_BASE_URL, static::OPTION_BASE_URL, static::DEFAULT_BASE_URL );
	}

	/**
	 * Instance credential check for injected clients (DI/test seam — scanner
	 * checks and {@see AbstractConnection} subclasses call this on a resolved
	 * client, overriding it in tests). Delegates to the single gate,
	 * {@see AccessGate::connected()}.
	 */
	public function has_credentials(): bool {
		return AccessGate::connected();
	}

	/**
	 * The lower-case SHA-256 hex digest of the bearer credential this client presents
	 * ({@see self::installation_token()}), or `''` when it presents none.
	 *
	 * The panel stores this digest for both credentials it accepts (the installation
	 * token and the restricted key), so a value keyed by it can be checked there
	 * without the plaintext. The performance host proof
	 * ({@see \Durabl\Plugin\Service\PerformanceHostVerification}) is the one consumer.
	 * The digest is as sensitive as the credential: it is never logged, stored or sent.
	 */
	public function bearer_digest(): string {
		$token = $this->installation_token();

		return '' === $token ? '' : hash( 'sha256', $token );
	}

	/**
	 * Outbound auth credential. Delegates to {@see InstallationTokenState::token()},
	 * the single owner of the stored token.
	 */
	protected function installation_token(): string {
		return null !== $this->token_override ? $this->token_override : InstallationTokenState::token();
	}

	/**
	 * Env var → PHP constant → **network** option → fallback. Named for the scope it
	 * reads: step 3 goes through {@see NetworkOptions} unconditionally, so this must
	 * not be reused for an option that belongs to a single blog.
	 */
	protected function resolve_network_option( string $env_or_constant, string $option, string $fallback ): string {
		$env = getenv( $env_or_constant );
		if ( is_string( $env ) && '' !== $env ) {
			return $env;
		}

		if ( defined( $env_or_constant ) ) {
			$value = constant( $env_or_constant );
			if ( is_string( $value ) && '' !== $value ) {
				return $value;
			}
		}

		// Step 3 only, and deliberately last: a stored value must never override an
		// explicit deployment-level setting.
		return (string) NetworkOptions::get( $option, $fallback );
	}

	private function user_agent(): string {
		return PluginBuild::user_agent();
	}
}
