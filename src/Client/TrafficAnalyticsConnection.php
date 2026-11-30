<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Traffic-analytics endpoints proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/analytics/traffic/*`: request/unique-visitor series,
 * volume by country/source, the over-time series and the real-time online
 * snapshot. ApiException propagates so the service degrades through the shared
 * RemoteZone gate.
 */
class TrafficAnalyticsConnection extends AbstractConnection {

	use AnalyticsStatTrait;

	/**
	 * Request volume per time interval for a zone over `$period`.
	 * Fires `GET /zones/{zone_id}/analytics/traffic/request`. Resource is a
	 * `[]DomainRequestStatistic` (`{ period, value }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_traffic_request( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'traffic', 'request', array( 'period' => $period ) );
	}

	/**
	 * Response bytes per time interval for a zone over `$period`.
	 * Fires `GET /zones/{zone_id}/analytics/traffic/responses-size`. Resource is a
	 * `TotalDomainCachingStatistic` (`{ values: [{ period, cached, uncached }], … }`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_response_size_statistics( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'traffic', 'responses-size', array( 'period' => $period ) );
	}

	/**
	 * Distinct-visitor count per time interval for a zone over `$period`.
	 * Fires `GET /zones/{zone_id}/analytics/traffic/unique-user`. Resource is a
	 * `[]DomainUniqueUserStatistic` (`{ period, value }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_traffic_unique_user( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'traffic', 'unique-user', array( 'period' => $period ) );
	}

	/**
	 * Distinct visitors over the whole window and over the window before it.
	 * Fires `GET /zones/{zone_id}/analytics/traffic/unique-users-total`. Resource is a
	 * `UniqueUsersWindowTotal` (`{ total, prev_total }`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_traffic_unique_users_total( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'traffic', 'unique-users-total', array( 'period' => $period ) );
	}

	/**
	 * Distinct visitors over the exact range of a report and over the previous calendar range,
	 * which the panel derives from the exact range itself.
	 *
	 * @return array<string, mixed>
	 */
	public function get_traffic_unique_users_total_for_period( string $zone_id, string $period, string $date_from, string $date_to ): array {
		return $this->analytics_stat(
			$zone_id,
			'traffic',
			'unique-users-total',
			array(
				'period'   => $period,
				'dateFrom' => $date_from,
				'dateTo'   => $date_to,
			)
		);
	}

	/**
	 * Request volume grouped by country for a zone, faceted by `$metric`.
	 * Fires `GET /zones/{zone_id}/analytics/traffic/volume-by-country`.
	 * Resource is a `[]ListBarChartStatistics` (`{ label, value }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_traffic_volume_by_country( string $zone_id, string $period, string $metric ): array {
		return $this->analytics_stat(
			$zone_id,
			'traffic',
			'volume-by-country',
			array(
				'period' => $period,
				'metric' => $metric,
			)
		);
	}

	/**
	 * Top-N volume per source dimension for a zone, faceted by `$metric`.
	 * Fires `GET /zones/{zone_id}/analytics/traffic/volume-by-source`.
	 * Resource is a `map[source][]TopRecord` (`{ label, total }` per source).
	 *
	 * `asn_label_source` is deliberately not sent: it would overwrite the ASN
	 * number with the organization name, and the breakdown renders both from
	 * `label` + `organization`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_traffic_volume_by_source( string $zone_id, string $period, string $metric ): array {
		return $this->analytics_stat(
			$zone_id,
			'traffic',
			'volume-by-source',
			array(
				'period' => $period,
				'metric' => $metric,
			)
		);
	}

	/**
	 * Top-N source rows over the exact UTC range of a scheduled report.
	 *
	 * @return array<string, mixed>
	 */
	public function get_traffic_volume_by_source_for_period( string $zone_id, string $period, string $metric, string $date_from, string $date_to ): array {
		return $this->analytics_stat(
			$zone_id,
			'traffic',
			'volume-by-source',
			array(
				'period'   => $period,
				'metric'   => $metric,
				'dateFrom' => $date_from,
				'dateTo'   => $date_to,
			)
		);
	}

	/**
	 * Traffic over-time series (per-metric totals + optional source breakdown).
	 * Fires `GET /zones/{zone_id}/analytics/traffic/over-time`. Resource is a
	 * `ResponseHttpTrafficStatistics` (`{ total_data, sources }`). `update_interval`
	 * is required by the Go request struct (SSE polling cadence) but unused for the
	 * one-shot read, so a fixed `1` is sent.
	 *
	 * @return array<string, mixed>
	 */
	public function get_traffic_over_time( string $zone_id, string $period, string $metric, string $source ): array {
		return $this->analytics_stat(
			$zone_id,
			'traffic',
			'over-time',
			array(
				'period'          => $period,
				'metric'          => $metric,
				'source'          => $source,
				'update_interval' => 1,
			)
		);
	}

	/**
	 * Traffic totals and series over the exact range of a report; the previous totals are the
	 * previous calendar range's, which the panel derives from the exact range itself.
	 * The response also carries 24 hourly averages and daily distinct visitors.
	 *
	 * @return array<string, mixed>
	 */
	public function get_traffic_over_time_for_period( string $zone_id, string $period, string $metric, string $source, string $date_from, string $date_to ): array {
		return $this->analytics_stat(
			$zone_id,
			'traffic',
			'over-time',
			array(
				'period'          => $period,
				'metric'          => $metric,
				'source'          => $source,
				'update_interval' => 1,
				'dateFrom'        => $date_from,
				'dateTo'          => $date_to,
			)
		);
	}

	/**
	 * Real-time online visitor snapshot for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/traffic/online`. Resource is a
	 * `ResponseDomainOnlineStatistics` (`{ total, list, chart }`); the caller
	 * derives `points_count` locally.
	 *
	 * @return array<string, mixed>
	 */
	public function get_traffic_online( string $zone_id ): array {
		return $this->analytics_stat( $zone_id, 'traffic', 'online' );
	}
}
