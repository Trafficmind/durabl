<?php
namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;
use Durabl\Plugin\Tools\Analytics\TrafficMetrics;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Read model for the Overview / Real-time HTTP pages.
 *
 * Every period-windowed report reads the pre-aggregated traffic tables and nothing
 * else — not an optimisation: `request_logs` holds minutes of history at real
 * traffic, less than any window offered here, so a raw answer would be a truncated
 * chart that looks complete. A tier that has not caught up shows what it holds.
 *
 * The `online_*` methods are the deliberate exception. Their windows — 5 minutes for
 * the headline, 8 minutes for the sparkline — sit inside the rollup's own lag, since
 * the newest aggregate bucket is a closed one, so live traffic is the one report the
 * raw log is right for.
 */
class TrafficAnalyticsRepository {

	/**
	 * Sources where an empty label should be included in results and surfaced as
	 * 'Unknown' rather than filtered out.
	 */
	private const SOURCES_UNKNOWN_EMPTY = array( 'x_requested_with' );

	/**
	 * Sources whose "not resolved" sentinel is the literal label `0`, not an empty
	 * string. `TrafficAggregateQueries`'s `$allow_empty` only ever excludes `''`, so
	 * it cannot drop this one — it must be filtered here instead, before a top-N
	 * `LIMIT` can let it crowd out a real label. GeoIP consent defaults to withheld,
	 * so without this every row in `source_asn` reads `0` until an admin opts in.
	 */
	private const SOURCES_UNRESOLVED_ZERO = array( 'source_asn' );

	/**
	 * API source key => the dimension the rollup materialises for it. Doubles as
	 * the whitelist of accepted `source` values, so an unmapped key is rejected
	 * before it reaches a query.
	 */
	private const SOURCE_DIMENSION = array(
		'all'                => TrafficDimensions::DIM_SYSTEM_TYPE,
		'source_ip'          => TrafficDimensions::DIM_IP,
		'country'            => TrafficDimensions::DIM_COUNTRY,
		'source_asn'         => TrafficDimensions::DIM_ASN,
		'path'               => TrafficDimensions::DIM_PATH,
		'host'               => TrafficDimensions::DIM_HOST,
		'http_version'       => TrafficDimensions::DIM_HTTP_VERSION,
		'edge_status_code'   => TrafficDimensions::DIM_RESPONSE_STATUS,
		'referer_host'       => TrafficDimensions::DIM_REFERER_HOST,
		'source_browser'     => TrafficDimensions::DIM_BROWSER,
		'source_os'          => TrafficDimensions::DIM_OS,
		'source_device_type' => TrafficDimensions::DIM_DEVICE_TYPE,
		'x_requested_with'   => TrafficDimensions::DIM_X_REQUESTED_WITH,
	);

	/**
	 * API metric key => aggregate counter column, and the whitelist of accepted
	 * `metric` values. Only `data_transfer` differs from its column name; the rest
	 * are 1:1 because {@see \Durabl\Plugin\Tools\Analytics\TrafficMetrics}
	 * builds its counters from the shared
	 * {@see \Durabl\Plugin\Repository\Query\RequestLogMetrics} conditions.
	 */
	private const METRIC_COLUMN = array(
		'requests'      => 'requests',
		'data_transfer' => 'bytes_out',
		'page_views'    => 'page_views',
		'visits'        => 'visits',
		'api_requests'  => 'api_requests',
	);

	/**
	 * Source keys this repository can break traffic down by.
	 *
	 * @return string[]
	 */
	public static function supported_sources(): array {
		return array_keys( self::SOURCE_DIMENSION );
	}

	/**
	 * Metric keys this repository can measure.
	 *
	 * @return string[]
	 */
	public static function supported_metrics(): array {
		return array_keys( self::METRIC_COLUMN );
	}

	// ── Volume / requests over time ───────────────────────────────────────────────

