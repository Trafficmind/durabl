<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Web-analytics endpoints proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/analytics/web/*`: server-log page statistics
 * (totals, per-dimension, map, unique counts) plus the RUM reports (page-load
 * summary/country/dimension and the Core Web Vitals breakdowns). ApiException
 * propagates so the service degrades through the shared RemoteZone gate.
 *
 * One route here is **not** a report: `metric-status`, the visitor data-collection
 * consent ({@see self::get_metric_status()}, {@see self::update_metric_status()}). It is
 * configuration the panel owns from the moment a zone is bound, and it is the
 * installation's — not a blog's. What keeps it that way is the **reach on its own routes**
 * ({@see \Durabl\Plugin\Api\WebAnalyticsController} demands `manage_network_options`
 * on both verbs) and the network scope of the mirror it feeds, not anything in
 * {@see PanelScope}: the `host`/`path` pair follows the caller's label alone, so a call
 * that does arrive under `site` — a super administrator on a subsite's Analytics screen —
 * names that blog like any other, which is what the panel requires of a `site` caller.
 */
class WebAnalyticsConnection extends AbstractConnection {

	use AnalyticsStatTrait;

	/**
	 * Total page statistic (visits or page views) for a zone as a time series.
	 * Fires `GET /zones/{zone_id}/analytics/web/total-visits-views`. Resource is a
	 * `WebStatTotalPagePeriodGroup` (`{ items: [{ period, count }] }`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_web_total_page_statistic( string $zone_id, string $period, bool $is_visit ): array {
		return $this->analytics_stat( $zone_id, 'web', 'total-visits-views', self::web_query( $period, 0, $is_visit ) );
	}

	/**
	 * Top-N time-series breakdown by a single dimension for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/web/statistic-{dimension}`. Resource is a
	 * `[]WebStat{Dimension}PeriodGroup` (`{ <dimension>, items: [{ period, count }] }`).
	 *
	 * @param string $suffix Route suffix, e.g. `statistic-country`.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_web_dimension( string $zone_id, string $suffix, string $period, int $items, bool $is_visit ): array {
		return $this->analytics_stat( $zone_id, 'web', $suffix, self::web_query( $period, $items, $is_visit ) );
	}

	/**
	 * Per-country totals for the map widget for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/web/map-country`. Resource is a
	 * `[]WebStatMapCountryResponse` (`{ country, count, load_time }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_web_map_country( string $zone_id, string $period, int $items, bool $is_visit ): array {
		return $this->analytics_stat( $zone_id, 'web', 'map-country', self::web_query( $period, $items, $is_visit ) );
	}

	/**
	 * Distinct country + IP counts for a zone over `$period`.
	 * Fires `GET /zones/{zone_id}/analytics/web/total-country-ips`. Resource is a
	 * `UniqueCountriesAndIPsResponse` (`{ unique_countries, unique_ips }`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_web_unique_countries_and_ips( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'web', 'total-country-ips', array( 'period' => $period ) );
	}

	/**
	 * Combined per-dimension top-N listing for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/web/list-request`. Resource is a
	 * `WebStatisticResponse` (`{ referers, hosts, operating_systems, paths,
	 * browsers, device_types }`, each a `[]{ <key>, count, load_time }`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_web_dimension_totals( string $zone_id, string $period, int $items, bool $is_visit ): array {
		return $this->analytics_stat( $zone_id, 'web', 'list-request', self::web_query( $period, $items, $is_visit ) );
	}

	/**
	 * RUM page-load timing summary for a zone, zero-filled server-side.
	 * Fires `GET /zones/{zone_id}/analytics/web/page-load-summary`. Resource is a
	 * `[]TimeTypeMetrics` (`{ time_type, items: [{ period, count }] }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_web_page_load_summary( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'web', 'page-load-summary', array( 'period' => $period ) );
	}

	/**
	 * RUM top-N countries by average page-load time for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/web/page-load-country-summary`.
	 * Resource is a `[]WebStatMapCountryResponse` (`{ country, count, load_time }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_web_page_load_country_summary( string $zone_id, string $period, int $items ): array {
		return $this->analytics_stat( $zone_id, 'web', 'page-load-country-summary', self::web_query( $period, $items, false ) );
	}

	/**
	 * RUM per-dimension top-N listing by average page-load time for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/web/page-load-statistic-summary`.
	 * Resource is a `WebStatisticResponse` (`{ referers, hosts, operating_systems,
	 * paths, browsers, device_types }`, each a `[]{ <key>, count, load_time }`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_web_page_load_statistic_summary( string $zone_id, string $period, int $items ): array {
		return $this->analytics_stat( $zone_id, 'web', 'page-load-statistic-summary', self::web_query( $period, $items, false ) );
	}

	/**
	 * Core Web Vitals good/needs-improvement/poor distribution for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/web/core-web-vitals-all`. Resource is an
	 * `AllWebVitalsStatisticsResponse` (`{ LCP, INP, CLS }`, each `{ good,
	 * needsImprovement, poor }`).
	 *
	 * @return array<string, mixed>
	 */
	public function get_web_core_vitals_all( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'web', 'core-web-vitals-all', array( 'period' => $period ) );
	}

	/**
	 * Core Web Vitals values for one metric, broken down by `$type`, for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/web/core-web-vitals-{metric}`.
	 * Resource is a `[]MetricValuesResponse` (`{ key, good, needsImprovement, poor }`).
	 *
	 * @param string $metric `lcp` | `inp` | `cls`.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_web_core_vitals( string $zone_id, string $metric, string $type, string $period, int $items ): array {
		return $this->analytics_stat(
			$zone_id,
			'web',
			'core-web-vitals-' . $metric,
			self::web_query( $period, $items, false ) + array( 'type' => $type )
		);
	}

	/**
	 * LCP percentile (P50/P75/P90/P95) time series for a zone, zero-filled server-side.
	 * Fires `GET /zones/{zone_id}/analytics/web/core-web-vitals-percentiles`.
	 * Resource is a `[]LCPPercentileResponse` (`{ percentile_type, items: [{ period, count }] }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_web_core_vitals_percentiles( string $zone_id, string $period ): array {
		return $this->analytics_stat( $zone_id, 'web', 'core-web-vitals-percentiles', array( 'period' => $period ) );
	}

	/**
	 * Top-N LCP element selectors by average LCP for a zone.
	 * Fires `GET /zones/{zone_id}/analytics/web/core-web-vitals-lcp-element`.
	 * Resource is a `[]LCPElementStat` (`{ element, avg_lcp, counts }`).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_web_core_vitals_lcp_element( string $zone_id, string $period, int $items ): array {
		return $this->analytics_stat( $zone_id, 'web', 'core-web-vitals-lcp-element', self::web_query( $period, $items, false ) );
	}

	/**
	 * The zone's visitor data-collection consent.
	 * Fires `GET /zones/{zone_id}/analytics/web/metric-status`. Resource is
	 * `{ status: bool }`.
	 *
	 * @return array{status: bool}
	 */
	public function get_metric_status( string $zone_id ): array {
		return self::consent(
			$this->zone_get( $this->zone_path( $zone_id, 'analytics', 'web', 'metric-status' ) )
		);
	}

	/**
	 * Persist the zone's visitor data-collection consent.
	 * Fires `PUT /zones/{zone_id}/analytics/web/metric-status` with `{ status: bool }`.
	 *
	 * The panel answers a consent write with an **acknowledgement** envelope —
	 * `payload.result.message` ("Data Collection Deactivated") — not the persisted
	 * resource, so there is usually no flag on the response to read back.
	 * {@see self::consent()} refuses a flagless resource, which turned every
	 * successful save into a 502 the caller logged as a failed remote write: the
	 * mirror {@see \Durabl\Plugin\Service\MetricLogService::collection_active()}
	 * reads was left holding the old value while the panel had already switched, and
	 * the toggle rolled back on a save that went through.
	 *
	 * So a response that *does* carry the flag is read as before, and one that does not
	 * is confirmed with a `GET` rather than trusted to equal `$status`: the mirror must
	 * follow what the panel stored, not what was asked, or a value the panel normalises
	 * leaves the two disagreeing. The confirming read keeps `consent()` strict — a panel
	 * that answers neither call with a flag still raises, and the guard falls the write
	 * back to the mirror, which is the safe pre-existing behaviour.
	 *
	 * **A confirming read that never lands is not a failed write, though.** The `PUT` has
	 * already been acknowledged upstream at that point, so letting a transient failure of
	 * the second call propagate turned a save the panel accepted into a `WP_Error`: the
	 * caller never reached `store_metric_status()`, the toggle rolled back and the mirror
	 * kept the old value while the panel and the edge had switched — the same divergence
	 * as above, in a narrower window. So a failure of the confirming **call** falls back
	 * to the value the panel acknowledged (`$status`) with a logged warning, while the
	 * `PUT` itself keeps failing loudly and a confirming read that lands without the flag
	 * still raises through `consent()`.
	 *
	 * @return array{status: bool}
	 */
	public function update_metric_status( string $zone_id, bool $status ): array {
		$stored = $this->resource(
			$this->client->put(
				$this->zone_path( $zone_id, 'analytics', 'web', 'metric-status' ),
				array( 'status' => $status )
			)
		);

		if ( array_key_exists( 'status', $stored ) ) {
			return self::consent( $stored );
		}

		try {
			$confirmed = $this->zone_get( $this->zone_path( $zone_id, 'analytics', 'web', 'metric-status' ) );
		} catch ( ApiException $e ) {
			Logger::log_warning(
				'WebAnalytics: the panel acknowledged the data-collection consent but the confirming read failed; mirroring the acknowledged value.',
				array(
					'message' => $e->getMessage(),
					'status'  => $status,
				)
			);

			return array( 'status' => $status );
		}

		return self::consent( $confirmed );
	}

	/**
	 * Normalise the consent resource, **refusing** one that does not carry the flag.
	 *
	 * Deliberately not the `(bool) ( $resource['status'] ?? false )` coercion the report
	 * methods use on their own fields: a missing key would read as "collection off", and
	 * this value gates whether the RUM beacon is injected at all
	 * ({@see \Durabl\Plugin\Service\MetricLogService::collection_active()}). An
	 * absent flag is an upstream shape the plugin cannot interpret, so it raises and
	 * `RemoteZoneService::guard()` logs it and falls the read back to the local mirror —
	 * the stored answer stands instead of being silently revoked.
	 *
	 * Reached from the write path only for a response that carries the flag, or for a
	 * confirming read that landed: the panel's acknowledgement envelope has none, and
	 * {@see self::update_metric_status()} confirms that one with a `GET` instead of
	 * handing an ack in here to be refused. A confirming `GET` that never lands does not
	 * reach here either — that write falls back to the acknowledged value.
	 *
	 * @param  array<string, mixed> $stored The unwrapped `payload.resource`.
	 * @return array{status: bool}
	 */
	private static function consent( array $stored ): array {
		if ( ! array_key_exists( 'status', $stored ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( 'Trafficmind API returned no data-collection status.', 502 );
		}

		return array( 'status' => (bool) $stored['status'] );
	}

	/**
	 * Build the shared web-analytics query: `period`, `items` (omitted when 0),
	 * and the `isVisitStatistic` flag the Go side parses with `strconv.ParseBool`.
	 *
	 * @return array<string, mixed>
	 */
	private static function web_query( string $period, int $items, bool $is_visit ): array {
		return array(
			'period'           => $period,
			'items'            => $items > 0 ? $items : null,
			'isVisitStatistic' => $is_visit ? 'true' : 'false',
		);
	}
}
