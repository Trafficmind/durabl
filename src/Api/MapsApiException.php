<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Shared `ApiException` → `WP_Error` mapper for controllers that catch the
 * exception directly (no local fallback to degrade to — see `MapsRemoteResult`
 * for the sibling trait covering the null-result/`guard()` shape instead).
 *
 * Replaces what used to be three independent, diverging copies
 * (`SslController::api_error()`, `PerformanceController::error_from_exception()`,
 * `DetectProxyController::error_from_exception()`) — two of which put the raw
 * exception message (which can carry a transport-level detail like a cURL
 * error string) directly on the wire. The technical detail is always logged,
 * never returned to the frontend, unless the panel itself crafted the message
 * as a real HTTP response (see {@see ApiException::is_upstream_unavailable()}).
 *
 * The `trafficmind_unavailable` flag in the returned error's data is the one
 * machine-readable signal a caller needs to show a dedicated "not connected to
 * Trafficmind" notice instead of a generic failure — see
 * `frontend/src/lib/trafficmindConnection.js`.
 */
trait MapsApiException {

	/**
	 * Map one caught `ApiException` onto a `WP_Error`.
	 *
	 * @param string               $code    WP_Error code — kept per-call-site for callers that
	 *                                      still branch on it, unrelated to the shared flag.
	 * @param string               $context Log label identifying which call failed.
	 * @param array<string, mixed> $data    Additional response data.
	 */
	private function api_error( ApiException $e, string $code, string $context, array $data = array() ): \WP_Error {
		Logger::log_error(
			$context . ' request failed.',
			array(
				'exception' => get_class( $e ),
				'status'    => $e->status,
				'message'   => $e->getMessage(),
			)
		);

		// The split this trait used to spell out by hand now lives in one place:
		// a panel 4xx keeps its own status and message, anything else is a 502
		// with our sentence and the flag the connection banner reads.
		return ApiError::from_upstream( $e, $code, null, $data );
	}
}
