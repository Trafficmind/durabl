<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Source selection for services that read the platform once bound and their
 * own tables before that. The using class must expose a {@see RemoteZoneService} as
 * `$this->remote`.
 *
 * Three selectors, one per kind of data: {@see self::remote_or_local()} for a
 * **configuration** read (upstream from the moment a zone is bound),
 * {@see self::analytics_remote_or_local()} for a **report** (upstream only for
 * traffic the edge actually served), {@see self::remote_write_or_local()} for a
 * write. The first two differ only in which zone resolver they ask; picking the
 * wrong one is not a style slip — see each docblock.
 *
 * **Once the resolver names a zone the panel is the only source.** A failed
 * upstream read is a `WP_Error` (502 `trafficmind_unavailable`, or the panel's
 * own 4xx), never the local data: local is the answer for a closed gate — not
 * connected, no subscription, no zone, expired, or (for a report) a host the
 * edge does not serve — not a stand-in for an outage, which would read as
 * plausible numbers or rules the edge is not running.
 */
trait ResolvesRemoteOrLocal {

	/**
	 * Remote when the site is bound to the platform, local otherwise. The
	 * gate is evaluated once here; the remote closure receives the bound zone
	 * id and runs inside the shared error envelope, whose failure is returned
	 * as a `WP_Error`.
	 *
	 * For **configuration** the panel owns once a zone is bound — WAF rules, OWASP
	 * and challenge settings. A report reads through
	 * {@see self::analytics_remote_or_local()} instead, on the narrower gate.
	 *
	 * @template TRemote
	 * @template TLocal
	 * @param callable(string):TRemote $remote
	 * @param callable():TLocal        $local
	 * @return TRemote|TLocal|\WP_Error
	 */
	private function remote_or_local( string $context, callable $remote, callable $local ) {
		return $this->zone_or_local( $this->remote->zone_id(), $context, $remote, $local );
	}

	/**
	 * Source selection for a **report** — the same shape as
	 * {@see self::remote_or_local()} on a narrower gate
	 * ({@see RemoteZoneService::analytics_zone_id()}): the panel is asked only for
	 * traffic it actually saw, so a host the edge does not serve reads the local
	 * aggregates that are recording it, and a Network Admin call still reads the
	 * whole zone.
	 *
	 * Every analytics read uses this one; configuration reads keep
	 * {@see self::remote_or_local()}, whose upstream copy is authoritative from the
	 * moment a zone is bound — reading local rules there while the writes still
	 * go upstream would show a rule set the edge is not running.
	 *
	 * @template TRemote
	 * @template TLocal
	 * @param callable(string):TRemote $remote
	 * @param callable():TLocal        $local
	 * @return TRemote|TLocal|\WP_Error
	 */
	private function analytics_remote_or_local( string $context, callable $remote, callable $local ) {
		return $this->zone_or_local( $this->remote->analytics_zone_id(), $context, $remote, $local );
	}

	/**
	 * The shared body of the two read selectors above: local when the resolver
	 * answered no zone, otherwise the upstream read with no local fallback.
	 *
	 * @template TRemote
	 * @template TLocal
	 * @param callable(string):TRemote $remote
	 * @param callable():TLocal        $local
	 * @return TRemote|TLocal|\WP_Error
	 */
	private function zone_or_local( ?string $zone, string $context, callable $remote, callable $local ) {
		if ( null === $zone ) {
			return $local();
		}

		return $this->remote->read(
			$context,
			static function () use ( $remote, $zone ) {
				return $remote( $zone );
			}
		);
	}

	/**
	 * Write selection for config services that own their data upstream once the
	 * site is connected. Local when unbound (Free / not connected). When bound,
	 * the write is **remote-only**: the `$remote` closure receives the bound zone
	 * id and its result is returned verbatim (an entity model, an array, null on
	 * a soft-delete). On any upstream failure this returns a `WP_Error` — it does
	 * **not** fall back to writing local, which would silently diverge from the
	 * edge (there is no local↔remote sync). Unlike {@see self::remote_or_local()}
	 * this does not go through {@see RemoteZoneService::read()} (whose `array`
	 * return type cannot carry a Model), so it keeps its own error envelope.
	 *
	 * @param callable(string):mixed $remote
	 * @param callable():mixed       $local
	 * @return mixed
	 */
	private function remote_write_or_local( string $context, callable $remote, callable $local ) {
		$zone = $this->remote->zone_id();
		if ( null === $zone ) {
			return $local();
		}

		try {
			return $remote( $zone );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'RemoteZone: remote write failed.',
				array(
					'context'   => $context,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);

			// The two answers keep their own codes, so the branch stays here rather
			// than inside `ApiError::from_upstream()` (which takes one): a panel
			// refusal is `remote_write_rejected` with the panel's own words, and
			// anything else — a panel 5xx, a transport failure, a `Throwable` that
			// is not an `ApiException` at all — is `remote_write_failed`.
			if ( $e instanceof ApiException && ! $e->is_upstream_unavailable() ) {
				return ApiError::from_upstream( $e, 'remote_write_rejected' );
			}

			return ApiError::upstream(
				'remote_write_failed',
				__( 'Could not save changes to Trafficmind. Please try again.', 'durabl' )
			);
		}
	}
}
