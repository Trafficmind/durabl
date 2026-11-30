<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Service\RemoteZoneService;

defined( 'ABSPATH' ) || exit;

/**
 * Shared null-result classifier for controllers that proxy a platform
 * call with no local fallback. The trait owns the `$remote` dependency (same
 * contract as the service-layer {@see \Durabl\Plugin\Service\ResolvesRemoteOrLocal});
 * the using controller only has to inject it in its constructor
 * (`$this->remote = $remote`). A forgotten injection leaves it null, so the
 * first call on it fails with an error rather than answering.
 *
 * Replaces what used to be a near-identical private `respond_remote()` copied
 * into each controller, differing only in a cosmetic error-code prefix.
 */
trait MapsRemoteResult {

	/** @var RemoteZoneService */
	private $remote;

	/**
	 * `$result` from the service, one of three answers:
	 *
	 * - an array → the success response;
	 * - a `WP_Error` → returned as is. It is the service's own account of why
	 *   there is no result — the panel's 4xx refusal, kept with its status and
	 *   sentence by {@see ApiError::from_upstream()} (kind `rejected`,
	 *   `trafficmind_unavailable = false`), its permission refusal (kind
	 *   `permission`, 403, in the plugin's own sentence), or a local validation
	 *   answer;
	 * - null → either the site isn't bound (→ 409, via
	 *   {@see \Durabl\Plugin\Service\RemoteZoneService::zone_or_error()})
	 *   or the panel could not be reached or answered 5xx (→ 502; `$action`
	 *   identifies which route in the error payload).
	 *
	 * Named to mirror the sibling `zone_or_error()` it composes with: a value
	 * (here, a REST response) or a `WP_Error`. The 502 branch always carries
	 * `trafficmind_unavailable = true`, because the services only collapse an
	 * *unavailable* panel into null — see `Client/CLAUDE.md`.
	 *
	 * @param array<mixed>|\WP_Error|null $result
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function response_or_error( $result, string $action, int $success_status = 200 ) {
		return $this->response_or_closed_gate(
			$result,
			$action,
			function (): ?\WP_Error {
				$zone = $this->remote->zone_or_error();
				return is_wp_error( $zone ) ? $zone : null;
			},
			$success_status
		);
	}

	/**
	 * {@see self::response_or_error()} for a service whose gate is not the bound
	 * zone — the CDN, which belongs to the installation. `$closed_gate` answers the
	 * `WP_Error` a null result means while that gate is closed (a 409), or null while
	 * it is open, when the null can only be the unreachable panel (the 502).
	 *
	 * @param array<string, mixed>|\WP_Error|null $result
	 * @param callable():?\WP_Error               $closed_gate
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function response_or_closed_gate( $result, string $action, callable $closed_gate, int $success_status = 200 ) {
		if ( $result instanceof \WP_Error ) {
			return $result;
		}

		if ( null !== $result ) {
			return new \WP_REST_Response( $result, $success_status );
		}

		$closed = $closed_gate();
		if ( null !== $closed ) {
			return $closed;
		}

		// One sentence for an unreachable panel, the factory's own — the flag it
		// stamps is what the admin UI's connection banner reads. `action` stays
		// in the payload as the only per-route detail worth keeping.
		return ApiError::upstream( 'upstream_failed', null, 502, array( 'action' => $action ) );
	}

	/**
	 * {@see self::response_or_error()} for a read whose unbound answer is "nothing
	 * to show" (`200 null`) rather than a 409 — a route the UI mounts before a zone
	 * exists. A bound site's null is still the upstream failure, never a quiet 200,
	 * and a `WP_Error` is passed through like there.
	 *
	 * @param array<mixed>|\WP_Error|null $result
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function response_or_unbound_null( $result, string $action ) {
		if ( null === $result && null === $this->remote->zone_id() ) {
			return new \WP_REST_Response( null, 200 );
		}

		return $this->response_or_error( $result, $action );
	}
}