	/**
	 * Request volume grouped by country for the given period.
	 * Rows with an empty country are excluded.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @param int    $limit  0 = no limit.
	 * @param string $metric One of supported_metrics().
	 * @return array<int,array{label:string,value:int}>
	 */
	public function volume_by_country( string $period, int $limit = 0, string $metric = 'requests' ): array {
		$column = self::metric_column( $metric );

		return array_map(
			static function ( array $row ) use ( $column ): array {
				return array(
					'label' => $row['label'],
					'value' => $row[ $column ],
				);
			},
			TrafficAggregateQueries::dimension_totals( $period, TrafficDimensions::DIM_COUNTRY, array( $column ), $limit )
		);
	}

	/**
	 * Total request count per time interval for the given period window.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,value:int}>
	 */
	public function requests_over_time( string $period ): array {
		return TrafficAggregateQueries::as_value_series( TrafficAggregateQueries::totals_series( $period, array( 'requests' ) ), 'requests' );
	}

	/**
	 * Distinct IP count per time interval for the given period window.
	 *
	 * On 12h/24h this draws on the hourly grid rather than the report's 20/30-minute
	 * step, so the series steps rather than slides: distinct counts can be neither
	 * split nor interpolated, and a minute-resolution visitor table reaching back a
	 * day would cost ~230 000 rows. Every grid point inside an hour carries that
	 * hour's count — see
	 * {@see \Durabl\Plugin\Tools\Analytics\AnalyticsTier::visitors_grid_is_coarser()}.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,value:int}>
	 */
	public function unique_users_over_time( string $period ): array {
		return TrafficAggregateQueries::visitor_series( $period );
	}

	/**
	 * Distinct visitors over the whole window and over the one before it; the
	 * previous count is null where no retained tier holds that window.
	 *
	 * @return array{total:int,prev_total:?int}
	 */
	public function unique_users_window( string $period ): array {
		return array(
			'total'      => TrafficAggregateQueries::visitor_window_count( $period ),
			'prev_total' => TrafficAggregateQueries::visitor_previous_window_count( $period ),
		);
	}

	/**
	 * Response bytes served (`bytes_out`) per time interval — the local source
	 * for the cache response-size / bandwidth report when the site is unbound.
	 * A cached/uncached split is a CDN concept with no local equivalent, so the
	 * caller reports the whole figure as uncached. Gap-filling left to the service.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,value:int}>
	 */
	public function bytes_out_over_time( string $period ): array {
		return TrafficAggregateQueries::as_value_series( TrafficAggregateQueries::totals_series( $period, array( 'bytes_out' ) ), 'bytes_out' );
	}

	/**
	 * Response bytes per time interval split by WAF risk bucket — the local source of the
	 * Bandwidth chart. The bands are the attack analytics' (clean = no anomaly score, then
	 * 1–4, 5–9, 10–14, 15+), and they sum to `bytes_out`. Gap-filling left to the service.
	 *
	 * Every scored request is in its band, whatever verdict it got, like the panel's read
	 * (not the `coraza_waf`-only scope of `attack_analytics()`, which counts requests).
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,clean:int,likely_clean:int,suspicious:int,likely_attack:int,confirmed_attack:int}>
	 */
	public function bytes_by_risk_over_time( string $period ): array {
		$columns = array_merge(
			array( 'bytes_out' ),
			array_map( array( TrafficMetrics::class, 'bytes_column' ), TrafficMetrics::score_columns() )
		);

		return array_map(
			static function ( array $row ): array {
				$likely_clean     = (int) $row['bytes_score_1_4'];
				$suspicious       = (int) $row['bytes_score_5_9'];
				$likely_attack    = (int) $row['bytes_score_10_14'];
				$confirmed_attack = (int) $row['bytes_score_15p'];

				return array(
					'period'           => $row['period'],
					// The remainder, as in attack_analytics(); the bands cannot exceed the total.
					'clean'            => max( 0, (int) $row['bytes_out'] - $likely_clean - $suspicious - $likely_attack - $confirmed_attack ),
					'likely_clean'     => $likely_clean,
					'suspicious'       => $suspicious,
					'likely_attack'    => $likely_attack,
					'confirmed_attack' => $confirmed_attack,
				);
			},
			TrafficAggregateQueries::totals_series( $period, $columns )
		);
	}

	// ── Metric over time ─────────────────────────────────────────────────────────

