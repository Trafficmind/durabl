<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Receives frontend (React) error reports and persists them through Logger, so
 * a captured render crash becomes an ordinary `error`-channel line and rides
 * the existing log-shipping pipeline to the platform — no new shipping code.
 *
 * Route: POST durabl/v1/client-logs
 * Auth:  manage_options (base-class default). Reached from the authenticated
 *        wp-admin React UI via the admin-ajax → REST proxy, not a public route.
 *
 * Every field is untrusted: cast to string, optional, length-capped. The caller
 * is fire-and-forget, so the endpoint returns 204 on success and 400 on bad
 * input — never 500, or a log report could itself spawn another error.
 */
class ClientLogsController extends RestController {

	/** Cap on the raw request body so one broken page can't write multi-MB lines (also bloats ship batches). */
	private const MAX_BODY_BYTES = 32768;

	/** Per-field truncation bounds, in bytes. */
	private const MAX_MESSAGE_BYTES = 2048;
	private const MAX_STACK_BYTES   = 8192;

	/** Placeholder when the payload carries no usable message — never reject on it. */
	private const DEFAULT_MESSAGE = '(no message)';

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/client-logs',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => $this->require_all(),
			)
		);
	}

	/**
	 * Map an untrusted frontend error payload onto a Logger error line.
	 *
	 * @return \WP_REST_Response|\WP_Error 204 on success, 400 on malformed input.
	 */
	public function handle( \WP_REST_Request $request ) {
		if ( strlen( $request->get_body() ) > self::MAX_BODY_BYTES ) {
			// A request body over the cap is the canonical 413, not a 400 — it was
			// the odd one out beside the DNS import's own size guard.
			return ApiError::too_large( 'tm_client_log_too_large', __( 'Payload too large.', 'durabl' ) );
		}

		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			return ApiError::validation( 'tm_client_log_invalid', __( 'Malformed payload.', 'durabl' ) );
		}

		$message = $this->truncate( $this->string_field( $payload, 'message' ), self::MAX_MESSAGE_BYTES );
		if ( '' === $message ) {
			$message = self::DEFAULT_MESSAGE;
		}

		// `origin` discriminates frontend lines from backend ones for the panel.
		// array_filter drops empties so the line stays compact (Logger omits an
		// empty `data` key entirely).
		$data = array_filter(
			array(
				'origin'           => 'frontend',
				'source'           => $this->string_field( $payload, 'source' ),
				'page'             => $this->string_field( $payload, 'page' ),
				'url'              => $this->string_field( $payload, 'url' ),
				'component_stack'  => $this->truncate( $this->string_field( $payload, 'componentStack' ), self::MAX_STACK_BYTES ),
				'stack'            => $this->truncate( $this->string_field( $payload, 'stack' ), self::MAX_STACK_BYTES ),
				// Preserved separately: this is the CLIENT event time. The line's
				// own `timestamp` is the server-receipt UTC time Logger stamps.
				'client_timestamp' => $this->string_field( $payload, 'timestamp' ),
			),
			static function ( $value ) {
				return '' !== $value;
			}
		);

		Logger::log_error( $message, $data );

		return new \WP_REST_Response( null, 204 );
	}

	/**
	 * Read a payload key as a trimmed string, tolerating absent / null /
	 * non-scalar values (returns '' for anything not castable).
	 *
	 * @param array<string,mixed> $payload Decoded request body.
	 */
	private function string_field( array $payload, string $key ): string {
		$value = $payload[ $key ] ?? '';
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return trim( (string) $value );
	}

	/**
	 * Truncate to a byte bound. Prefers mb_strcut so a multibyte char isn't split,
	 * but falls back to substr when mbstring is absent — this is a must-not-fail
	 * path, and Logger::prepare_json() replaces invalid UTF-8 (the JSON flag on
	 * PHP 7.2+, wp_json_encode()'s sanity check on 7.1), so a byte-cut tail can't
	 * break JSON encoding. Mirrors the guarded mb_* usage in ScanLogger.
	 */
	private function truncate( string $value, int $max_bytes ): string {
		if ( strlen( $value ) <= $max_bytes ) {
			return $value;
		}
		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $value, 0, $max_bytes );
		}
		return (string) substr( $value, 0, $max_bytes );
	}
}
