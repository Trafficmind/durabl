<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * AI Crawl-Control endpoints proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/ai/*`: crawler list + allow/block status, crawl
 * settings, robots.txt policy + availability/violation tables, the most-crawled
 * path stats, the AI-traffic stat breakdowns and the AI-friendly markdown
 * toggle. ApiException propagates so the service degrades through the shared
 * RemoteZone gate.
 */
class AiCrawlerConnection extends AbstractConnection {

	/**
	 * AI-stats endpoints proxied per zone, under `/zones/{zone_id}/ai/stats/*`.
	 * Thin sugar over {@see self::zone_get()} that prefixes the AI-stats path;
	 * query keys match the Go-side request structs verbatim.
	 *
	 * @param array<string, mixed> $extra Extra query params merged on top of `period`.
	 * @return array<string, mixed>
	 */
	private function ai_stat( string $zone_id, string $suffix, string $period, array $extra = array() ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'ai', 'stats', $suffix ),
			array( 'period' => $period ) + $extra
		);
	}

	/**
	 * Fetch AI/LLM crawler metrics for a given zone over `$period`.
	 *
	 * Fires `GET /plugin/v1/zones/{zone_id}/ai/crawlers?period=...` and unwraps
	 * the `payload.resource` list (panel emits a v2 envelope wrapping a
	 * `ResponseAICrawler[]`). Empty array on shape mismatch; ApiException
	 * propagates on transport / status errors.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_ai_crawlers( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'ai', 'crawlers' ),
			array( 'period' => $period )
		);
	}

	/**
	 * Set the allow/block status for a single crawler within a zone.
	 *
	 * Fires `PUT /plugin/v1/zones/{zone_id}/ai/crawlers` with
	 * `{ crawler_id, status }` (Go-side: `oneof=allowed blocked`). Returns
	 * the unwrapped `payload.resource`. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function update_ai_crawler_status( string $zone_id, int $crawler_id, string $status ): array {
		$response = $this->client->put(
			$this->zone_path( $zone_id, 'ai', 'crawlers' ),
			array(
				'crawler_id' => $crawler_id,
				'status'     => $status,
			)
		);
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}

	/**
	 * Set the allow/block status for multiple crawlers within a zone in a
	 * single call.
	 *
	 * Fires `PUT /plugin/v1/zones/{zone_id}/ai/crawlers/batch` with
	 * `{ crawler_ids, status }` (Go-side: `crawler_ids` validated
	 * `required,min=1,max=100,dive,gt=0`, `status` `oneof=allowed blocked`).
	 * Returns the unwrapped `payload.resource`. ApiException propagates.
	 *
	 * @param int[] $crawler_ids
	 * @return array<string, mixed>
	 */
	public function update_ai_crawlers_status_batch( string $zone_id, array $crawler_ids, string $status ): array {
		$response = $this->client->put(
			$this->zone_path( $zone_id, 'ai', 'crawlers', 'batch' ),
			array(
				'crawler_ids' => array_values( $crawler_ids ),
				'status'      => $status,
			)
		);
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}

	/**
	 * Current AI crawl-control settings for a zone (`response_code`,
	 * `response_message`).
	 *
	 * Fires `GET /plugin/v1/zones/{zone_id}/ai/settings` and unwraps
	 * `payload.resource`. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function get_ai_settings( string $zone_id ): array {
		return $this->zone_get( $this->zone_path( $zone_id, 'ai', 'settings' ) );
	}

	/**
	 * Update AI crawl-control settings for a zone.
	 *
	 * Fires `PUT /plugin/v1/zones/{zone_id}/ai/settings` with
	 * `{ response_code, response_message }` and unwraps `payload.resource`
	 * (panel returns a success message). ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function update_ai_settings( string $zone_id, int $response_code, string $response_message ): array {
		$response = $this->client->put(
			$this->zone_path( $zone_id, 'ai', 'settings' ),
			array(
				'response_code'    => $response_code,
				'response_message' => $response_message,
			)
		);
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}

	/**
	 * Current robots.txt policy state for a zone.
	 *
	 * Fires `GET /plugin/v1/zones/{zone_id}/ai/robots/status` and unwraps
	 * `payload.resource`. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function get_ai_robots_status( string $zone_id ): array {
		return $this->zone_get( $this->zone_path( $zone_id, 'ai', 'robots', 'status' ) );
	}

	/**
	 * Toggle robots.txt policy enforcement for a zone.
	 *
	 * Fires `PUT /plugin/v1/zones/{zone_id}/ai/robots` with `{ status: bool }`
	 * and unwraps `payload.resource`. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function switch_ai_robots( string $zone_id, bool $status ): array {
		$response = $this->client->put(
			$this->zone_path( $zone_id, 'ai', 'robots' ),
			array( 'status' => $status )
		);
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}

	/**
	 * Paginated robots availability table for a zone over `$period`.
	 * Normalises the new platform paginated envelope to the wire shape
	 * `{ data: items, totalCount: pagination.total }`. ApiException propagates.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function get_ai_robots_availability( string $zone_id, string $period, int $start, int $end, string $crawler_name = '', string $company = '', string $category = '' ): array {
		return $this->get_paginated_list(
			$this->zone_path( $zone_id, 'ai', 'robots', 'availability' ),
			array(
				'period'       => $period,
				'_start'       => $start,
				'_end'         => $end,
				'crawler_name' => $crawler_name,
				'company'      => $company,
				'category'     => $category,
			)
		);
	}

	/**
	 * Paginated robots violations table for a zone over `$period`. Same
	 * shape as {@see self::get_ai_robots_availability()}.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function get_ai_robots_violations( string $zone_id, string $period, int $start, int $end, string $crawler_name = '', string $company = '', string $category = '' ): array {
		return $this->get_paginated_list(
			$this->zone_path( $zone_id, 'ai', 'robots', 'violations' ),
			array(
				'period'       => $period,
				'_start'       => $start,
				'_end'         => $end,
				'crawler_name' => $crawler_name,
				'company'      => $company,
				'category'     => $category,
			)
		);
	}

	/**
	 * Most-crawled paths, paginated. `$status` of 0 → no status filter.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function get_ai_most_crawled_paths( string $zone_id, string $period, int $start, int $end, int $status = 0, string $crawler_name = '', string $company = '', string $category = '' ): array {
		return $this->get_paginated_list(
			$this->zone_path( $zone_id, 'ai', 'stats', 'most-crawled-paths' ),
			array(
				'period'       => $period,
				'_start'       => $start,
				'_end'         => $end,
				'status'       => $status > 0 ? $status : '',
				'crawler_name' => $crawler_name,
				'company'      => $company,
				'category'     => $category,
			)
		);
	}

	/**
	 * Most-crawled path patterns, paginated. Same shape as
	 * {@see self::get_ai_most_crawled_paths()}.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function get_ai_most_crawled_path_patterns( string $zone_id, string $period, int $start, int $end, int $status = 0, string $crawler_name = '', string $company = '', string $category = '' ): array {
		return $this->get_paginated_list(
			$this->zone_path( $zone_id, 'ai', 'stats', 'most-crawled-path-patterns' ),
			array(
				'period'       => $period,
				'_start'       => $start,
				'_end'         => $end,
				'status'       => $status > 0 ? $status : '',
				'crawler_name' => $crawler_name,
				'company'      => $company,
				'category'     => $category,
			)
		);
	}

	/**
	 * Total request stats for a zone over `$period`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_ai_total_requests( string $zone_id, string $period, string $crawler_name = '', string $company = '', string $category = '' ): array {
		return $this->ai_stat(
			$zone_id,
			'total-requests',
			$period,
			array(
				'crawler_name' => $crawler_name,
				'company'      => $company,
				'category'     => $category,
			)
		);
	}

	/**
	 * AI referral traffic breakdown (sources / destinations).
	 *
	 * @return array<mixed>
	 */
	public function get_ai_referral_traffic( string $zone_id, string $period, int $limit, string $metric_type, string $crawler_name = '', string $company = '', string $category = '' ): array {
		return $this->ai_stat(
			$zone_id,
			'ai-referral-traffic',
			$period,
			array(
				'limit'        => $limit,
				'metric_type'  => $metric_type,
				'crawler_name' => $crawler_name,
				'company'      => $company,
				'category'     => $category,
			)
		);
	}

	/**
	 * Allowed traffic over time, faceted by `$source` (e.g. crawler) and
	 * `$metric_type` (requests/bytes).
	 *
	 * @return array<mixed>
	 */
	public function get_ai_allowed_traffic_over_time( string $zone_id, string $period, int $limit, string $source, string $metric_type, string $crawler_name = '', string $company = '', string $category = '' ): array {
		return $this->ai_stat(
			$zone_id,
			'allowed-traffic-over-time',
			$period,
			array(
				'limit'        => $limit,
				'source'       => $source,
				'metric_type'  => $metric_type,
				'crawler_name' => $crawler_name,
				'company'      => $company,
				'category'     => $category,
			)
		);
	}

	/**
	 * Traffic breakdown by HTTP status code.
	 *
	 * @return array<mixed>
	 */
	public function get_ai_status_codes_traffic( string $zone_id, string $period, int $limit, string $crawler_name = '', string $company = '', string $category = '' ): array {
		return $this->ai_stat(
			$zone_id,
			'status-codes-traffic',
			$period,
			array(
				'limit'        => $limit,
				'crawler_name' => $crawler_name,
				'company'      => $company,
				'category'     => $category,
			)
		);
	}

	/**
	 * Crawlers summary stats for a zone over `$period`, optionally filtered
	 * by `crawler_name` / `company` / `category`.
	 *
	 * Fires `GET /plugin/v1/zones/{zone_id}/ai/stats/crawlers-summary?...`
	 * and unwraps `payload.resource`. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function get_ai_crawlers_summary( string $zone_id, string $period, string $crawler_name = '', string $company = '', string $category = '' ): array {
		return $this->ai_stat(
			$zone_id,
			'crawlers-summary',
			$period,
			array(
				'crawler_name' => $crawler_name,
				'company'      => $company,
				'category'     => $category,
			)
		);
	}

	/**
	 * Toggle the "AI-friendly markdown" flag for a zone.
	 *
	 * Fires `PUT /plugin/v1/zones/{zone_id}/ai/markdown`. Empty body — the
	 * panel flips the current state. Returns the v2-envelope payload
	 * (typically `{ resource: …, meta: … }`). ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function switch_ai_markdown( string $zone_id ): array {
		$response = $this->client->put(
			$this->zone_path( $zone_id, 'ai', 'markdown' )
		);

		return $this->payload( $response );
	}
}
