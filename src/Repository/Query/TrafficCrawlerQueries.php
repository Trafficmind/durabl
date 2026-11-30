<?php
namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Repository\TrafficAggregatesRepository;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\Tools\Analytics\CrawlerDimensions;
use Durabl\Plugin\Tools\Analytics\CrawlerMetrics;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Reporting reads over `traffic_crawlers` — every Crawl Control figure computed
 * locally, reached through {@see \Durabl\Plugin\Repository\CrawlAnalyticsRepository}.
 * `request_logs` is not a source for this page: it holds minutes of history, and
 * `GROUP BY path` over a million rows filtered by crawler took ~68 s before this
 * table existed.
 *
 * Four rules that bite (invariants in Tools/Analytics/CLAUDE.md):
 * 1. **Always filter by `blog_id`, `resolution` and `dimension`** — one table holds every
 *    blog of the network, all three tiers and all five breakdowns, so dropping any of the
 *    three multiplies every figure. All three live in {@see self::from_where()}, which every
 *    statement here is built from. The owner predicate is
 *    {@see BlogScope::report_where()}: this blog's rows, and every blog's when the Network
 *    Admin's own Crawl Control screen is the caller. The two reaches do not cost the same —
 *    `blog_id` is inside the primary key ahead of `bucket_started_at` and `crawler_code`, so
 *    `blog_id > 0` demotes both to filters and the read scans the tier's whole retention
 *    across every blog. Same trade-off, same reason it is left standing, as
 *    {@see TrafficAggregateQueries} sets out in full.
 * 2. **The crawler set is a predicate, not a breakdown.** `crawler_code` is a column,
 *    so `IN (…)` is exact — the cross-filter `traffic_dimensions` cannot express, and
 *    the reason this table exists.
 * 3. **`__other__` is excluded from label reads** — un-broken-down figures come from
 *    `__all__` rows, never from summing paths.
 * 4. **`status_class` is meaningful on `path` rows only.** Everything else stores
 *    {@see CrawlerDimensions::STATUS_CLASS_ALL} and must be read without the predicate.
 *
 * **Never `GROUP BY` a SELECT alias here.** This table has physical `label`,
 * `requests` and `bytes_out` columns and both engines resolve GROUP BY names against
 * columns before aliases; `crawler_code AS label … GROUP BY label` shipped once and
 * read ~6× high. Group and order by the physical column or the aggregate expression.
 */
class TrafficCrawlerQueries {

	/** Zero-filled shape of {@see self::request_totals()}. */
	private const EMPTY_TOTALS = array(
		'total'        => 0,
		'success'      => 0,
		'blocked'      => 0,
		'prev_total'   => 0,
		'prev_success' => 0,
		'prev_blocked' => 0,
	);

