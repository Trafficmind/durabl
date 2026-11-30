<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * DNS endpoints proxied per zone, under `/plugin/v1/zones/{zone_id}/dns-records*`:
 * the records CRUD (+ bulk-delete and zone-file import) and the DNS-query
 * analytics breakdowns. ApiException propagates so the service decides what to
 * surface.
 */
class DnsConnection extends AbstractConnection {

	/**
	 * Paginated DNS records list.
	 * `GET /plugin/v1/zones/{zone}/dns-records?_start&_end&search&type&proxy_status`
	 * → `{data, totalCount}`. Empty filter values are dropped by
	 * `get_paginated_list` so the Go side's `omitempty` validators stay
	 * happy.
	 *
	 * @param array<string, scalar|null> $filters Optional `search`, `type`,
	 *        `proxy_status` (true/false) — pass-through; whitelisting lives
	 *        in the controller / platform.
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function list_dns_records( string $zone_id, int $start, int $end, array $filters = array() ): array {
		return $this->get_paginated_list(
			$this->zone_path( $zone_id, 'dns-records' ),
			array(
				'_start'       => $start,
				'_end'         => $end,
				'search'       => $filters['search'] ?? null,
				'type'         => $filters['type'] ?? null,
				'proxy_status' => $filters['proxy_status'] ?? null,
			)
		);
	}

	/**
	 * Create a DNS record. `POST /plugin/v1/zones/{zone}/dns-records`.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function create_dns_record( string $zone_id, array $payload ): array {
		return $this->resource(
			$this->payload(
				$this->client->post(
					$this->zone_path( $zone_id, 'dns-records' ),
					$payload
				)
			)
		);
	}

	/**
	 * Replace a DNS record. `PUT /plugin/v1/zones/{zone}/dns-records/{id}`.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function update_dns_record( string $zone_id, string $record_id, array $payload ): array {
		return $this->resource(
			$this->payload(
				$this->client->put(
					$this->zone_path( $zone_id, 'dns-records', rawurlencode( $record_id ) ),
					$payload
				)
			)
		);
	}

	/**
	 * Partial update of a DNS record (used by the inline-comment editor on
	 * the records table). `PATCH /plugin/v1/zones/{zone}/dns-records/{id}`.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function patch_dns_record( string $zone_id, string $record_id, array $payload ): array {
		return $this->resource(
			$this->payload(
				$this->client->patch(
					$this->zone_path( $zone_id, 'dns-records', rawurlencode( $record_id ) ),
					$payload
				)
			)
		);
	}

	/**
	 * Delete one DNS record by id.
	 * `DELETE /plugin/v1/zones/{zone}/dns-records/{id}`.
	 *
	 * @return array<string, mixed>
	 */
	public function delete_dns_record( string $zone_id, string $record_id ): array {
		return $this->resource(
			$this->payload(
				$this->client->delete(
					$this->zone_path( $zone_id, 'dns-records', rawurlencode( $record_id ) )
				)
			)
		);
	}

	/**
	 * Bulk-delete by id list.
	 * `POST /plugin/v1/zones/{zone}/dns-records/bulk-delete` with body `{ ids: [...] }`.
	 *
	 * @param int[] $ids Record ids, sent as numbers (the panel's `[]uint`).
	 * @return array<string, mixed>
	 */
	public function bulk_delete_dns_records( string $zone_id, array $ids ): array {
		return $this->resource(
			$this->payload(
				$this->client->post(
					$this->zone_path( $zone_id, 'dns-records', 'bulk-delete' ),
					array( 'ids' => array_values( $ids ) )
				)
			)
		);
	}

	/**
	 * Import records (BIND zone file or similar).
	 *
	 * `POST multipart/form-data /plugin/v1/zones/{zone}/dns-records/import` —
	 * the upstream Go handler reads the file via `c.MultipartForm()`
	 * (`form.File["file"]`) and the `proxyEnabled` string flag via
	 * `form.Value["proxyEnabled"]`. JSON body fails parsing on the Go side
	 * (multipart-only), so we must go through `post_multipart()`.
	 *
	 * @return array<string, mixed>
	 */
	public function import_dns_records( string $zone_id, string $contents, string $filename, bool $proxy_enabled ): array {
		return $this->resource(
			$this->payload(
				$this->client->post_multipart(
					$this->zone_path( $zone_id, 'dns-records', 'import' ),
					array( 'proxyEnabled' => $proxy_enabled ? 'true' : 'false' ),
					array(
						array(
							'name'         => 'file',
							'filename'     => '' !== $filename ? $filename : 'records.txt',
							'contents'     => $contents,
							'content_type' => 'text/plain',
						),
					)
				)
			)
		);
	}

	/**
	 * Comprehensive DNS analytics overview for the bound zone over `$period`.
	 * Fires `GET /plugin/v1/zones/{zone}/dns-records/analytics/request`.
	 *
	 * Returns the verbatim panel payload (record-type counts, source-IP
	 * counts, datacenter counts, transport / IP-version splits, response-code
	 * breakdown, ...). `limit` is forwarded as the top-N cap used by the
	 * frontend's items selector.
	 *
	 * @return array<string, mixed>
	 */
	public function get_dns_analytics_request( string $zone_id, string $period, int $limit ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'dns-records', 'analytics', 'request' ),
			array(
				'period' => $period,
				'items'  => $limit,
			)
		);
	}

	/**
	 * Per-query-name traffic breakdown over `$period`.
	 * Fires `GET /plugin/v1/zones/{zone}/dns-records/analytics/query-name`.
	 *
	 * Shape (per row): `{ domain, items: [{ period, count }] }`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_dns_analytics_query_name( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'dns-records', 'analytics', 'query-name' ),
			array(
				'period' => $period,
			)
		);
	}

	/**
	 * Per-query-type traffic breakdown over `$period`.
	 * Fires `GET /plugin/v1/zones/{zone}/dns-records/analytics/query-type`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_dns_analytics_query_type( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'dns-records', 'analytics', 'query-type' ),
			array(
				'period' => $period,
			)
		);
	}

	/**
	 * Per-source-IP traffic breakdown over `$period`.
	 * Fires `GET /plugin/v1/zones/{zone}/dns-records/analytics/query-source-ip`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_dns_analytics_query_source_ip( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'dns-records', 'analytics', 'query-source-ip' ),
			array(
				'period' => $period,
			)
		);
	}

	/**
	 * Per-datacenter traffic breakdown over `$period`.
	 * Fires `GET /plugin/v1/zones/{zone}/dns-records/analytics/query-datacenter`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_dns_analytics_query_datacenter( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'dns-records', 'analytics', 'query-datacenter' ),
			array(
				'period' => $period,
			)
		);
	}

	/**
	 * Per-response-code traffic breakdown over `$period`.
	 * Fires `GET /plugin/v1/zones/{zone}/dns-records/analytics/query-response-code`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_dns_analytics_query_response_code( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'dns-records', 'analytics', 'query-response-code' ),
			array(
				'period' => $period,
			)
		);
	}

	/**
	 * Singleton DNS-query counters over `$period`: total queries, avg /sec,
	 * unique source IPs and unique serving datacenters, with the same four over the
	 * window before `$period` as `prev_*` (absent for 30d or when the panel cannot
	 * read the previous window in time). Fires
	 * `GET /plugin/v1/zones/{zone}/dns-records/analytics/query-statistic`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_dns_analytics_query_statistic( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'dns-records', 'analytics', 'query-statistic' ),
			array(
				'period' => $period,
			)
		);
	}
}
