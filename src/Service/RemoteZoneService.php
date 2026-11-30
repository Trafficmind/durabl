<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PanelScope;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Per-zone platform access: it resolves the bound zone id and wraps remote
 * calls in the shared error envelope. It owns neither the zone-id option
 * ({@see DomainState} does) nor the definition of the domain gate ("token +
 * premium + zone id" lives once in {@see AccessGate::domain_linked()}, and
 * {@see self::zone_id()} delegates to it). So this class carries no tier logic
 * and no state — only the value resolution and the error envelope.
 *
 * {@see self::zone_id()} returns the bound zone id when the gate is open, null
 * otherwise. {@see self::fetch()} layers the error envelope on top, so every
 * per-zone remote method across services collapses to a single line: null for
 * an unbound site or an unreachable panel — the controller then answers 409 or
 * 502 — and the panel's own 4xx refusal as a `WP_Error` the controller returns
 * as is.
 *
 * There are **two** zone resolvers, because configuration and measurements are
 * bound to the panel at different moments: {@see self::zone_id()} for anything
 * the panel owns once a zone is bound, {@see self::analytics_zone_id()} for a
 * report, which the panel can only answer for traffic that actually reached the
 * edge. Read that method's docblock before pointing a call at either.
 *
 * Resolved via the DI container; inject it wherever a service proxies the
 * platform per zone (AICrawlers today, analytics next).
 */
class RemoteZoneService {

	/**
	 * The bound zone id when the site may talk to the platform, null
	 * otherwise. The gate is {@see AccessGate::domain_linked()} (token + premium +
	 * a stored zone id); this only adds the value once the gate is open, reading
	 * it from {@see DomainState::zone_id()}. Since `domain_linked()`
	 * already requires a stored domain, the id is guaranteed non-empty here.
	 */
	public function zone_id(): ?string {
		return AccessGate::domain_linked() ? DomainState::zone_id() : null;
	}

	/**
	 * The **stored** zone id, ungated — null only when no zone is bound. Unlike
	 * {@see self::zone_id()} it stays set through a lapsed subscription, the way the
	 * zone itself does ({@see DomainState::zone_bound()}).
	 *
	 * For one caller only, the records read that must survive an expiry
	 * ({@see DnsService::list_records()}); the route in front of it is what decides
	 * that read may run. Anything else asking the panel about the zone uses
	 * {@see self::zone_id()}.
	 */
	public function bound_zone_id(): ?string {
		return DomainState::zone_bound() ? DomainState::zone_id() : null;
	}

	/**
	 * The zone id for a **report about the caller's own traffic**, null when the
	 * panel holds none of it and the local aggregates are the source of record.
	 *
	 * {@see self::zone_id()} answers "may this install talk to the panel about its
	 * zone" — the right question for configuration, which the panel owns from the
	 * moment a zone is bound. Measurements are the other way round: the panel only
	 * ever saw a request that reached the edge, so a bound-but-not-yet-proxied host
	 * has its whole history in the local tables and nothing upstream. Reading the
	 * zone there reported an empty chart over a request log that was filling up —
	 * the local pipeline records exactly while the host is not proxied
	 * ({@see \Durabl\Plugin\Waf\WafKernel::register()} and
	 * {@see \Durabl\Plugin\Service\MetricLogService::collection_active()} both
	 * stand down at {@see AccessGate::domain_proxied()}), so a report must read from
	 * whichever side is doing the recording.
	 *
	 * **A Network Admin call is the one exception**: it asks about the bound zone,
	 * every host of it at once, which is a question no blog's local tables can
	 * answer — so it keeps reading the zone whatever any single host's proxy state
	 * is. A blog's own screen asks about its host, and the panel narrows the answer
	 * to it from the `host`/`path` pair {@see \Durabl\Plugin\Client\PanelScope}
	 * sends. Single-site has no such split ({@see \Durabl\Plugin\Client\PanelScope::acts_for_network()}
	 * is false there) and answers the host question like any other single host.
	 */
	public function analytics_zone_id(): ?string {
		return self::reports_from_edge() ? $this->zone_id() : null;
	}

