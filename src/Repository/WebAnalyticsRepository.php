<?php
namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;
use Durabl\Plugin\Tools\Analytics\WindowComparison;

defined( 'ABSPATH' ) || exit;

/**
 * Read model for the Visitor / Web analytics page.
 *
 * Every report reads the pre-aggregated traffic tables; `request_logs` is never a
 * source here, holding minutes of history at real traffic against windows measured
 * in days. Its counters come from the edge-aligned definitions in
 * {@see Query\RequestLogMetrics} — "page views" are HTML documents served OK,
 * "visits" those entered from another host — shared with
 * {@see TrafficAnalyticsRepository} so the two pages and the remote-mode server
 * agree.
 *
 * Anything needing real RUM data (load_time, core web vitals, percentiles, LCP
 * elements) is not served here; see WebAnalyticsService for the blocked endpoints.
 */
class WebAnalyticsRepository {

	/**
	 * API dimension key => physical, whitelisted column name. User-supplied values are
	 * resolved through this map, never interpolated directly.
	 *
	 * `browser` / `operating_system` / `device_type` are backed by the parsed-UA columns
	 * from Migration0018; the API key stays distinct from the column name (e.g.
	 * `operating_system` → `os`).
	 */
	private const DIMENSION_COLS = array(
		'country'          => 'country',
		'path'             => 'path',
		'referer'          => 'referer',
		'host'             => 'host',
		'browser'          => 'browser',
		'operating_system' => 'os',
		'device_type'      => 'device_type',
	);

	/**
	 * Physical column => rollup dimension key. The rollup materialises each of these
	 * under the column's own name, so the map is an identity — kept explicit because
	 * {@see TrafficAggregateQueries} whitelists against {@see TrafficDimensions::all()},
	 * where a typo yields an empty report rather than an error.
	 */
	private const DIMENSION_KEYS = array(
		'country'     => TrafficDimensions::DIM_COUNTRY,
		'path'        => TrafficDimensions::DIM_PATH,
		'referer'     => TrafficDimensions::DIM_REFERER,
		'host'        => TrafficDimensions::DIM_HOST,
		'browser'     => TrafficDimensions::DIM_BROWSER,
		'os'          => TrafficDimensions::DIM_OS,
		'device_type' => TrafficDimensions::DIM_DEVICE_TYPE,
	);

	/**
	 * Canonical metric key for the visits/page-views toggle — also the name of the
	 * aggregate counter column. The bool only selects which counter is read, so the
	 * value is never raw user input.
	 */
	private static function metric( bool $is_visit ): string {
		return $is_visit ? 'visits' : 'page_views';
	}

	/**
	 * Total page statistic (visits or page views) per time interval.
	 * Gap-filling is left to the service.
	 *
	 * @param string $period   One of the supported web periods.
	 * @param bool   $is_visit True → visits; false → page views.
	 * @return array<int,array{period:string,count:int}>
	 */
	public function total_page_statistic( string $period, bool $is_visit ): array {
		$metric = self::metric( $is_visit );

		return array_map(
			static function ( array $row ) use ( $metric ): array {
				return array(
					'period' => $row['period'],
					'count'  => $row[ $metric ],
				);
			},
			// Zero-valued buckets are skipped: this series reports page views, so an
			// interval with traffic but none of them is not a data point.
			TrafficAggregateQueries::totals_series( $period, array( $metric ), true )
		);
	}

	/**
	 * Visits or page views summed over the window of the same length right before the
	 * current one, or null when the period is not compared
	 * ({@see WindowComparison::is_compared()}). Read from the same totals tier as the series.
	 *
	 * @param string $period   One of the supported web periods.
	 * @param bool   $is_visit True → visits; false → page views.
	 */
	public function total_page_previous( string $period, bool $is_visit ): ?int {
		if ( ! WindowComparison::is_compared( $period ) ) {
			return null;
		}

		$metric = self::metric( $is_visit );

		return (int) ( TrafficAggregateQueries::totals_window( $period, array( $metric ), true )[ $metric ] ?? 0 );
	}

	/**
	 * Top-N time-series breakdown by a single dimension column. Each top value
	 * gets a flat row per interval; nesting + gap-filling is left to the service.
	 * Null and empty dimension values are excluded.
	 *
	 * @param string $dimension One of the DIMENSION_COLS keys.
	 * @param string $period    One of the supported web periods.
	 * @param int    $limit     Number of top values to include.
	 * @param bool   $is_visit  True → visits; false → page views.
	 * @return array<int,array{value:string,period:string,count:int}>
	 */
	public function dimension_statistic( string $dimension, string $period, int $limit, bool $is_visit ): array {
		$col = self::DIMENSION_COLS[ $dimension ] ?? null;
		if ( null === $col ) {
			return array();
		}
		return $this->dimension_statistic_series( self::DIMENSION_KEYS[ $col ], $period, self::metric( $is_visit ), max( 1, $limit ) );
	}

