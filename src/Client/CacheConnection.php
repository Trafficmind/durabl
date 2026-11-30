<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Caching endpoints proxied per zone, under `/plugin/v1/zones/{zone_id}/cache/*`:
 * the Overview statistics blocks, the configuration toggles (development mode,
 * sort-query-row, caching level, browser TTL), edge-cache purge, and the
 * cache-rules CRUD. ApiException propagates so callers degrade through the
 * shared RemoteZone gate.
 */
class CacheConnection extends AbstractConnection {

	/**
	 * Cached vs uncached bandwidth for a zone over `$period`.
	 *
	 * Fires `GET /plugin/v1/zones/{zone_id}/cache/responses-size?period=...` and
	 * unwraps `payload.resource` (TotalDomainCachingStatistic). Served upstream
	 * by the cache group (`CacheHandler::ResponseSizeStatistics`); ApiException
	 * propagates so the service can degrade through the shared RemoteZone gate.
	 *
	 * @return array<string, mixed>
	 */
	public function get_response_size_statistics( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'cache', 'responses-size' ),
			array( 'period' => $period )
		);
	}

	/**
	 * Dynamic-statistics block for the Caching Overview (the dynamic cache
	 * timeline) over `$period`. The parameter is optional upstream: a panel
	 * without it answers its 7-day window. ApiException propagates.
	 *
	 * Fires `GET /plugin/v1/zones/{zone}/cache/dynamic-statistics?period=…`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cache_dynamic_statistics( string $zone_id, string $period ): array {
		return $this->resource(
			$this->payload(
				$this->client->get(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/dynamic-statistics',
					array( 'period' => $period )
				)
			)
		);
	}

	/**
	 * Content-type breakdown of cached vs uncached traffic, for the Caching
	 * Overview stacked-area chart. ApiException propagates.
	 *
	 * Fires `GET /plugin/v1/zones/{zone}/cache/content-type-statistics?period=…`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cache_content_type_statistics( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'cache', 'content-type-statistics' ),
			array( 'period' => $period )
		);
	}

	/**
	 * Cache performance breakdown — totals, cache-status split, and the
	 * per-dimension tabs (country, host, path, http_method, content_type,
	 * edge_status, device_type) consumed by the Overview page. ApiException
	 * propagates.
	 *
	 * Fires `GET /plugin/v1/zones/{zone}/cache/performance_statistics?period=…`.
	 * Path uses `performance_statistics` (underscore) per the platform
	 * route — intentional, not a typo, do not rename.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cache_performance_statistics( string $zone_id, string $period ): array {
		return $this->resource(
			$this->payload(
				$this->client->get(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/performance_statistics',
					array( 'period' => $period )
				)
			)
		);
	}

	/**
	 * Cache configuration — Development Mode toggle.
	 *
	 * GET  /plugin/v1/zones/{zone}/cache/development_mode  → `{ status: bool }``
	 *
	 * @return array<string, mixed>
	 */
	public function get_cache_development_mode( string $zone_id ): array {
		return $this->resource(
			$this->payload(
				$this->client->get( '/zones/' . rawurlencode( $zone_id ) . '/cache/development_mode' )
			)
		);
	}

	/**
	 * Cache configuration — Development Mode toggle.
	 *
	 * PUT  /plugin/v1/zones/{zone}/cache/development_mode  → body `{ status: bool }`
	 *
	 * @return array<string, mixed>
	 */
	public function set_cache_development_mode( string $zone_id, bool $status ): array {
		return $this->resource(
			$this->payload(
				$this->client->put(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/development_mode',
					array( 'status' => $status )
				)
			)
		);
	}

	/**
	 * Sort-query-row toggle (canonicalize ?a=1&b=2 vs ?b=2&a=1).
	 * GET  /plugin/v1/zones/{zone}/cache/sort_query_row  → `{ status: bool }`
	 *
	 * @return array<string, mixed>
	 */
	public function get_cache_sort_query_row( string $zone_id ): array {
		return $this->resource(
			$this->payload(
				$this->client->get( '/zones/' . rawurlencode( $zone_id ) . '/cache/sort_query_row' )
			)
		);
	}

	/**
	 * Sort-query-row toggle (canonicalize ?a=1&b=2 vs ?b=2&a=1).
	 * PUT  /plugin/v1/zones/{zone}/cache/sort_query_row  → body `{ status: bool }`
	 *
	 * @return array<string, mixed>
	 */
	public function set_cache_sort_query_row( string $zone_id, bool $status ): array {
		return $this->resource(
			$this->payload(
				$this->client->put(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/sort_query_row',
					array( 'status' => $status )
				)
			)
		);
	}

	/**
	 * Caching level — `basic` | `simplified` | `aggressive`. The PUT body
	 * uses the key `type` (not `value`) per the existing frontend mutation
	 * payload; the GET response carries the same value under `value`.
	 *
	 * GET  /plugin/v1/zones/{zone}/cache/level  → `{ value: string }`
	 *
	 * @return array<string, mixed>
	 */
	public function get_cache_level( string $zone_id ): array {
		return $this->resource(
			$this->payload(
				$this->client->get( '/zones/' . rawurlencode( $zone_id ) . '/cache/level' )
			)
		);
	}

	/**
	 * Caching level — `basic` | `simplified` | `aggressive`. The PUT body
	 * uses the key `type` (not `value`) per the existing frontend mutation
	 * payload; the GET response carries the same value under `value`.
	 *
	 * PUT  /plugin/v1/zones/{zone}/cache/level  → body `{ type: string }`
	 *
	 * @return array<string, mixed>
	 */
	public function set_cache_level( string $zone_id, string $type ): array {
		return $this->resource(
			$this->payload(
				$this->client->put(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/level',
					array( 'type' => $type )
				)
			)
		);
	}

	/**
	 * Browser cache TTL, seconds. `0` means "respect existing headers".
	 *
	 * GET  /plugin/v1/zones/{zone}/cache/browser_ttl  → `{ value: int }`
	 *
	 * @return array<string, mixed>
	 */
	public function get_cache_browser_ttl( string $zone_id ): array {
		return $this->resource(
			$this->payload(
				$this->client->get( '/zones/' . rawurlencode( $zone_id ) . '/cache/browser_ttl' )
			)
		);
	}

	/**
	 * Browser cache TTL, seconds. `0` means "respect existing headers".
	 *
	 * PUT  /plugin/v1/zones/{zone}/cache/browser_ttl  → body `{ value: int }`
	 *
	 * @return array<string, mixed>
	 */
	public function set_cache_browser_ttl( string $zone_id, int $value ): array {
		return $this->resource(
			$this->payload(
				$this->client->put(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/browser_ttl',
					array( 'value' => $value )
				)
			)
		);
	}

	/**
	 * Purge the zone's edge cache.
	 *
	 * POST /plugin/v1/zones/{zone}/cache/purge
	 * body `{ type, content_type, content[] }` — `type=all` flushes everything,
	 * `type=custom` invalidates the entries enumerated by `content` under the
	 * dimension named in `content_type` (`url` / `hostname` / `prefix`).
	 *
	 * @param string[] $content
	 * @return array<string, mixed>
	 */
	public function purge_cache( string $zone_id, string $type, string $content_type, array $content ): array {
		return $this->resource(
			$this->payload(
				$this->client->post(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/purge',
					array(
						'type'         => $type,
						'content_type' => $content_type,
						'content'      => array_values( $content ),
					)
				)
			)
		);
	}

	/**
	 * Paginated cache-rules list for the zone.
	 * `GET /plugin/v1/zones/{zone}/cache/cache_rules?_start&_end&search`
	 *
	 * Returns `{data: [...rows], totalCount: N}` via the shared paginator
	 * unwrap. An empty `$search` is dropped by `get_paginated_list` so the
	 * Go side's `omitempty` validator stays happy.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function list_cache_rules( string $zone_id, int $start, int $end, string $search = '' ): array {
		return $this->get_paginated_list(
			'/zones/' . rawurlencode( $zone_id ) . '/cache/cache_rules',
			array(
				'_start' => $start,
				'_end'   => $end,
				'search' => $search,
			)
		);
	}

	/**
	 * Create a cache rule on the zone.
	 * `POST /plugin/v1/zones/{zone}/cache/cache_rules`
	 *
	 * Body shape comes from the platform contract (`name`, `expression`,
	 * `action_parameters`); the service trims and forwards it verbatim.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function create_cache_rule( string $zone_id, array $payload ): array {
		return $this->resource(
			$this->payload(
				$this->client->post(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/cache_rules',
					$payload
				)
			)
		);
	}

	/**
	 * Single cache rule lookup.
	 * `GET /plugin/v1/zones/{zone}/cache/cache_rules/{rule_id}`
	 *
	 * @return array<string, mixed>
	 */
	public function get_cache_rule( string $zone_id, string $rule_id ): array {
		return $this->resource(
			$this->payload(
				$this->client->get(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/cache_rules/' . rawurlencode( $rule_id )
				)
			)
		);
	}

	/**
	 * Replace a cache rule. `PUT /plugin/v1/zones/{zone}/cache/cache_rules/{rule_id}`.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function update_cache_rule( string $zone_id, string $rule_id, array $payload ): array {
		return $this->resource(
			$this->payload(
				$this->client->put(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/cache_rules/' . rawurlencode( $rule_id ),
					$payload
				)
			)
		);
	}

	/**
	 * Delete a cache rule. `DELETE /plugin/v1/zones/{zone}/cache/cache_rules/{rule_id}`.
	 *
	 * @return array<string, mixed>
	 */
	public function delete_cache_rule( string $zone_id, string $rule_id ): array {
		return $this->resource(
			$this->payload(
				$this->client->delete(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/cache_rules/' . rawurlencode( $rule_id )
				)
			)
		);
	}

	/**
	 * Toggle a cache rule's enabled flag.
	 * `PATCH /plugin/v1/zones/{zone}/cache/cache_rules/{rule_id}/toggle-enabled`.
	 *
	 * Body is `{ enabled: bool }`.
	 *
	 * @return array<string, mixed>
	 */
	public function toggle_cache_rule( string $zone_id, string $rule_id, bool $enabled ): array {
		return $this->resource(
			$this->payload(
				$this->client->patch(
					'/zones/' . rawurlencode( $zone_id ) . '/cache/cache_rules/' . rawurlencode( $rule_id ) . '/toggle-enabled',
					array( 'enabled' => $enabled )
				)
			)
		);
	}
}
