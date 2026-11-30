<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Client\DnsConnection;

defined( 'ABSPATH' ) || exit;

/**
 * DNS screen (`page=durabl-dns`) proxy over {@see DnsConnection}.
 * No local persistence; the platform owns the record catalogue and the
 * quick-scan worker.
 *
 * Remote-mode plumbing is delegated to {@see RemoteZoneService}: it gates on
 * license tier + api key + bound zone id, and wraps each call in the shared
 * error envelope. Every public method becomes a one-liner that returns
 * `array|\WP_Error|null` — null means the gate is closed *or* the panel could
 * not be reached, a `WP_Error` is the panel's own 4xx refusal — and the
 * controller answers it through {@see \Durabl\Plugin\Api\MapsRemoteResult}
 * (409 / 502 for null, the refusal as is).
 */
class DnsService {

	/**
	 * Fired after a successful record mutation that can change `proxy_status`
	 * (create/update/delete/bulk-delete/import) — deliberately NOT
	 * {@see self::patch_record()}, which only ever touches the comment field.
	 * A proxied record may have been added or removed, so
	 * {@see DomainSettingsService::refresh_assignment_status()} recomputes the
	 * domain-assignment status. Decoupled via an action so this service stays a
	 * thin proxy with no back-dependency.
	 */
	public const RECORDS_CHANGED_HOOK = DURABL_PREFIX . 'dns_records_changed';

	/** @var DnsConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;

	public function __construct(
		DnsConnection $platform,
		RemoteZoneService $remote
	) {
		$this->platform = $platform;
		$this->remote   = $remote;
	}

	/**
	 * Paginated records list. Clamps `_start` ≥ 0 and `_end` ≥ start+1
	 * defensively in case the controller schema is relaxed later. Filter
	 * trio is shaped at the boundary: empty `search` / `type` collapse to
	 * null (so `get_paginated_list` drops them), and `proxy_status` is
	 * normalised to a literal `'true'`/`'false'` string — matches the
	 * react-admin convention the platform parser expects, and lets
	 * `false` survive the omit-empty filter (`false === ''` would be true
	 * after coercion otherwise).
	 *
	 * **The one DNS read that survives a lapsed subscription.** It resolves the
	 * *stored* zone ({@see RemoteZoneService::bound_zone_id()}) rather than the gated
	 * one, because an expired plan leaves the zone answering for the domain and its
	 * records are what the operator needs before moving away; the route admits that
	 * case through
	 * {@see \Durabl\Plugin\Access\AccessGate::require_feature_or_bound_zone()},
	 * and the panel serves the read to a lapsed installation. A panel 4xx — a
	 * 402/403 included — comes back as a `WP_Error` with its own status and sentence
	 * either way; the two shapes differ only in how an outage is reported:
	 *   - subscribed ({@see AccessGate::domain_linked()}): null
	 *     ({@see RemoteZoneService::guard()}), which the controller answers as the
	 *     502 "could not reach Trafficmind";
	 *   - lapsed: the 502 `WP_Error` itself ({@see RemoteZoneService::read()}).
	 * The panel no longer gates this read on a subscription, so a refusal here is
	 * about zone access, never an upsell. The admin UI shows
	 *     the records read-only and falls back to an empty state only when this read
	 *     actually fails.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}|\WP_Error|null
	 */
	public function list_records( int $start, int $end, ?string $search = null, ?string $type = null, ?bool $proxy_status = null ) {
		$zone_id = $this->remote->bound_zone_id();
		if ( null === $zone_id ) {
			return null;
		}

		$start   = max( 0, $start );
		$end     = max( $start + 1, $end );
		$filters = array(
			'search'       => ( null === $search || '' === $search ) ? null : $search,
			'type'         => ( null === $type || '' === $type ) ? null : $type,
			'proxy_status' => null === $proxy_status ? null : ( $proxy_status ? 'true' : 'false' ),
		);
		$call    = function () use ( $zone_id, $start, $end, $filters ) {
			return $this->platform->list_dns_records( $zone_id, $start, $end, $filters );
		};

		if ( AccessGate::domain_linked() ) {
			return $this->remote->guard( 'records:list', $call );
		}

		return $this->remote->read( 'records:list', $call );
	}