	/**
	 * Per-interval totals for every menu metric. Gap-filling left to the service.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,requests:int,data_transfer:int,page_views:int,visits:int,api_requests:int}>
	 */
	public function metric_over_time( string $period ): array {
		return array_map(
			static function ( array $row ): array {
				return array(
					'period'        => $row['period'],
					'requests'      => $row['requests'],
					'data_transfer' => $row['bytes_out'],
					'page_views'    => $row['page_views'],
					'visits'        => $row['visits'],
					'api_requests'  => $row['api_requests'],
				);
			},
			TrafficAggregateQueries::totals_series( $period, array_values( self::METRIC_COLUMN ) )
		);
	}

	/**
	 * Totals for every menu metric over the window immediately preceding the current
	 * one — used for the trend indicators on the metric menu.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array{requests:int,data_transfer:int,page_views:int,visits:int,api_requests:int}
	 */
	public function metric_totals_previous( string $period ): array {
		$totals = TrafficAggregateQueries::totals_window( $period, array_values( self::METRIC_COLUMN ), true );

		return array(
			'requests'      => $totals['requests'] ?? 0,
			'data_transfer' => $totals['bytes_out'] ?? 0,
			'page_views'    => $totals['page_views'] ?? 0,
			'visits'        => $totals['visits'] ?? 0,
			'api_requests'  => $totals['api_requests'] ?? 0,
		);
	}

	// ── Source over time / totals ─────────────────────────────────────────────────

	/**
	 * Per-interval series for the top-N labels of a single source, measured by the
	 * given metric.
	 *
	 * Two-step by necessity: rank over the whole window first, then fetch only those
	 * labels' series. Ranking per bucket would drag a label that appears in one bucket
	 * and nowhere else onto the chart as a near-empty line.
	 *
	 * @param string $source One of supported_sources().
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @param string $metric One of supported_metrics().
	 * @param int    $top    Number of top labels to include.
	 * @return array<int,array{period:string,label:string,value:int}>
	 */
	public function source_over_time( string $source, string $period, string $metric, int $top = 5 ): array {
		$dimension = self::SOURCE_DIMENSION[ $source ] ?? null;
		if ( null === $dimension || ! isset( self::METRIC_COLUMN[ $metric ] ) ) {
			return array();
		}

		$column        = self::metric_column( $metric );
		$unknown_empty = in_array( $source, self::SOURCES_UNKNOWN_EMPTY, true );

		$labels = array_column(
			TrafficAggregateQueries::dimension_totals( $period, $dimension, array( $column ), max( 1, $top ), $unknown_empty ),
			'label'
		);

		if ( in_array( $source, self::SOURCES_UNRESOLVED_ZERO, true ) ) {
			$labels = array_values(
				array_filter(
					$labels,
					static function ( string $label ): bool {
						return '0' !== $label;
					}
				)
			);
		}

		if ( empty( $labels ) ) {
			return array();
		}

		return array_map(
			static function ( array $row ) use ( $unknown_empty, $column ): array {
				return array(
					'period' => $row['period'],
					'label'  => ( $unknown_empty && '' === $row['label'] ) ? 'Unknown' : $row['label'],
					'value'  => $row[ $column ],
				);
			},
			TrafficAggregateQueries::dimension_series( $period, $dimension, array( $column ), $labels, $unknown_empty )
		);
	}