	/**
	 * Whether a report for this request is measured at the edge — the gate
	 * {@see self::analytics_zone_id()} resolves, without the zone value. Static so
	 * the screens can say which side supplied their numbers
	 * (`InstallationStatusController`, the admin bootstrap) from the very same
	 * decision the reads take, rather than restating it.
	 */
	public static function reports_from_edge(): bool {
		if ( ! AccessGate::domain_linked() ) {
			return false;
		}

		return PanelScope::acts_for_network() || AccessGate::domain_proxied();
	}

	/**
	 * The bound zone id, or a `409 domain_not_registered` WP_Error when the site
	 * isn't bound (missing `edge` capability, missing installation token, or no domain registered). For
	 * REST controllers that proxy a per-zone platform endpoint and have no
	 * local fallback — the single home for the "register a domain first" gate
	 * those controllers used to hand-roll against the raw domain_id option.
	 *
	 * @return string|\WP_Error
	 */
	public function zone_or_error() {
		$zone_id = $this->zone_id();
		if ( null === $zone_id ) {
			return ApiError::precondition(
				'domain_not_registered',
				__( 'No domain is linked to this site yet. Link a domain first.', 'durabl' )
			);
		}

		return $zone_id;
	}

	/**
	 * Gated remote call: returns null when the site isn't bound (gate closed),
	 * otherwise runs `$call` — receiving the bound zone id — inside the shared
	 * error envelope ({@see self::guard()}). Convenience for callers that have
	 * no local fallback; callers that gate themselves and branch on the result
	 * (e.g. the analytics services) use {@see self::zone_id()} + {@see
	 * self::guard()} directly.
	 *
	 * @template T
	 * @param callable(string):T $call
	 * @return T|\WP_Error|null
	 */
	public function fetch( string $context, callable $call ) {
		$zone_id = $this->zone_id();
		if ( null === $zone_id ) {
			return null;
		}

		return $this->guard(
			$context,
			static function () use ( $call, $zone_id ) {
				return $call( $zone_id );
			}
		);
	}

	/**
	 * Remote read that reports its own failure: `$call`'s result, or a `WP_Error`
	 * saying why the panel gave none. Does NOT gate — the caller decides whether
	 * the site is bound (typically via {@see self::zone_id()}).
	 *
	 * A panel 4xx keeps its status and sentence; a transport failure, a panel 5xx
	 * or any other `Throwable` is the 502 "could not reach Trafficmind" answer
	 * carrying `trafficmind_unavailable` ({@see ApiError::from_upstream()}).
	 *
	 * @template T
	 * @param callable():T $call
	 * @return T|\WP_Error
	 */
	public function read( string $context, callable $call ) {
		try {
			return $call();
		} catch ( ApiException $e ) {
			Logger::log_error(
				'RemoteZone: remote call rejected.',
				array(
					'context' => $context,
					'http'    => $e->status,
					'message' => $e->getMessage(),
				)
			);

			return ApiError::from_upstream( $e, 'upstream_failed', null, array( 'action' => $context ) );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'RemoteZone: remote call failed.',
				array(
					'context'   => $context,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);

			return ApiError::upstream( 'upstream_failed', null, 502, array( 'action' => $context ) );
		}
	}

	/**
	 * {@see self::read()} for callers whose controller maps an unreachable panel
	 * itself ({@see \Durabl\Plugin\Api\MapsRemoteResult}): every answer the panel
	 * crafted for the operator is returned as `read()` built it — its 4xx refusal
	 * (kind `rejected`, its status and sentence) and its permission refusal (kind
	 * `permission`, 403), both with `trafficmind_unavailable = false` — while a
	 * transport failure, a panel 5xx or any other `Throwable` (kind `upstream`)
	 * collapses to null. Both are logged against `$context` by `read()`.
	 *
	 * Null rather than `read()`'s own 502 so the controller keeps answering an
	 * outage with its own route label, exactly as before the refusal was kept.
	 *
	 * @template T
	 * @param callable():T $call
	 * @return T|\WP_Error|null
	 */
	public function guard( string $context, callable $call ) {
		$result = $this->read( $context, $call );
		if ( ! $result instanceof \WP_Error ) {
			return $result;
		}

		return ApiError::UPSTREAM === ( $result->get_error_data()['kind'] ?? null ) ? null : $result;
	}
}