	/**
	 * Create a record. The frontend's stale `domainId` and `id` fields are
	 * dropped at the boundary (zone is resolved upstream); other fields
	 * pass through verbatim since the platform owns the per-type
	 * validation.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function create_record( array $payload ) {
		$payload = $this->shape_record_payload( $payload );
		return $this->changed(
			$this->remote->fetch(
				'records:create',
				function ( string $zone_id ) use ( $payload ) {
					return $this->platform->create_dns_record( $zone_id, $payload );
				}
			)
		);
	}

	/**
	 * Replace a record (full update). Mirrors the platform
	 * `RequestDnsRecord` contract by re-injecting the path id into the
	 * request body — the Go struct exposes `Id string json:"id"`, and
	 * upstream handlers expect it to be set on update even though the
	 * `omitempty` tag would let it be skipped on create.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function update_record( string $record_id, array $payload ) {
		$payload       = $this->shape_record_payload( $payload );
		$payload['id'] = $record_id;
		return $this->changed(
			$this->remote->fetch(
				'records:update',
				function ( string $zone_id ) use ( $record_id, $payload ) {
					return $this->platform->update_dns_record( $zone_id, $record_id, $payload );
				}
			)
		);
	}

	/**
	 * Partial update — used exclusively by the inline comment editor
	 * (`DnsComment`/`onSave`), never the proxy-status toggle (that's a full
	 * {@see self::update_record()} via the record form). Does NOT fire
	 * {@see self::RECORDS_CHANGED_HOOK}: a comment edit can never change
	 * `has_proxy_record`, so triggering a domain-assignment recompute here
	 * would be a wasted upstream round-trip. Mirrors the upstream contract by
	 * re-injecting the path id into the body.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function patch_record( string $record_id, array $payload ) {
		$payload       = $this->shape_record_payload( $payload );
		$payload['id'] = $record_id;
		return $this->remote->fetch(
			'records:patch',
			function ( string $zone_id ) use ( $record_id, $payload ) {
				return $this->platform->patch_dns_record( $zone_id, $record_id, $payload );
			}
		);
	}

	/**
	 * Shape the DNS-record write payload for the platform wire contract:
	 *  - drop `domainId` / `id` (the zone is resolved upstream, the record id
	 *    travels in the path),
	 *  - re-encode `details` as an `stdClass` so it always serialises to a
	 *    JSON object — the Go side expects `map[string]interface{}`, and an
	 *    empty PHP array would otherwise become `[]`, failing to unmarshal.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private function shape_record_payload( array $payload ): array {
		unset( $payload['domainId'], $payload['id'] );

		if ( array_key_exists( 'details', $payload ) ) {
			$payload['details'] = (object) ( is_array( $payload['details'] ) ? $payload['details'] : array() );
		}

		return $payload;
	}

	/**
	 * Delete a record by id.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function delete_record( string $record_id ) {
		return $this->changed(
			$this->remote->fetch(
				'records:delete',
				function ( string $zone_id ) use ( $record_id ) {
					return $this->platform->delete_dns_record( $zone_id, $record_id );
				}
			)
		);
	}

	/**
	 * Bulk-delete by id list. Filters empty values defensively so the
	 * platform doesn't see an empty string in the `ids` array.
	 *
	 * @param array<int, mixed> $ids
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function bulk_delete_records( array $ids ) {
		$ids = array_values(
			array_filter(
				array_map(
					static function ( $v ) {
						return (int) $v;
					},
					$ids
				),
				static function ( int $v ): bool {
					return $v > 0;
				}
			)
		);
		return $this->changed(
			$this->remote->fetch(
				'records:bulk-delete',
				function ( string $zone_id ) use ( $ids ) {
					return $this->platform->bulk_delete_dns_records( $zone_id, $ids );
				}
			)
		);
	}

	/**
	 * Import a batch of records from an uploaded zone-file.
	 *
	 * The upstream handler is multipart-only (file + proxyEnabled form
	 * field), so this signature carries the file's raw bytes + filename
	 * straight through to the connection's `post_multipart()`. The
	 * controller is responsible for decoding the base64 wire format the
	 * frontend uses to ship the file through our JSON ajax shim.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function import_records( string $contents, string $filename, bool $proxy_enabled ) {
		return $this->changed(
			$this->remote->fetch(
				'records:import',
				function ( string $zone_id ) use ( $contents, $filename, $proxy_enabled ) {
					return $this->platform->import_dns_records(
						$zone_id,
						$contents,
						$filename,
						$proxy_enabled
					);
				}
			)
		);
	}

	/**
	 * Comprehensive DNS analytics overview for the bound zone — record-type
	 * breakdowns, top domains/source-IPs, datacenter splits, response-code
	 * mix. `$items` is the top-N cap the panel applies to ranked lists.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function analytics_request( string $period, int $items ) {
		return $this->remote->fetch(
			'analytics:request',
			function ( string $zone_id ) use ( $period, $items ) {
				return $this->platform->get_dns_analytics_request( $zone_id, $period, $items );
			}
		);
	}

	/**
	 * Per-query-name traffic series for the bound zone.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function analytics_query_name( string $period ) {
		return $this->remote->fetch(
			'analytics:query-name',
			function ( string $zone_id ) use ( $period ) {
				return $this->platform->get_dns_analytics_query_name( $zone_id, $period );
			}
		);
	}

	/**
	 * Per-query-type traffic series for the bound zone.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function analytics_query_type( string $period ) {
		return $this->remote->fetch(
			'analytics:query-type',
			function ( string $zone_id ) use ( $period ) {
				return $this->platform->get_dns_analytics_query_type( $zone_id, $period );
			}
		);
	}

	/**
	 * Per-source-IP traffic series for the bound zone.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function analytics_query_source_ip( string $period ) {
		return $this->remote->fetch(
			'analytics:query-source-ip',
			function ( string $zone_id ) use ( $period ) {
				return $this->platform->get_dns_analytics_query_source_ip( $zone_id, $period );
			}
		);
	}

	/**
	 * Per-datacenter traffic series for the bound zone.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function analytics_query_datacenter( string $period ) {
		return $this->remote->fetch(
			'analytics:query-datacenter',
			function ( string $zone_id ) use ( $period ) {
				return $this->platform->get_dns_analytics_query_datacenter( $zone_id, $period );
			}
		);
	}

	/**
	 * Per-response-code traffic series for the bound zone.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function analytics_query_response_code( string $period ) {
		return $this->remote->fetch(
			'analytics:query-response-code',
			function ( string $zone_id ) use ( $period ) {
				return $this->platform->get_dns_analytics_query_response_code( $zone_id, $period );
			}
		);
	}

	/**
	 * Singleton DNS-query counters: total queries, avg /sec, unique source IPs,
	 * and unique serving datacenters.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function analytics_query_statistic( string $period ) {
		return $this->remote->fetch(
			'analytics:query-statistic',
			function ( string $zone_id ) use ( $period ) {
				return $this->platform->get_dns_analytics_query_statistic( $zone_id, $period );
			}
		);
	}

	/**
	 * Fires {@see self::RECORDS_CHANGED_HOOK} when a mutation succeeded (`$result`
	 * is the panel's answer — neither null nor a refusal) and passes `$result`
	 * through unchanged — lets every mutation method wrap its
	 * `$this->remote->fetch(...)` call with `$this->changed(...)` as a one-line
	 * addition.
	 *
	 * @param array<string, mixed>|\WP_Error|null $result
	 * @return array<string, mixed>|\WP_Error|null
	 */
	private function changed( $result ) {
		if ( is_array( $result ) ) {
			do_action( self::RECORDS_CHANGED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}
		return $result;
	}
}