	/**
	 * Per-country totals for the choropleth map. Rows with an empty country are
	 * excluded. `load_time` is always 0.0 (no RUM timing source — see class doc).
	 *
	 * @param string $period   One of the supported web periods.
	 * @param int    $limit    0 = no limit.
	 * @param bool   $is_visit True → visits; false → page views.
	 * @return array<int,array{country:string,count:int,load_time:float}>
	 */
	public function map_country( string $period, int $limit, bool $is_visit ): array {
		$metric = self::metric( $is_visit );

		return array_map(
			static function ( array $row ) use ( $metric ): array {
				return array(
					'country'   => $row['label'],
					'count'     => $row[ $metric ],
					'load_time' => 0.0,
				);
			},
			TrafficAggregateQueries::dimension_totals( $period, TrafficDimensions::DIM_COUNTRY, array( $metric ), $limit )
		);
	}

	/**
	 * Distinct country and distinct IP counts over the period window.
	 *
	 * @param string $period One of the supported web periods.
	 * @return array{unique_countries:int,unique_ips:int}
	 */
	public function unique_countries_and_ips( string $period ): array {
		// The distinct-IP half must be a COUNT(DISTINCT) over `traffic_visitors`,
		// never a sum of per-bucket counts: anyone active in two buckets would be
		// counted twice.
		return array(
			'unique_countries' => TrafficAggregateQueries::dimension_label_count( $period, TrafficDimensions::DIM_COUNTRY ),
			'unique_ips'       => TrafficAggregateQueries::visitor_window_count( $period ),
		);
	}

	/**
	 * Combined per-dimension top-N listing (the "list-request" report /
	 * WebStatisticResponse contract). `load_time` is always 0.0.
	 *
	 * The parsed-UA dimensions keep the response element keys `browser` / `os` /
	 * `device_type`. Note the asymmetry: the per-period OS endpoint takes
	 * `operating_system`, while this summary follows WebStatisticResponse.
	 *
	 * @param string $period   One of the supported web periods.
	 * @param int    $limit    Number of top values per dimension.
	 * @param bool   $is_visit True → visits; false → page views.
	 * @return array<string,array<int,array<string,int|float|string>>>
	 */
	public function dimension_totals( string $period, int $limit, bool $is_visit ): array {
		$top = max( 1, $limit );
		return array(
			'referers'          => $this->top_counts( 'referer', 'referer', $period, $top, $is_visit ),
			'hosts'             => $this->top_counts( 'host', 'host', $period, $top, $is_visit ),
			'paths'             => $this->top_counts( 'path', 'path', $period, $top, $is_visit ),
			'browsers'          => $this->top_counts( 'browser', 'browser', $period, $top, $is_visit ),
			'operating_systems' => $this->top_counts( 'os', 'os', $period, $top, $is_visit ),
			'device_types'      => $this->top_counts( 'device_type', 'device_type', $period, $top, $is_visit ),
		);
	}

	/**
	 * Top-N counts for a single dimension column over the period window,
	 * shaped as {<key>, count, load_time}. `load_time` is always 0.0.
	 *
	 * @param key-of<self::DIMENSION_KEYS> $col      Whitelisted physical column name.
	 * @param string                       $key      JSON key for the dimension value in the result.
	 * @param string                       $period   One of the supported web periods.
	 * @param int                          $limit    Number of top values to include.
	 * @param bool                         $is_visit True → visits; false → page views.
	 * @return array<int,array<string,int|float|string>>
	 */
	private function top_counts( string $col, string $key, string $period, int $limit, bool $is_visit ): array {
		$metric = self::metric( $is_visit );

		return array_map(
			static function ( array $row ) use ( $key, $metric ): array {
				return array(
					$key        => $row['label'],
					'count'     => $row[ $metric ],
					'load_time' => 0.0,
				);
			},
			TrafficAggregateQueries::dimension_totals( $period, self::DIMENSION_KEYS[ $col ], array( $metric ), $limit )
		);
	}

	/**
	 * Series body of {@see self::dimension_statistic()}: rank the top-N labels over
	 * the window, then fetch the series for those labels only. Ranking per bucket
	 * instead would put a label that showed up in a single interval on the chart.
	 *
	 * @return array<int,array{value:string,period:string,count:int}>
	 */
	private function dimension_statistic_series( string $dimension, string $period, string $metric, int $limit ): array {
		$labels = array_column(
			TrafficAggregateQueries::dimension_totals( $period, $dimension, array( $metric ), $limit ),
			'label'
		);

		if ( empty( $labels ) ) {
			return array();
		}

		return array_map(
			static function ( array $row ) use ( $metric ): array {
				return array(
					'value'  => $row['label'],
					'period' => $row['period'],
					'count'  => $row[ $metric ],
				);
			},
			TrafficAggregateQueries::dimension_series( $period, $dimension, array( $metric ), $labels )
		);
	}
}