	/**
	 * Current and previous-window request totals across the crawler set.
	 *
	 * Reads `__all__` rows, never a sum over the `path` breakdown: paths are top-K
	 * truncated, so only the un-broken-down rows carry an exact total.
	 *
	 * @param string[] $codes Resolved crawler codes; empty yields zeros.
	 * @return array{total:int,success:int,blocked:int,prev_total:int,prev_success:int,prev_blocked:int}
	 */
	public static function request_totals( string $period, array $codes ): array {
		global $wpdb;

		if ( empty( $codes ) ) {
			return self::EMPTY_TOTALS;
		}

		$start_sql = TimeSeriesHelper::start_sql( $period );

		$row = $wpdb->get_row(
			Sql::prepare(
				'SELECT '
				. self::window_sum( 'requests', $start_sql, false ) . ' AS `total`, '
				. self::window_sum( 'success_requests', $start_sql, false ) . ' AS `success`, '
				. self::window_sum( 'blocked_requests', $start_sql, false ) . ' AS `blocked`, '
				. self::window_sum( 'requests', $start_sql, true ) . ' AS `prev_total`, '
				. self::window_sum( 'success_requests', $start_sql, true ) . ' AS `prev_success`, '
				. self::window_sum( 'blocked_requests', $start_sql, true ) . ' AS `prev_blocked`'
				. self::from_where( $codes )
				. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::previous_start_sql( $period ),
				...self::base_args( $period, CrawlerDimensions::DIM_ALL, $codes )
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return self::EMPTY_TOTALS;
		}

		return array(
			'total'        => (int) ( $row['total'] ?? 0 ),
			'success'      => (int) ( $row['success'] ?? 0 ),
			'blocked'      => (int) ( $row['blocked'] ?? 0 ),
			'prev_total'   => (int) ( $row['prev_total'] ?? 0 ),
			'prev_success' => (int) ( $row['prev_success'] ?? 0 ),
			'prev_blocked' => (int) ( $row['prev_blocked'] ?? 0 ),
		);
	}

	/**
	 * Current-window total/success/blocked series across the crawler set.
	 *
	 * @param string[] $codes
	 * @return array<int,array{period:string,total_request:int,success_requests:int,blocked_requests:int}>
	 */
	public static function requests_series( string $period, array $codes ): array {
		if ( empty( $codes ) ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT ' . TimeSeriesHelper::period_sql( 'bucket_started_at', $period ) . ' AS `period`,'
			. ' COALESCE(SUM(`requests`), 0) AS `total_request`,'
			. ' COALESCE(SUM(`success_requests`), 0) AS `success_requests`,'
			. ' COALESCE(SUM(`blocked_requests`), 0) AS `blocked_requests`'
			. self::from_where( $codes )
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' GROUP BY `period` ORDER BY `period` ASC',
			...self::base_args( $period, CrawlerDimensions::DIM_ALL, $codes )
		);

		$rows = array();
		foreach ( self::results( $sql ) as $row ) {
			$rows[] = array(
				'period'           => TimeSeriesHelper::format_period( (string) $row['period'], $period ),
				'total_request'    => (int) $row['total_request'],
				'success_requests' => (int) $row['success_requests'],
				'blocked_requests' => (int) $row['blocked_requests'],
			);
		}

		return $rows;
	}

	/**
	 * Current totals/success and previous success grouped by crawler code.
	 *
	 * @param string[] $codes
	 * @return array<int,array{code:string,total_requests:int,success:int,prev_success:int}>
	 */
	public static function company_rows( string $period, array $codes ): array {
		if ( empty( $codes ) ) {
			return array();
		}

		$start_sql = TimeSeriesHelper::start_sql( $period );

		$sql = Sql::prepare(
			'SELECT `crawler_code` AS `code`, '
			. self::window_sum( 'requests', $start_sql, false ) . ' AS `total_requests`, '
			. self::window_sum( 'success_requests', $start_sql, false ) . ' AS `success`, '
			. self::window_sum( 'success_requests', $start_sql, true ) . ' AS `prev_success`'
			. self::from_where( $codes )
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::previous_start_sql( $period )
			. ' GROUP BY `crawler_code`',
			...self::base_args( $period, CrawlerDimensions::DIM_ALL, $codes )
		);

		$rows = array();
		foreach ( self::results( $sql ) as $row ) {
			$rows[] = array(
				'code'           => (string) $row['code'],
				'total_requests' => (int) $row['total_requests'],
				'success'        => (int) $row['success'],
				'prev_success'   => (int) $row['prev_success'],
			);
		}

		return $rows;
	}

	/**
	 * Window total of one counter per crawler code — the Crawlers tab's table cells.
	 *
	 * $metric is whitelisted by {@see CrawlerMetrics::is_metric()} before it reaches the
	 * SELECT; an unknown name yields an empty result and never a query.
	 *
	 * @param string[] $codes
	 * @return array<string,int> crawler code => value.
	 */
	public static function totals_by_code( string $period, array $codes, string $metric ): array {
		if ( empty( $codes ) || ! CrawlerMetrics::is_metric( $metric ) ) {
			return array();
		}

		// $metric is bound with %i in both positions: the SELECT and the HAVING.
		$sql = Sql::prepare(
			'SELECT `crawler_code` AS `code`, COALESCE(SUM(%i), 0) AS `value`'
			. self::from_where( $codes )
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' GROUP BY `crawler_code` HAVING COALESCE(SUM(%i), 0) > 0',
			...array_merge( array( $metric ), self::base_args( $period, CrawlerDimensions::DIM_ALL, $codes ), array( $metric ) )
		);

		$out = array();
		foreach ( self::results( $sql ) as $row ) {
			$out[ (string) $row['code'] ] = (int) $row['value'];
		}

		return $out;
	}

	/**
	 * Per-crawler request series, allowed plus blocked — the sparkline beside each
	 * Crawlers-tab row. Both counts, as the panel's `requests_history` has them, so a
	 * crawler that is blocked outright still draws its traffic.
	 *
	 * @param string[] $codes
	 * @return array<string,array<int,array{period:string,value:int}>> crawler code => series.
	 */
	public static function series_by_code( string $period, array $codes ): array {
		if ( empty( $codes ) ) {
			return array();
		}

		$sum = 'COALESCE(SUM(`success_requests` + `blocked_requests`), 0)';

		$sql = Sql::prepare(
			'SELECT `crawler_code` AS `code`, ' . TimeSeriesHelper::period_sql( 'bucket_started_at', $period ) . ' AS `period`, '
			. $sum . ' AS `value`'
			. self::from_where( $codes )
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' GROUP BY `crawler_code`, `period` HAVING ' . $sum . ' > 0'
			. ' ORDER BY `period` ASC',
			...self::base_args( $period, CrawlerDimensions::DIM_ALL, $codes )
		);

		$out = array();
		foreach ( self::results( $sql ) as $row ) {
			$out[ (string) $row['code'] ][] = array(
				'period' => TimeSeriesHelper::format_period( (string) $row['period'], $period ),
				'value'  => (int) $row['value'],
			);
		}

		return $out;
	}

	/**
	 * Most common response status across all crawler traffic, allowed and blocked.
	 *
	 * Deliberately unscoped: filtering to allowed traffic would collapse the headline to
	 * 200 and hide the 4xx/5xx the stat exists to surface, which is why the unclassed `0`
	 * label is kept too. Ties break on the *numeric* code, so "10" cannot sort before
	 * "2" the way a varchar comparison would.
	 *
	 * @param string[] $codes
	 * @return array{code:int,requests:int}|null
	 */
	public static function top_status( string $period, array $codes ): ?array {
		global $wpdb;

		if ( empty( $codes ) ) {
			return null;
		}

		$sum = 'COALESCE(SUM(`requests`), 0)';

		$row = $wpdb->get_row(
			Sql::prepare(
				'SELECT `label`, ' . $sum . ' AS `requests`'
				. self::from_where( $codes )
				. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
				. ' GROUP BY `label` HAVING ' . $sum . ' > 0'
				. ' ORDER BY ' . $sum . ' DESC, CAST(`label` AS UNSIGNED) ASC LIMIT 1',
				...self::base_args( $period, CrawlerDimensions::DIM_STATUS, $codes )
			),
			ARRAY_A
		);

		return is_array( $row ) ? array(
			'code'     => (int) $row['label'],
			'requests' => (int) $row['requests'],
		) : null;
	}

	/**
	 * Top response-status-class series across all crawler traffic.
	 *
	 * The table stores exact codes, so the 2xx/3xx/… grouping happens here in PHP: a SQL
	 * `FLOOR(label / 100)` would lean on an implicit varchar→int cast that MySQL and
	 * MariaDB handle differently on a malformed label, and a window's label set is only
	 * a handful of rows. The unclassed `0` label is dropped (raw twin: `> 0`).
	 *
	 * @param string[] $codes
	 * @return array<int,array{label:string,total:int,stats:array<int,array{period:string,value:int}>}>
	 */
	public static function status_series( string $period, array $codes, int $limit ): array {
		if ( empty( $codes ) ) {
			return array();
		}

		$sum = 'COALESCE(SUM(`requests`), 0)';

		$sql = Sql::prepare(
			'SELECT ' . TimeSeriesHelper::period_sql( 'bucket_started_at', $period ) . ' AS `period`, `label`, ' . $sum . ' AS `value`'
			. self::from_where( $codes )
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' GROUP BY `period`, `label` HAVING ' . $sum . ' > 0'
			. ' ORDER BY `period` ASC',
			...self::base_args( $period, CrawlerDimensions::DIM_STATUS, $codes )
		);

		return self::rank_series(
			$sql,
			$period,
			max( 1, $limit ),
			static function ( string $label ): string {
				return CrawlerDimensions::status_class_label(
					CrawlerDimensions::status_class_of( (int) $label )
				);
			}
		);
	}

	/**
	 * Allowed crawler traffic over time, faceted by a breakdown source.
	 *
	 * Scoped to allowed traffic via the `success_*` counters, which is why the bytes
	 * variant needs `success_bytes_out` — the raw twin applied `system_type = 'proxy'`
	 * to both the count and the byte sum.
	 *
	 * `crawler_code` as a source is not a stored dimension: the crawler axis is a column,
	 * so that facet is a `GROUP BY crawler_code` over the `__all__` rows. The projection
	 * is aliased `facet`, never `label` — see the class docblock.
	 *
	 * @param string[] $codes
	 * @return array<int,array{label:string,total:int,stats:array<int,array{period:string,value:int}>}>
	 */
	public static function traffic_over_time( string $period, array $codes, string $source, string $metric_type, int $limit ): array {
		$dimension = CrawlerDimensions::source_dimension( $source );
		if ( empty( $codes ) || null === $dimension ) {
			return array();
		}

		$metric = 'bytes' === $metric_type ? 'success_bytes_out' : 'success_requests';
		$sum    = 'COALESCE(SUM(`' . $metric . '`), 0)';
		$facet  = CrawlerDimensions::DIM_ALL === $dimension ? 'crawler_code' : 'label';

		$sql = Sql::prepare(
			'SELECT ' . TimeSeriesHelper::period_sql( 'bucket_started_at', $period ) . ' AS `period`,'
			. ' `' . $facet . '` AS `facet`, ' . $sum . ' AS `value`'
			. self::from_where( $codes )
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' AND `' . $facet . '` <> %s AND `' . $facet . '` <> %s'
			. ' GROUP BY `period`, `' . $facet . '` HAVING ' . $sum . ' > 0'
			. ' ORDER BY `period` ASC',
			...array_merge(
				self::base_args( $period, $dimension, $codes ),
				array( '', CrawlerDimensions::LABEL_OTHER )
			)
		);

		return self::rank_series( $sql, $period, max( 1, $limit ), null, 'facet' );
	}

	/**
	 * Paginated crawled-path aggregates.
	 *
	 * `totalCount` is the distinct label count, which under top-K truncation is a lower
	 * bound, not the number of distinct paths crawled: the tail is not lost (its traffic
	 * sits in the excluded `__other__` row) but the pager counts pages of *named* paths.
	 * Window totals are unaffected — they come from the `__all__` rows.
	 *
	 * @param string[] $codes
	 * @param int      $status UI status filter (0 / 200 / 300 / 400 / 500).
	 * @return array{data:array<int,array<string,mixed>>,totalCount:int}
	 */
	public static function paths( string $period, array $codes, int $status, int $start, int $end ): array {
		global $wpdb;

		$read = self::path_read( $period, $codes, $status );
		if ( null === $read ) {
			return array(
				'data'       => array(),
				'totalCount' => 0,
			);
		}

		$total = (int) $wpdb->get_var(
			Sql::prepare( 'SELECT COUNT(DISTINCT `label`)' . $read['from_where'], ...$read['args'] )
		);

		$sql = Sql::prepare(
			$read['select'] . ' LIMIT %d OFFSET %d',
			...array_merge( $read['args'], array( max( 0, $end - $start ), max( 0, $start ) ) )
		);

		return array(
			'data'       => self::shape_paths( $sql ),
			'totalCount' => $total,
		);
	}

	/**
	 * Every crawled-path aggregate in the window, for the PHP path-pattern
	 * normalisation the service does on top.
	 *
	 * @param string[] $codes
	 * @return array<int,array<string,mixed>>
	 */
	public static function path_rows( string $period, array $codes, int $status ): array {
		$read = self::path_read( $period, $codes, $status );
		if ( null === $read ) {
			return array();
		}

		return self::shape_paths( Sql::prepare( $read['select'], ...$read['args'] ) );
	}

	// ── Internals ─────────────────────────────────────────────────────────────────

	/**
	 * The shared FROM/WHERE tail: the table, the owner, the tier, the breakdown and the
	 * crawler predicate. Bound values come from {@see self::base_args()} in the same order.
	 *
	 * Every statement in this class is assembled from here, which is the point: the table is
	 * shared by the whole network, and a reader that could name it without the owner
	 * predicate would report the network's crawler traffic as this blog's — or, from the
	 * network admin's screen, one blog's as the network's, which is the same mistake read
	 * the other way ({@see BlogScope::report_where()}). The predicate carries no bound value,
	 * so it changes no caller's placeholder count — but it does change what the key can do:
	 * see rule 1 above for what the widened reach costs.
	 *
	 * @param string[] $codes
	 *
	 * @phpstan-return literal-string
	 */
	private static function from_where( array $codes ): string {
		return ' FROM %i WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s AND `dimension` = %s'
			. ' AND `crawler_code` IN (' . self::placeholders( $codes ) . ')';
	}

	/**
	 * Bound arguments for {@see self::from_where()}: table, resolution, dimension, codes.
	 *
	 * @param string[] $codes
	 * @return array<int,string>
	 */
	private static function base_args( string $period, string $dimension, array $codes ): array {
		return array_merge(
			array(
				TrafficAggregatesRepository::table_crawlers(),
				AnalyticsTier::crawlers_resolution( $period ),
				$dimension,
			),
			array_values( array_map( 'strval', $codes ) )
		);
	}

	/**
	 * Select and bound args shared by the two path reads, or null when there is nothing
	 * to read. The status predicate is dropped rather than guessed when the filter is
	 * "All", because only `path` rows carry a real `status_class`.
	 *
	 * @param string[] $codes
	 * @return array{select:string,from_where:string,args:array<int,mixed>}|null
	 * @phpstan-return array{select:literal-string,from_where:literal-string,args:array<int,mixed>}|null
	 */
	private static function path_read( string $period, array $codes, int $status ): ?array {
		if ( empty( $codes ) ) {
			return null;
		}

		$class   = CrawlerDimensions::status_class_of( $status );
		$classed = CrawlerDimensions::STATUS_CLASS_ALL !== $class;

		$from_where = self::from_where( $codes )
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' AND `label` <> %s' . ( $classed ? ' AND `status_class` = %d' : '' );

		$args = array_merge(
			self::base_args( $period, CrawlerDimensions::DIM_PATH, $codes ),
			array( CrawlerDimensions::LABEL_OTHER ),
			$classed ? array( $class ) : array()
		);

		return array(
			// Matches the raw twin's wire shape; `referral_traffic` has no local source.
			'select'     => 'SELECT `label`, MAX(`host`) AS `host`, MAX(`request_type`) AS `content_type`,'
				. ' COALESCE(SUM(`bytes_out`), 0) AS `bytes_sent`, 0 AS `referral_traffic`,'
				. ' COALESCE(SUM(`success_requests`), 0) AS `success_requests`' . $from_where
				. ' GROUP BY `label` ORDER BY COALESCE(SUM(`success_requests`), 0) DESC, `label` ASC',
			'from_where' => $from_where,
			'args'       => $args,
		);
	}

	/**
	 * `SUM(CASE WHEN <in window> THEN col ELSE 0 END)` for the current or the previous
	 * window. One scan over the two-window range serves both halves of every trend,
	 * exactly as the raw twin does — which is also why the crawler `h1` tier is
	 * retained for twice the longest report window.
	 *
	 * @param string $column    A whitelisted counter column.
	 * @param string $start_sql The window-start SQL expression.
	 * @param bool   $previous  Sum the window before the current one instead.
	 *
	 * @phpstan-param literal-string $column
	 * @phpstan-param literal-string $start_sql
	 * @phpstan-return literal-string
	 */
	private static function window_sum( string $column, string $start_sql, bool $previous ): string {
		if ( ! CrawlerMetrics::is_metric( $column ) ) {
			return '0';
		}

		$condition = $previous
			? '`bucket_started_at` < ' . $start_sql
			: '`bucket_started_at` >= ' . $start_sql;

		return 'COALESCE(SUM(CASE WHEN ' . $condition . ' THEN `' . $column . '` ELSE 0 END), 0)';
	}

	/**
	 * Accumulate a `{period, <facet>, value}` result set per label and project the top
	 * $limit onto the `{label, total, stats}` facet shape the crawl reports return.
	 *
	 * Ties break on the label, so a paged list is stable where a plain
	 * `ORDER BY total DESC` left equal totals in engine order.
	 *
	 * @param string|null                  $sql    Prepared statement; null when preparing it failed.
	 * @param callable(string):string|null $relabel Maps the raw facet onto its display
	 *                                              label; '' drops the row.
	 * @return array<int,array{label:string,total:int,stats:array<int,array{period:string,value:int}>}>
	 */
	private static function rank_series( ?string $sql, string $period, int $limit, ?callable $relabel = null, string $column = 'label' ): array {
		$totals = array();
		$series = array();

		foreach ( self::results( $sql ) as $row ) {
			$label = (string) $row[ $column ];
			if ( null !== $relabel ) {
				$label = $relabel( $label );
				if ( '' === $label ) {
					continue;
				}
			}

			$iso                      = TimeSeriesHelper::format_period( (string) $row['period'], $period );
			$totals[ $label ]         = ( $totals[ $label ] ?? 0 ) + (int) $row['value'];
			$series[ $label ][ $iso ] = ( $series[ $label ][ $iso ] ?? 0 ) + (int) $row['value'];
		}

		$labels = array_keys( $totals );
		usort(
			$labels,
			static function ( string $a, string $b ) use ( $totals ): int {
				$diff = $totals[ $b ] <=> $totals[ $a ];
				return 0 !== $diff ? $diff : strcmp( $a, $b );
			}
		);

		$facets = array();
		foreach ( array_slice( $labels, 0, $limit ) as $label ) {
			$stats = array();
			foreach ( $series[ $label ] as $iso => $value ) {
				$stats[] = array(
					'period' => $iso,
					'value'  => $value,
				);
			}

			$facets[] = array(
				'label' => $label,
				'total' => $totals[ $label ],
				'stats' => $stats,
			);
		}

		return $facets;
	}

	/**
	 * Run a path read and cast its rows to the wire shape
	 * {@see \Durabl\Plugin\Repository\RequestLogsRepository} returns.
	 *
	 * @param string|null $sql Prepared statement; null when preparing it failed.
	 * @return array<int,array<string,mixed>>
	 */
	private static function shape_paths( ?string $sql ): array {
		return array_map(
			static function ( array $row ): array {
				return array(
					'path'             => (string) $row['label'],
					'host'             => (string) $row['host'],
					'content_type'     => (string) $row['content_type'],
					'bytes_sent'       => (int) $row['bytes_sent'],
					'referral_traffic' => (int) $row['referral_traffic'],
					'success_requests' => (int) $row['success_requests'],
				);
			},
			self::results( $sql )
		);
	}

	/**
	 * Placeholder list for a bound value set.
	 *
	 * @param array<mixed> $values
	 *
	 * @phpstan-return literal-string
	 */
	private static function placeholders( array $values ): string {
		return implode( ', ', array_fill( 0, count( $values ), '%s' ) );
	}

	/**
	 * Fetch result rows for a prepared statement.
	 *
	 * @param string|null $sql Prepared statement; null when preparing it failed.
	 * @return array<int,array<string,mixed>>
	 */
	private static function results( ?string $sql ): array {
		global $wpdb;

		if ( null === $sql ) {
			return array();
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
