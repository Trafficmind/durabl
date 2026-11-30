<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Security-analytics endpoints proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/analytics/security/*`: top-threat breakdowns
 * (count/country/browser/type), the traffic + attack-analytics series and the
 * WAF events reports (by action/service/source, summary, and the paginated
 * sampled log). ApiException propagates so the service degrades through the
 * shared RemoteZone gate.
 */
class SecurityAnalyticsConnection extends AbstractConnection {

	use AnalyticsStatTrait;

	/**
	 * Top threat statistics (count / country / type / browser) for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/security/threats-top`. Resource is a
	 * `map[bucket]ThreatsTopStatistic` (`{ label, total, last_month_total }`).
	 * `with_totals` asks for the `blocked` and `requests` buckets, which the panel
	 * leaves out otherwise: each costs it an extra scan of the request log.
	 *
	 * @return array<string, mixed>
	 */
	public function get_security_threats_top( string $zone_id, string $period ): array {
		return $this->analytics_stat(
			$zone_id,
			'security',
			'threats-top',
			array(
				'period'      => $period,
				'with_totals' => '1',
			)
		);
	}

	/**
	 * Threats grouped by country for a zone over `$period`.
	 * Fires `GET /zones/{zone_id}/analytics/security/threats-by-country`.
	 * Resource is a `[]ListThreatsByCountryStatistics`
	 * (`{ label, percentage, value, total_users }`).
	 *
	 * @param int $limit Max rows to return. 0 (or omitted) means unlimited —
	 *                   the panel's `limit` query param is only sent when > 0.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_security_threats_by_country( string $zone_id, string $period, int $limit = 0 ): array {
		$query = array( 'period' => $period );
		if ( $limit > 0 ) {
			$query['limit'] = $limit;
		}
		return $this->analytics_stat( $zone_id, 'security', 'threats-by-country', $query );
	}

	/**
	 * Threats grouped by browser for a zone over `$period`.
	 * Fires `GET /zones/{zone_id}/analytics/security/threats-by-browser`.
	 * Resource is a `[]ListPercentageChartStatistics`
	 * (`{ label, percentage, value }`).
	 *
	 * @param int $limit Max rows to return. 0 (or omitted) means unlimited —
	 *                   the panel's `limit` query param is only sent when > 0.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_security_threats_by_browser( string $zone_id, string $period, int $limit = 0 ): array {
		$query = array( 'period' => $period );
		if ( $limit > 0 ) {
			$query['limit'] = $limit;
		}
		return $this->analytics_stat( $zone_id, 'security', 'threats-by-browser', $query );
	}

	/**
	 * Threats grouped by WAF source type and time bucket for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/security/threats-types`. Resource is a
	 * `map[label]ChartStatistics` (`{ total, data: [{ period, label, value }] }`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_security_threats_types( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'security', 'threats-types', array( 'period' => $period ) );
	}

	/**
	 * Security traffic overview (`source=all`) or top-N source breakdown for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/security/traffic`. Resource is either a
	 * `[]SecurityTrafficAnalyticsAll` (`{ period, total_block, total_pass }`) when
	 * `source=all`, or a `[]SecurityEventsStatisticsSummary`
	 * (`{ period, source_action, total, source }`) otherwise.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_security_traffic( string $zone_id, string $period, string $source ): array {
		return $this->analytics_stat(
			$zone_id,
			'security',
			'traffic',
			array(
				'period' => $period,
				'source' => $source,
			)
		);
	}

	/**
	 * OWASP anomaly-score distribution per interval for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/security/attack-analytics`. Resource is a
	 * `[]SecurityAttackAnalytics`
	 * (`{ period, clean, likely_clean, suspicious, likely_attack, confirmed_attack }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_security_attack_analytics( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'security', 'attack-analytics', array( 'period' => $period ) );
	}

	/**
	 * Block vs challenge counts per interval for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/security/events/events-statistics-by-action`.
	 * Resource is a `[]SecurityEventsStatisticsByAction` (`{ period, block, challenge }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_security_events_by_action( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'security', 'events/events-statistics-by-action', array( 'period' => $period ) );
	}

	/**
	 * Blocked, challenged, allowed and all requests of the window for a zone, with
	 * the previous window's figures for the periods the panel compares.
	 * Fires `GET /zones/{zone_id}/analytics/security/events/events-statistics-totals`.
	 * Resource is a `SecurityEventsTotals` (`{ blocked, challenged, allowed, requests }`,
	 * each `{ total, prev_total }`, `prev_total` null for a period `WindowComparison` does not list).
	 *
	 * @return array<string, mixed>
	 */
	public function get_security_events_totals( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'security', 'events/events-statistics-totals', array( 'period' => $period ) );
	}

	/**
	 * Security totals for the exact range of a scheduled report and the previous calendar range,
	 * which the panel derives from the exact range itself.
	 * The required `period` remains for panel compatibility; the RFC 3339 UTC ranges
	 * select the figures. The resource also carries `blocked_ips` as a window total
	 * and `blocked_requests_series`/`blocked_ips_series` as the current period's ordered integer lists.
	 *
	 * @return array<string, mixed>
	 */
	public function get_security_events_totals_for_period( string $zone_id, string $period, string $date_from, string $date_to ): array {
		return $this->analytics_stat(
			$zone_id,
			'security',
			'events/events-statistics-totals',
			array(
				'period'   => $period,
				'dateFrom' => $date_from,
				'dateTo'   => $date_to,
			)
		);
	}

	/**
	 * Top-N events summary by the selected dimension for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/security/events/events-statistics-summary`.
	 * Resource is a `[]SecurityEventsStatisticsSummary` (`{ period, source_action, total, source }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_security_events_summary( string $zone_id, string $period, string $source ): array {
		return $this->analytics_stat(
			$zone_id,
			'security',
			'events/events-statistics-summary',
			array(
				'period'      => $period,
				'source'      => $source,
				'requestType' => 'summary',
			)
		);
	}

	/**
	 * Flat totals per normalized WAF verdict for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/security/events/events-statistics-by-service`.
	 * Resource is a `[]SecurityEventsStatisticsByService` (`{ field, total }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_security_events_by_service( string $zone_id, string $period ): array {
		return $this->analytics_stat(
			$zone_id,
			'security',
			'events/events-statistics-by-service',
			array(
				'period'      => $period,
				'requestType' => 'service',
			)
		);
	}

	/**
	 * Multi-dimension top-N source breakdown for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/security/events/events-statistics-source`.
	 * Resource is a `[]SecurityEventsStatisticsBySource` (`{ key, value, total }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_security_events_by_source( string $zone_id, string $period ): array {
		return $this->analytics_stat(
			$zone_id,
			'security',
			'events/events-statistics-source',
			array(
				'period'      => $period,
				'requestType' => 'by_source',
			)
		);
	}

	/**
	 * Source breakdown for the exact range of a scheduled report. Country rows may
	 * carry `unique_ips` alongside `{ key, value, total }`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_security_events_by_source_for_period( string $zone_id, string $period, string $date_from, string $date_to ): array {
		return $this->analytics_stat(
			$zone_id,
			'security',
			'events/events-statistics-source',
			array(
				'period'      => $period,
				'requestType' => 'by_source',
				'dateFrom'    => $date_from,
				'dateTo'      => $date_to,
			)
		);
	}

	/**
	 * Paginated sampled WAF event logs for a zone. Fires
	 * `GET /zones/{zone_id}/analytics/security/events/events-statistics` and
	 * normalises the paginated envelope to `{ data, totalCount }`.
	 *
	 * The WP events contract is date-range based (the frontend converts the
	 * period selector to a rolling dateFrom/dateTo window), but the Go request
	 * struct still requires a non-empty `period`. The panel ignores `period`
	 * whenever both `dateFrom` and `dateTo` are present, so a fixed filler is
	 * sent purely to satisfy validation.
	 *
	 * @param array{ip?:string,country?:string,service?:string,action?:string,owasp_rule_id?:mixed,dateFrom?:string,dateTo?:string} $filters
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function get_security_events_sampled( string $zone_id, array $filters, int $page, int $per_page ): array {
		$per_page = max( 1, $per_page );
		$start    = max( 0, ( max( 1, $page ) - 1 ) * $per_page );

		return $this->get_paginated_list(
			$this->zone_path( $zone_id, 'analytics', 'security', 'events/events-statistics' ),
			array(
				'requestType'   => 'paginated',
				'period'        => '24h',
				'_start'        => $start,
				'_end'          => $start + $per_page,
				'ip'            => $filters['ip'] ?? '',
				'country'       => $filters['country'] ?? '',
				'service'       => $filters['service'] ?? '',
				'action'        => $filters['action'] ?? '',
				'owasp_rule_id' => $filters['owasp_rule_id'] ?? '',
				'dateFrom'      => $filters['dateFrom'] ?? '',
				'dateTo'        => $filters['dateTo'] ?? '',
			)
		);
	}
}