	/**
	 * Top-N label totals for a single source measured by the given metric — the
	 * breakdown bar data (no time series).
	 *
	 * @param string $source One of supported_sources().
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @param string $metric One of supported_metrics().
	 * @param int    $top    Number of top labels to include.
	 * @return array<int,array{label:string,total:int}>
	 */
	public function source_totals( string $source, string $period, string $metric, int $top = 5 ): array {
		$dimension = self::SOURCE_DIMENSION[ $source ] ?? null;
		if ( null === $dimension || ! isset( self::METRIC_COLUMN[ $metric ] ) ) {
			return array();
		}

		$unknown_empty = in_array( $source, self::SOURCES_UNKNOWN_EMPTY, true );
		$column        = self::metric_column( $metric );

		$rows = array_map(
			static function ( array $row ) use ( $column ): array {
				return array(
					'label' => $row['label'],
					'total' => $row[ $column ],
				);
			},
			TrafficAggregateQueries::dimension_totals( $period, $dimension, array( $column ), max( 1, $top ), $unknown_empty )
		);

		if ( in_array( $source, self::SOURCES_UNRESOLVED_ZERO, true ) ) {
			$rows = array_values(
				array_filter(
					$rows,
					static function ( array $row ): bool {
						return '0' !== $row['label'];
					}
				)
			);
		}

		if ( ! $unknown_empty ) {
			return $rows;
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'label' => '' === $row['label'] ? 'Unknown' : $row['label'],
					'total' => $row['total'],
				);
			},
			$rows
		);
	}

	/** Aggregate counter column behind an API metric key, defaulting to `requests`. */
	private static function metric_column( string $metric ): string {
		return self::METRIC_COLUMN[ $metric ] ?? self::METRIC_COLUMN['requests'];
	}

	// ── Real-time online ─────────────────────────────────────────────────────────

	/**
	 * Count of distinct visitor IPs seen within the last $window_seconds.
	 *
	 * `idx_created_blog_ip` holds all three columns in the order the predicate needs them,
	 * so the owner filter costs nothing here: the read stays index-only, which is the whole
	 * budget a polled endpoint has. That holds for either reach — `created_at` leads the key,
	 * so the owner is a filter over an index-only scan whether it is this blog's id or every
	 * blog's ({@see BlogScope::report_where()}), and the widget matches the reports around it
	 * instead of showing the network admin one site's live traffic.
	 */
	public function online_unique_ips( int $window_seconds ): int {
		global $wpdb;

		$table     = RequestLogsRepository::table();
		$start_sql = TimeSeriesHelper::utc_literal( time() - max( 1, $window_seconds ) );

		$sql = Sql::prepare(
			'SELECT COUNT(DISTINCT `ip`) FROM %i'
			. ' WHERE ' . BlogScope::report_where() . ' AND `created_at` >= ' . $start_sql . " AND `ip` != ''",
			$table
		);

		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * Top requested paths within the last $window_seconds.
	 *
	 * Same shape as {@see self::online_unique_ips()}, over `idx_created_blog_path`.
	 *
	 * @return array<int,array{label:string,total:int}>
	 */
	public function online_top_paths( int $window_seconds, int $top = 5 ): array {
		global $wpdb;

		$table     = RequestLogsRepository::table();
		$start_sql = TimeSeriesHelper::utc_literal( time() - max( 1, $window_seconds ) );
		$top       = max( 1, $top );

		$sql = Sql::prepare(
			'SELECT `path` AS label, COUNT(*) AS total FROM %i'
			. ' WHERE ' . BlogScope::report_where() . ' AND `created_at` >= ' . $start_sql . " AND `path` != ''"
			. ' GROUP BY `path` ORDER BY total DESC LIMIT %d',
			$table,
			$top
		);

		return array_map(
			static function ( array $row ): array {
				return array(
					'label' => (string) $row['label'],
					'total' => (int) $row['total'],
				);
			},
			$wpdb->get_results( $sql, ARRAY_A ) ?? array()
		);
	}

	/**
	 * Request count per fixed-width bucket over the window, gap-filled.
	 *
	 * Requests, not distinct visitors: the panel's own per-minute series is a plain
	 * `count(*)` ({@see \Durabl\Plugin\Service\TrafficAnalyticsService::online()}),
	 * and the widget must read the same in both modes.
	 *
	 * Emits every bucket from -(N-1) intervals to the current one inclusive
	 * (N = floor(window_seconds / bucket_seconds)), so the series length is constant —
	 * an interval with no requests comes back as 0 rather than being omitted. Buckets
	 * snap to the grid (minute boundaries for a 60 s bucket), oldest → newest.
	 *
	 * @return array<int,array{period:string,value:int}>
	 */
	public function online_request_timeline( int $window_seconds, int $bucket_seconds ): array {
		$bucket  = max( 1, $bucket_seconds );
		$count   = max( 1, (int) floor( max( 1, $window_seconds ) / $bucket ) );
		$current = (int) ( floor( time() / $bucket ) * $bucket );
		$start   = $current - ( $count - 1 ) * $bucket;

		$counts = $this->raw_online_request_buckets( $start, $bucket );

		// Emit every interval in the window in order, zero-filling the gaps.
		$timeline = array();
		for ( $ts = $start; $ts <= $current; $ts += $bucket ) {
			$timeline[] = array(
				'period' => gmdate( 'Y-m-d\TH:i:s\Z', $ts ),
				'value'  => (int) ( $counts[ $ts ] ?? 0 ),
			);
		}

		return $timeline;
	}

	/**
	 * Requests per bucket straight from the raw log, from $from_ts onwards.
	 *
	 * Index-only on `idx_created_blog_ip` (Migration0003) — it reads no column beyond the
	 * two the predicate names, both of which lead that key. Selecting a column not in the
	 * index would turn the range scan into a per-row clustered lookup on a polled endpoint.
	 *
	 * @return array<int,int> bucket-start timestamp => requests, gaps omitted.
	 */
	private function raw_online_request_buckets( int $from_ts, int $bucket ): array {
		global $wpdb;

		$sql = Sql::prepare(
			'SELECT FLOOR(' . TimeSeriesHelper::epoch_sql( '`created_at`' ) . ' / %d) * %d AS period, COUNT(*) AS value FROM %i'
			. ' WHERE ' . BlogScope::report_where()
			. ' AND `created_at` >= ' . TimeSeriesHelper::utc_literal( $from_ts )
			. ' GROUP BY period',
			$bucket,
			$bucket,
			RequestLogsRepository::table()
		);

		$counts = array();
		foreach ( $wpdb->get_results( $sql, ARRAY_A ) ?? array() as $row ) {
			$counts[ (int) $row['period'] ] = (int) $row['value'];
		}

		return $counts;
	}

	/**
	 * SSL/TLS protocol distribution over the window. Plain-HTTP rows (ssl_protocol = '')
	 * are excluded — this powers the "SSL-Encrypted Traffic" breakdown, which only counts
	 * TLS-secured requests.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{ssl_protocol:string,total:int}>
	 */
	public function tls_protocol_distribution( string $period ): array {
		return array_map(
			static function ( array $row ): array {
				return array(
					'ssl_protocol' => $row['label'],
					'total'        => $row['requests'],
				);
			},
			TrafficAggregateQueries::dimension_totals( $period, TrafficDimensions::DIM_SSL_PROTOCOL, array( 'requests' ) )
		);
	}

	/**
	 * Owner names for the given ASNs, read from the raw request log.
	 *
	 * The aggregates store only a dimension label — the bare AS number — so the owner
	 * comes from the `asn_organization` column of the rows behind it, bounded to the
	 * report window: `request_logs` carries no index on `asn`/`asn_organization`
	 * (Migration0003 — every read here filters `created_at` first, same as every other
	 * raw read in this class), so an unscoped scan would walk the whole table once the
	 * row cap is raised. An ASN whose rows have already aged out of the window (or the
	 * log's retention, whichever is shorter) simply gets no entry, and the report shows
	 * the number alone.
	 *
	 * @param string[] $asns   AS numbers as stored in the dimension label.
	 * @param string   $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,string> AS number => organization.
	 */
	public function asn_organizations( array $asns, string $period ): array {
		global $wpdb;

		$numbers = array_values(
			array_filter(
				array_map( 'intval', $asns ),
				static function ( int $id ): bool {
					return 0 !== $id;
				}
			)
		);
		if ( empty( $numbers ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $numbers ), '%d' ) );

		// MAX() rather than ANY_VALUE(): the latter is MySQL-only, and one ASN can carry
		// more than one spelling once the DB-IP snapshot behind it is refreshed.
		$sql = Sql::prepare(
			'SELECT `asn`, MAX(`asn_organization`) AS organization FROM %i'
			. ' WHERE ' . BlogScope::report_where()
			. ' AND `created_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. " AND `asn_organization` != '' AND `asn` IN (" . $placeholders . ')'
			. ' GROUP BY `asn`',
			array_merge( array( RequestLogsRepository::table() ), $numbers )
		);

		$organizations = array();
		foreach ( $wpdb->get_results( $sql, ARRAY_A ) ?? array() as $row ) {
			$organizations[ (string) (int) $row['asn'] ] = (string) $row['organization'];
		}

		return $organizations;
	}
}
