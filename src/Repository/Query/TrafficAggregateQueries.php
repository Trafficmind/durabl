<?php
namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Client\PanelScope;
use Durabl\Plugin\Repository\TrafficAggregatesRepository;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;
use Durabl\Plugin\Tools\Analytics\TrafficMetrics;
use Durabl\Plugin\Tools\Analytics\VisitorSketch;
use Durabl\Plugin\Tools\Analytics\WindowComparison;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Every period-windowed report the plugin computes locally reads through here (or
 * through {@see TrafficCrawlerQueries} for Crawl Control). `request_logs` is not a
 * reporting source: it holds minutes of history at real traffic. What still reads it
 * is the live-traffic widget and the row listings — never a chart or a card.
 *
 * Grouping goes through {@see TimeSeriesHelper} against `bucket_started_at`, not
 * `created_at`, so a series lands on exactly the grid the service layer gap-fills; a
 * tier is only paired with a period whose step its bucket divides
 * ({@see AnalyticsTier::divides_step()}). Counting is `SUM(<column>)`, never
 * `COUNT(CASE WHEN …)` — the metric conditions were applied at write time.
 *
 * Three rules that bite (invariants in Tools/Analytics/CLAUDE.md):
 * 1. **Always filter by `resolution` and `blog_id`** — one table holds all four tiers and
 *    every blog of the network, so omitting either multiplies every figure: by the number
 *    of tiers holding the range, or by the traffic of the neighbouring sites. The owner
 *    predicate is {@see BlogScope::report_where()} and binds nothing. It is that method —
 *    never a bare `where()` — because who is asking decides the reach: a blog's screen reads
 *    its own rows, the Network Admin's reads every blog's, since a page that governs the whole
 *    network cannot report on one site of it. {@see self::totals_by_blog()} is the separate
 *    case: it spans the network *and* names the owner in its answer.
 *
 *    **The two reaches do not cost the same, and the primary key is why.** `blog_id` sits
 *    *inside* it (`resolution`, `blog_id`, `bucket_started_at` on the totals tier, the
 *    dimension ahead of it on the others), so a blog's own report is one contiguous range —
 *    the tier, the owner, then the window — while `blog_id > 0` is a *range* on the part
 *    before `bucket_started_at` and demotes the window to a filter: a Network Admin read
 *    scans that resolution's whole retention across every blog and keeps the rows in range.
 *    Correct either way and bounded by retention ({@see AnalyticsTier}), but it grows with the
 *    number of blogs instead of with the window, and worst where the two are furthest apart —
 *    a 24h report off `m1` scans eight days to show one, while `d1` retention is barely wider
 *    than the 30-day window it serves. No key leads with tier-and-time to fix that, and not by
 *    omission: every one of these tables is rewritten on each rollup pass, so a secondary
 *    index is paid on every upsert to spare a read only the network admin issues. Reach for
 *    one when a real network says the read is too slow, not before.
 * 2. **`__other__` is excluded from label reads by default** — the truncated tail
 *    usually outranks every real label. It is still data: window totals come from
 *    `traffic_totals`, never from summing labels.
 * 3. **Distinct visitors are not summable** — see {@see self::visitor_series()} /
 *    {@see self::visitor_window_count()}.
 */
class TrafficAggregateQueries {

	/** Sketch rows one read pulls at a time: a day of a blog is at most ~4 KB, a page ~800 KB. */
	private const SKETCH_PAGE = 200;

	/**
	 * The network's previous-window Users estimate, `{from, until, sketches, value}`
	 * ({@see self::visitors_from_sketches()}). A site transient: one per network.
	 */
	public const SKETCH_UNION_TRANSIENT = DURABL_PREFIX . 'visitor_sketch_union';

	// ── Totals ────────────────────────────────────────────────────────────────────

	/**
	 * Per-interval sums of the requested metric columns over the period window.
	 *
	 * $skip_zero decides whether an interval with traffic but a zero metric is a point.
	 * It changes no total — only which intervals the gap-filler reads as "no data"
	 * rather than "measured zero" — and must match the raw query it replaced: a
	 * `COUNT(CASE WHEN …)` emitted a zero row (false), a `WHERE` filter dropped the
	 * interval (true).
	 *
	 * @param string[] $metrics   Metric column names; unknown names are dropped.
	 * @param bool     $skip_zero Drop intervals where every requested metric is zero.
	 * @return array<int,array<string,mixed>> Each row: period (ISO 8601) + one key per metric.
	 */
	public static function totals_series( string $period, array $metrics, bool $skip_zero = false ): array {
		$metrics = self::valid_totals_metrics( $metrics );
		if ( empty( $metrics ) ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT ' . TimeSeriesHelper::period_sql( 'bucket_started_at', $period ) . ' AS `period`, ' . self::sum_list( $metrics )
			. ' FROM %i WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s'
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' GROUP BY `period`' . ( $skip_zero ? ' HAVING ' . self::nonzero_having( $metrics ) : '' )
			. ' ORDER BY `period` ASC',
			TrafficAggregatesRepository::table_totals(),
			AnalyticsTier::totals_resolution( $period )
		);

		$rows = array();
		foreach ( self::results( $sql ) as $row ) {
			$rows[] = array_merge(
				array( 'period' => TimeSeriesHelper::format_period( (string) $row['period'], $period ) ),
				self::pluck_metrics( $row, $metrics )
			);
		}

		return $rows;
	}

	/**
	 * Window-wide sums of the requested metric columns.
	 *
	 * @param string[] $metrics
	 * @param bool     $previous Sum the window immediately before this one instead
	 *                           (the trend comparison on the metric menu).
	 * @return array<string,int>
	 */
	public static function totals_window( string $period, array $metrics, bool $previous = false ): array {
		$metrics = self::valid_totals_metrics( $metrics );
		if ( empty( $metrics ) ) {
			return array();
		}

		$start_sql = TimeSeriesHelper::start_sql( $period );
		$range_sql = $previous
			? '`bucket_started_at` >= ' . TimeSeriesHelper::previous_start_sql( $period ) . ' AND `bucket_started_at` < ' . $start_sql
			: '`bucket_started_at` >= ' . $start_sql;

		return self::metric_row(
			Sql::prepare(
				'SELECT ' . self::sum_list( $metrics ) . ' FROM %i WHERE ' . BlogScope::report_where()
				. ' AND `resolution` = %s AND ' . $range_sql,
				TrafficAggregatesRepository::table_totals(),
				AnalyticsTier::totals_resolution( $period )
			),
			$metrics
		);
	}

	/**
	 * Window totals **per blog** — the one read here that spans the network *unconditionally*.
	 *
	 * Every other read takes {@see BlogScope::report_where()} and so spans the network only for a
	 * Network Admin screen; this one takes no owner predicate at either reach, because the owner
	 * is what it answers with.
	 *
	 * **The network is still a bound, and here it is the only one there is**
	 * ({@see BlogScope::network_where()}, empty on the installations that run one network). Every
	 * other read has a reach to fall back on; this one answers a site table, so on an
	 * installation sharing the tables between networks it would name the neighbour's sites and
	 * price their traffic — to a super administrator whose capability stops at their own network.
	 * That the route does not exist yet is not the protection: this method is what it will be
	 * built on.
	 *
	 * It answers the site table of a network dashboard: one `GROUP BY blog_id` over the
	 * totals tier instead of one query per blog, which on a large network is the difference
	 * between one range scan and hundreds. `blog_id` follows `resolution` in the primary
	 * key, so the scan is the same one a single blog's report walks.
	 *
	 * **Whatever exposes this must be network-only** — `Scope::requires( Scope::NETWORK )` in
	 * its `require_all()` list. A blog admin may read their own site's
	 * traffic, never their neighbours'. There is no such route yet: the network dashboard is
	 * its own ticket, and this method plus its test is what that ticket builds on.
	 *
	 * A deleted blog's rows are swept on `wp_uninitialize_site`
	 * ({@see \Durabl\Plugin\Lifecycle\SiteProvisioner::deprovision_site()}), but that
	 * sweep is best-effort by design — it must never block a site deletion, and it does
	 * not run at all when the plugin is not loaded for the deleting request. **Intersect
	 * the result with `get_sites()`**; do not treat its rows as a site list.
	 *
	 * On single-site it returns one row, for blog 1.
	 *
	 * `BlogScopeCoverageTest` cannot police this one — it reads the source for a mention of
	 * `BlogScope`, and the `GROUP BY` here is one. `TrafficReportScopeTest` is what pins the
	 * statement as network-wide, so a predicate appearing here fails a test rather than
	 * quietly narrowing a network report to one site.
	 *
	 * @param string[] $metrics Metric columns to sum; the first also orders the result.
	 * @return array<int,array<string,mixed>> Each row: blog_id + one key per metric.
	 */
	public static function totals_by_blog( string $period, array $metrics ): array {
		$metrics = self::valid_metrics( $metrics );
		if ( empty( $metrics ) ) {
			return array();
		}

		$bound = BlogScope::network_where();

		$sql = Sql::prepare(
			'SELECT ' . BlogScope::column() . ', ' . self::sum_list( $metrics )
			. ' FROM %i WHERE ' . ( '' === $bound ? '' : $bound . ' AND ' ) . '`resolution` = %s'
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' GROUP BY ' . BlogScope::column()
			. ' HAVING ' . self::nonzero_having( $metrics )
			. ' ORDER BY `' . $metrics[0] . '` DESC, ' . BlogScope::column() . ' ASC',
			TrafficAggregatesRepository::table_totals(),
			AnalyticsTier::totals_resolution( $period )
		);

		$rows = array();
		foreach ( self::results( $sql ) as $row ) {
			$rows[] = array_merge(
				array( BlogScope::COLUMN => (int) $row[ BlogScope::COLUMN ] ),
				self::pluck_metrics( $row, $metrics )
			);
		}

		return $rows;
	}

	// ── Dimensions ────────────────────────────────────────────────────────────────

	/**
	 * Top-N label totals for one dimension, ranked by the first requested metric.
	 *
	 * @param string[] $metrics     Metric columns to sum; the first also orders the result.
	 * @param int      $limit       Maximum rows; 0 = no limit.
	 * @param bool     $allow_empty Keep the empty-string label (meaningful for
	 *                              `ssl_protocol` / `x_requested_with`).
	 * @return array<int,array<string,mixed>> Each row: label + one key per metric.
	 */
	public static function dimension_totals( string $period, string $dimension, array $metrics, int $limit = 0, bool $allow_empty = false ): array {
		$read = self::label_read( $period, $dimension, $metrics, $allow_empty );
		if ( null === $read ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT `label`, ' . self::sum_list( $read['metrics'] ) . $read['from_where']
			. ' GROUP BY `label` HAVING ' . self::nonzero_having( $read['metrics'] )
			. ' ORDER BY `' . $read['metrics'][0] . '` DESC, `label` ASC',
			...$read['args']
		);

		if ( $limit > 0 ) {
			$sql .= Sql::prepare( ' LIMIT %d', $limit );
		}

		$rows = array();
		foreach ( self::results( $sql ) as $row ) {
			$rows[] = array_merge(
				array( 'label' => (string) $row['label'] ),
				self::pluck_metrics( $row, $read['metrics'] )
			);
		}

		return $rows;
	}

	/**
	 * Per-interval series for one dimension, optionally restricted to a label set.
	 *
	 * Passing $labels is the two-step top-N pattern: rank with
	 * {@see self::dimension_totals()}, then fetch the winners' series. Pass null for
	 * label spaces small enough to return whole (`system_type`, `response_status`) —
	 * the callers that regroup labels in PHP rely on it.
	 *
	 * @param string[]      $metrics Metric columns to sum.
	 * @param string[]|null $labels  Restrict to these labels; null = every label.
	 * @return array<int,array<string,mixed>> Each row: period, label + one key per metric.
	 */
	public static function dimension_series( string $period, string $dimension, array $metrics, ?array $labels = null, bool $allow_empty = false ): array {
		$read = self::label_read( $period, $dimension, $metrics, $allow_empty );
		if ( null === $read || ( is_array( $labels ) && empty( $labels ) ) ) {
			return array();
		}

		$filter = '';
		$args   = $read['args'];
		if ( is_array( $labels ) ) {
			$values = array_values( array_map( 'strval', $labels ) );
			$filter = ' AND `label` IN (' . self::placeholders( $values ) . ')';
			$args   = array_merge( $args, $values );
		}

		$sql = Sql::prepare(
			'SELECT ' . TimeSeriesHelper::period_sql( 'bucket_started_at', $period ) . ' AS `period`, `label`, '
			. self::sum_list( $read['metrics'] ) . $read['from_where'] . $filter
			. ' GROUP BY `period`, `label` HAVING ' . self::nonzero_having( $read['metrics'] )
			. ' ORDER BY `period` ASC, `label` ASC',
			...$args
		);

		$rows = array();
		foreach ( self::results( $sql ) as $row ) {
			$rows[] = array_merge(
				array(
					'period' => TimeSeriesHelper::format_period( (string) $row['period'], $period ),
					'label'  => (string) $row['label'],
				),
				self::pluck_metrics( $row, $read['metrics'] )
			);
		}

		return $rows;
	}

	/**
	 * Per-interval series for a single label of one dimension.
	 *
	 * @param string[] $metrics
	 * @return array<int,array<string,mixed>> Each row: period + one key per metric.
	 */
	public static function dimension_label_series( string $period, string $dimension, string $label, array $metrics ): array {
		return array_map(
			static function ( array $row ): array {
				unset( $row['label'] );
				return $row;
			},
			self::dimension_series( $period, $dimension, $metrics, array( $label ), true )
		);
	}

	/**
	 * Window totals for a single label of one dimension.
	 *
	 * @param string[] $metrics
	 * @return array<string,int>
	 */
	public static function dimension_label_totals( string $period, string $dimension, string $label, array $metrics ): array {
		$metrics = self::valid_metrics( $metrics );
		if ( empty( $metrics ) || ! self::is_dimension( $dimension ) ) {
			return array();
		}

		return self::metric_row(
			Sql::prepare(
				'SELECT ' . self::sum_list( $metrics )
				. ' FROM %i WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s'
				. ' AND `dimension` = %s AND `label` = %s'
				. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period ),
				TrafficAggregatesRepository::table_dimensions(),
				AnalyticsTier::dimensions_resolution( $period ),
				$dimension,
				$label
			),
			$metrics
		);
	}

	/**
	 * Window sums of one metric per label of one dimension, for the given labels only.
	 *
	 * @param string[] $labels
	 * @return array<string,int> label => sum; a label with no rows is absent.
	 */
	public static function dimension_label_sums( string $period, string $dimension, array $labels, string $metric ): array {
		return self::label_sums(
			$dimension,
			$labels,
			$metric,
			AnalyticsTier::dimensions_resolution( $period ),
			'`bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period ),
			false
		);
	}

	/**
	 * The same sums over `[$from, $until)` of one resolution — a previous window,
	 * its edges already snapped to that resolution's bucket by the caller.
	 *
	 * @param string[] $labels
	 * @param bool     $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 * @return array<string,int> label => sum; a label with no rows is absent.
	 */
	public static function dimension_label_sums_between( string $dimension, array $labels, string $resolution, int $from, int $until, string $metric, bool $installation = false ): array {
		if ( ! in_array( $resolution, AnalyticsTier::RESOLUTIONS, true ) ) {
			return array();
		}

		return self::label_sums( $dimension, $labels, $metric, $resolution, self::between_sql( $from, $until ), $installation );
	}

	/**
	 * One metric summed per stored bucket over `[$from, $until)` for the given labels
	 * of one dimension. A missing bucket is absent; the caller gap-fills its calendar
	 * grid. `null` means the series could not be read, not that every bucket was empty.
	 *
	 * @param string[] $labels
	 * @param bool     $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 * @return array<int,array<string,mixed>>|null Each row: period (UTC mysql timestamp) + the metric.
	 */
	public static function dimension_label_series_between( string $dimension, array $labels, string $resolution, int $from, int $until, string $metric, bool $installation = false ): ?array {
		global $wpdb;

		$labels = array_values( array_unique( array_map( 'strval', $labels ) ) );
		if ( empty( $labels ) || ! self::is_dimension( $dimension ) || ! TrafficMetrics::is_metric( $metric ) || ! in_array( $resolution, AnalyticsTier::RESOLUTIONS, true ) ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT `bucket_started_at` AS `period`, ' . self::sum_list( self::valid_metrics( array( $metric ) ) )
			. ' FROM %i WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() )
			. ' AND `resolution` = %s AND `dimension` = %s AND ' . self::between_sql( $from, $until )
			. ' AND `label` IN (' . self::placeholders( $labels ) . ')'
			. ' GROUP BY `bucket_started_at` ORDER BY `bucket_started_at` ASC',
			TrafficAggregatesRepository::table_dimensions(),
			$resolution,
			$dimension,
			...$labels
		);
		if ( null === $sql ) {
			return null;
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map(
			static function ( array $row ) use ( $metric ): array {
				return array(
					'period' => (string) $row['period'],
					$metric  => max( 0, (int) ( $row[ $metric ] ?? 0 ) ),
				);
			},
			$rows
		);
	}

	/**
	 * Sums of the requested metric columns over `[$from, $until)` of one totals
	 * resolution. Pairs with {@see self::dimension_label_sums_between()} on the same
	 * edges, so figures derived from both describe one window.
	 *
	 * @param string[] $metrics
	 * @param bool     $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 * @return array<string,int>
	 */
	public static function totals_between( string $resolution, int $from, int $until, array $metrics, bool $installation = false ): array {
		$metrics = self::valid_totals_metrics( $metrics );
		if ( empty( $metrics ) || ! in_array( $resolution, AnalyticsTier::RESOLUTIONS, true ) ) {
			return array();
		}

		return self::metric_row(
			Sql::prepare(
				'SELECT ' . self::sum_list( $metrics ) . ' FROM %i WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() )
				. ' AND `resolution` = %s AND ' . self::between_sql( $from, $until ),
				TrafficAggregatesRepository::table_totals(),
				$resolution
			),
			$metrics
		);
	}

	/**
	 * Metric sums in each stored bucket of an exact range, ordered from its start.
	 *
	 * @param string[] $metrics
	 * @return array<int,array<string,mixed>> Each row: period (UTC mysql timestamp) + metrics.
	 */
	public static function totals_series_between( string $resolution, int $from, int $until, array $metrics, bool $installation = false ): array {
		$metrics = self::valid_totals_metrics( $metrics );
		if ( empty( $metrics ) || ! in_array( $resolution, AnalyticsTier::RESOLUTIONS, true ) ) {
			return array();
		}

		$rows = self::results(
			Sql::prepare(
				'SELECT `bucket_started_at` AS `period`, ' . self::sum_list( $metrics )
				. ' FROM %i WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() )
				. ' AND `resolution` = %s AND ' . self::between_sql( $from, $until )
				. ' GROUP BY `bucket_started_at` ORDER BY `bucket_started_at` ASC',
				TrafficAggregatesRepository::table_totals(),
				$resolution
			)
		);

		$series = array();
		foreach ( $rows as $row ) {
			$series[] = array_merge( array( 'period' => (string) $row['period'] ), self::pluck_metrics( $row, $metrics ) );
		}

		return $series;
	}

	/**
	 * Top-N label totals for one dimension over `[$from, $until)` of one resolution,
	 * ranked by the first requested metric: {@see self::dimension_totals()} on fixed
	 * edges, for a report whose window is a calendar range rather than a rolling period.
	 *
	 * @param string[] $metrics     Metric columns to sum; the first also orders the result.
	 * @param int      $limit       Maximum rows; 0 = no limit.
	 * @param bool     $allow_empty Keep the empty-string label.
	 * @param bool     $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 * @return array<int,array<string,mixed>> Each row: label + one key per metric.
	 */
	public static function dimension_totals_between( string $dimension, string $resolution, int $from, int $until, array $metrics, int $limit = 0, bool $allow_empty = false, bool $installation = false ): array {
		$metrics = self::valid_metrics( $metrics );
		if ( empty( $metrics ) || ! self::is_dimension( $dimension ) || ! in_array( $resolution, AnalyticsTier::RESOLUTIONS, true ) ) {
			return array();
		}

		$args = array(
			TrafficAggregatesRepository::table_dimensions(),
			$resolution,
			$dimension,
			TrafficDimensions::LABEL_OTHER,
		);
		if ( ! $allow_empty ) {
			$args[] = '';
		}

		$sql = Sql::prepare(
			'SELECT `label`, ' . self::sum_list( $metrics )
			. ' FROM %i WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() ) . ' AND `resolution` = %s AND `dimension` = %s'
			. ' AND ' . self::between_sql( $from, $until )
			. ' AND `label` <> %s' . ( $allow_empty ? '' : ' AND `label` <> %s' )
			. ' GROUP BY `label` HAVING ' . self::nonzero_having( $metrics )
			. ' ORDER BY `' . $metrics[0] . '` DESC, `label` ASC',
			...$args
		);

		if ( null !== $sql && $limit > 0 ) {
			$sql .= Sql::prepare( ' LIMIT %d', $limit );
		}

		$rows = array();
		foreach ( self::results( $sql ) as $row ) {
			$rows[] = array_merge(
				array( 'label' => (string) $row['label'] ),
				self::pluck_metrics( $row, $metrics )
			);
		}

		return $rows;
	}

	/**
	 * Window totals over the *calendar* month before the current one — the
	 * `last_month_total` comparison on the threat cards, which is a fixed calendar
	 * window rather than a rolling one. Always reads `d1`: a calendar month is far
	 * beyond what the finer tiers keep, and daily buckets divide it exactly.
	 *
	 * @param string   $dimension One of the TrafficDimensions keys; '' sums every label.
	 * @param string   $label     Exact label value; ignored when $dimension is ''.
	 * @param string[] $metrics
	 * @return array<string,int>
	 */
	public static function last_month_totals( string $dimension, string $label, array $metrics ): array {
		$metrics = self::valid_metrics( $metrics );
		if ( empty( $metrics ) ) {
			return array();
		}

		if ( '' !== $dimension && ! self::is_dimension( $dimension ) ) {
			return array_fill_keys( $metrics, 0 );
		}

		$utc        = new \DateTimeZone( 'UTC' );
		$this_month = ( new \DateTimeImmutable( 'first day of this month midnight', $utc ) )->format( 'Y-m-d H:i:s' );
		$last_month = ( new \DateTimeImmutable( 'first day of last month midnight', $utc ) )->format( 'Y-m-d H:i:s' );

		$scoped = '' !== $dimension;
		$args   = $scoped
			? array( TrafficAggregatesRepository::table_dimensions(), AnalyticsTier::RES_D1, $dimension, $label )
			: array( TrafficAggregatesRepository::table_totals(), AnalyticsTier::RES_D1 );

		return self::metric_row(
			Sql::prepare(
				'SELECT ' . self::sum_list( $metrics ) . ' FROM %i WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s'
				. ( $scoped ? ' AND `dimension` = %s AND `label` = %s' : '' )
				. ' AND `bucket_started_at` >= %s AND `bucket_started_at` < %s',
				...array_merge( $args, array( $last_month, $this_month ) )
			),
			$metrics
		);
	}

	/** Number of distinct labels a dimension had in the window (empty label excluded). */
	public static function dimension_label_count( string $period, string $dimension ): int {
		global $wpdb;

		if ( ! self::is_dimension( $dimension ) ) {
			return 0;
		}

		return (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(DISTINCT `label`) FROM %i'
				. ' WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s AND `dimension` = %s'
				. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
				. ' AND `label` <> %s AND `label` <> %s',
				TrafficAggregatesRepository::table_dimensions(),
				AnalyticsTier::dimensions_resolution( $period ),
				$dimension,
				TrafficDimensions::LABEL_OTHER,
				''
			)
		);
	}

	// ── Visitors (non-additive) ───────────────────────────────────────────────────

	/**
	 * Distinct-visitor count per reporting interval.
	 *
	 * Distinct counts cannot be summed, so this groups visitor rows of one resolution
	 * rather than folding a finer tier, and does **not** sum to
	 * {@see self::visitor_window_count()} — both are correct. On 12h/24h the tier is
	 * `h1` against a 20/30-min step ({@see AnalyticsTier::visitors_step_seconds()});
	 * an hourly count can be neither split nor interpolated, so every grid point in a
	 * bucket carries that bucket's count and the series reads as a step function.
	 *
	 * @return array<int,array{period:string,value:int}>
	 */
	public static function visitor_series( string $period ): array {
		$step = AnalyticsTier::visitors_step_seconds( $period );

		$sql = Sql::prepare(
			'SELECT FLOOR(' . TimeSeriesHelper::epoch_sql( '`bucket_started_at`' ) . ' / %d) * %d AS `bucket`, COUNT(DISTINCT `ip_hash`) AS `value`'
			. ' FROM %i WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s'
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' GROUP BY `bucket`',
			$step,
			$step,
			TrafficAggregatesRepository::table_visitors(),
			AnalyticsTier::visitors_resolution( $period )
		);

		$counts = array();
		foreach ( self::results( $sql ) as $row ) {
			$counts[ (int) $row['bucket'] ] = (int) $row['value'];
		}

		$series = array();
		foreach ( TimeSeriesHelper::period_keys( $period ) as $iso ) {
			$ts       = (int) strtotime( $iso );
			$series[] = array(
				'period' => $iso,
				'value'  => $counts[ (int) ( floor( $ts / $step ) * $step ) ] ?? 0,
			);
		}

		return $series;
	}

	/**
	 * Distinct visitors across the whole window — a `COUNT(DISTINCT)` over one
	 * resolution's rows, never a sum of the per-bucket counts.
	 */
	public static function visitor_window_count( string $period ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(DISTINCT `ip_hash`) FROM %i'
				. ' WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s'
				. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period ),
				TrafficAggregatesRepository::table_visitors(),
				AnalyticsTier::visitors_resolution( $period )
			)
		);
	}

	/**
	 * Distinct visitors over `[$from, $until)` of one resolution — a `COUNT(DISTINCT)`
	 * over that resolution's rows, the edges already snapped to its bucket by the caller.
	 *
	 * @param bool $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 */
	public static function visitor_count_between( string $resolution, int $from, int $until, bool $installation = false ): int {
		global $wpdb;

		if ( ! in_array( $resolution, AnalyticsTier::RESOLUTIONS, true ) ) {
			return 0;
		}

		$sql = Sql::prepare(
			'SELECT COUNT(DISTINCT `ip_hash`) FROM %i'
			. ' WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() ) . ' AND `resolution` = %s AND ' . self::between_sql( $from, $until ),
			TrafficAggregatesRepository::table_visitors(),
			$resolution
		);

		return null === $sql ? 0 : (int) $wpdb->get_var( $sql );
	}

	/**
	 * Distinct visitors of each stored bucket of one resolution over `[$from, $until)`.
	 * Each bucket counts its own visitors, so the buckets do not add up to the range's
	 * distinct visitors ({@see self::visitor_count_between()}). A bucket nobody visited is
	 * absent. `null` means the tier could not be read.
	 *
	 * @param bool $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 * @return array<int,array{period:string,visitors:int}>|null
	 */
	public static function visitor_series_between( string $resolution, int $from, int $until, bool $installation = false ): ?array {
		global $wpdb;

		if ( ! in_array( $resolution, AnalyticsTier::RESOLUTIONS, true ) ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT `bucket_started_at` AS `period`, COUNT(DISTINCT `ip_hash`) AS `visitors` FROM %i'
			. ' WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() ) . ' AND `resolution` = %s AND ' . self::between_sql( $from, $until )
			. ' GROUP BY `bucket_started_at` ORDER BY `bucket_started_at` ASC',
			TrafficAggregatesRepository::table_visitors(),
			$resolution
		);
		if ( null === $sql ) {
			return null;
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'period'   => (string) $row['period'],
					'visitors' => max( 0, (int) $row['visitors'] ),
				);
			},
			$rows
		);
	}

	/**
	 * Blocked requests and the distinct visitors who sent them per country over
	 * `[$from, $until)` of one resolution, most blocks first, ties by country code. The
	 * blocks of every country add up to the blocked requests of the range; `ips` is a
	 * distinct count per country, so it does not add up. A visitor without a resolved
	 * country is the `''` row. `null` means the tier could not be read.
	 *
	 * @param bool $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 * @return array<int,array{country:string,blocks:int,ips:int}>|null
	 */
	public static function blocked_countries_between( string $resolution, int $from, int $until, int $limit, bool $installation = false ): ?array {
		global $wpdb;

		if ( ! in_array( $resolution, AnalyticsTier::RESOLUTIONS, true ) ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT `country`, SUM(`blocked`) AS `blocks`, COUNT(DISTINCT `ip_hash`) AS `ips` FROM %i'
			. ' WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() ) . ' AND `resolution` = %s AND ' . self::between_sql( $from, $until )
			. ' AND `blocked` > 0 GROUP BY `country` ORDER BY `blocks` DESC, `country` ASC LIMIT %d',
			TrafficAggregatesRepository::table_visitors(),
			$resolution,
			max( 1, $limit )
		);
		if ( null === $sql ) {
			return null;
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'country' => (string) $row['country'],
					'blocks'  => max( 0, (int) $row['blocks'] ),
					'ips'     => max( 0, (int) $row['ips'] ),
				);
			},
			$rows
		);
	}

	/**
	 * The addresses blocked most over `[$from, $until)` of one resolution, with their
	 * blocked requests and country, most blocks first, ties by address. Only visitor rows
	 * with blocked requests carry an address (the rollup stores none on the others, nor on
	 * a row folded before the column existed), and an address is the one the request log
	 * held, shortened while "Anonymize IP" was on. On a network the rows of one address
	 * on several blogs add up. `null` means the tier could not be read.
	 *
	 * @param bool $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 * @return array<int,array{ip:string,country:string,blocks:int}>|null
	 */
	public static function blocked_ips_between( string $resolution, int $from, int $until, int $limit, bool $installation = false ): ?array {
		global $wpdb;

		if ( ! in_array( $resolution, AnalyticsTier::RESOLUTIONS, true ) ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT `ip`, MAX(`country`) AS `country`, SUM(`blocked`) AS `blocks` FROM %i'
			. ' WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() ) . ' AND `resolution` = %s AND ' . self::between_sql( $from, $until )
			. " AND `blocked` > 0 AND `ip` IS NOT NULL AND `ip` <> '' GROUP BY `ip` ORDER BY SUM(`blocked`) DESC, `ip` ASC LIMIT %d",
			TrafficAggregatesRepository::table_visitors(),
			$resolution,
			max( 1, $limit )
		);
		if ( null === $sql ) {
			return null;
		}

		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'ip'      => (string) $row['ip'],
					'country' => (string) $row['country'],
					'blocks'  => max( 0, (int) $row['blocks'] ),
				);
			},
			$rows
		);
	}

	/**
	 * Distinct visitors across the window before the current one, or null when no
	 * retained tier holds it whole ({@see AnalyticsTier::previous_window_resolution()}).
	 *
	 * Read from that tier's buckets between the two window starts snapped down to the
	 * bucket, so the previous window keeps the current one's length and ends before it.
	 */
	public static function visitor_previous_window_count( string $period ): ?int {
		global $wpdb;

		$edges = WindowComparison::previous_edges( AnalyticsTier::KIND_VISITORS, $period );
		if ( null === $edges ) {
			// No visitors tier holds that window whole; the per-day sketches may hold it.
			return self::sketched_previous_visitors( $period );
		}

		$resolution = $edges['resolution'];
		$from       = $edges['from'];
		$until      = $edges['until'];

		return (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(DISTINCT `ip_hash`) FROM %i'
				. ' WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s'
				. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::utc_literal( $from )
				. ' AND `bucket_started_at` < ' . TimeSeriesHelper::utc_literal( $until ),
				TrafficAggregatesRepository::table_visitors(),
				$resolution
			)
		);
	}

	/**
	 * Distinct visitors across the window before a period whose steps are days, estimated
	 * from the per-day sketches; null when the period is not compared, is not on a day
	 * grid, or no day of that window was sketched.
	 *
	 * The window is the 30 days before the current one's first day, the same edges the
	 * visitors tier would have read had it kept them. It is an estimate — about 2% typically,
	 * unbiased, and exact for a dozen or so visitors — where the current window is
	 * an exact count. A day not sketched yet (an install younger than two windows, or the
	 * days before the sketches were first built) is simply missing from the union, so the
	 * previous window is compared with what is there.
	 */
	private static function sketched_previous_visitors( string $period ): ?int {
		if ( ! WindowComparison::is_compared( $period ) || DAY_IN_SECONDS !== TimeSeriesHelper::interval_seconds( $period ) ) {
			return null;
		}

		$start = TimeSeriesHelper::window_start( $period );

		return self::visitors_from_sketches(
			gmdate( 'Y-m-d', $start - TimeSeriesHelper::period_seconds( $period ) ),
			gmdate( 'Y-m-d', $start )
		);
	}

	/**
	 * Estimated distinct visitors over the days `[$from, $until)`: the union of their
	 * sketches.
	 *
	 * A Network Admin read merges a sketch per blog per day, seconds of PHP on a large
	 * network, so its answer is kept in {@see self::SKETCH_UNION_TRANSIENT} and served again
	 * while the window and the number of its sketches are unchanged. Those days are closed,
	 * so their sketches change only when one is added (a day sketched late, after an
	 * upgrade) or removed (a blog deleted) — both move the count, which one index-only
	 * `COUNT(*)` reads. A blog's own read is 30 sketches and is not kept.
	 *
	 * @param string $from  First day, `Y-m-d`, UTC.
	 * @param string $until Day after the last, `Y-m-d`, UTC.
	 * @return int|null Null when no sketch is stored for the window.
	 */
	public static function visitors_from_sketches( string $from, string $until ): ?int {
		if ( ! PanelScope::reads_network() ) {
			return self::merge_sketches( $from, $until );
		}

		$sketches = self::count_sketches( $from, $until );
		$cached   = get_site_transient( self::SKETCH_UNION_TRANSIENT );

		if (
			is_array( $cached )
			&& ( $cached['from'] ?? null ) === $from
			&& ( $cached['until'] ?? null ) === $until
			&& ( $cached['sketches'] ?? null ) === $sketches
			&& array_key_exists( 'value', $cached )
			&& ( null === $cached['value'] || is_int( $cached['value'] ) )
		) {
			return $cached['value'];
		}

		$value = 0 === $sketches ? null : self::merge_sketches( $from, $until );

		set_site_transient(
			self::SKETCH_UNION_TRANSIENT,
			array(
				'from'     => $from,
				'until'    => $until,
				'sketches' => $sketches,
				'value'    => $value,
			),
			DAY_IN_SECONDS
		);

		return $value;
	}

	/** Sketches stored for the days `[$from, $until)` in this read's reach. */
	private static function count_sketches( string $from, string $until ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(*) FROM %i WHERE ' . BlogScope::report_where() . ' AND `day` >= %s AND `day` < %s',
				TrafficAggregatesRepository::table_visitor_sketches(),
				$from,
				$until
			)
		);
	}

	/**
	 * The union of the sketches of the days `[$from, $until)`, read in pages along the
	 * primary key: each page starts after the last row of the one before, so no page
	 * re-reads the rows an `OFFSET` would skip.
	 *
	 * @return int|null Null when no stored sketch could be read.
	 */
	private static function merge_sketches( string $from, string $until ): ?int {
		global $wpdb;

		$registers = array();
		$sketches  = 0;
		$after     = null;

		do {
			$resume = '';
			$args   = array( TrafficAggregatesRepository::table_visitor_sketches(), $from, $until );
			if ( null !== $after ) {
				$resume = ' AND ( `blog_id` > %d OR ( `blog_id` = %d AND `day` > %s ) )';
				array_push( $args, $after['blog_id'], $after['blog_id'], $after['day'] );
			}
			$args[] = self::SKETCH_PAGE;

			$rows = (array) $wpdb->get_results(
				Sql::prepare(
					'SELECT `blog_id`, `day`, HEX(`sketch`) AS `sketch` FROM %i WHERE ' . BlogScope::report_where()
					. ' AND `day` >= %s AND `day` < %s' . $resume . ' ORDER BY `blog_id`, `day` LIMIT %d',
					...$args
				),
				ARRAY_A
			);

			foreach ( $rows as $row ) {
				$hex = (string) ( $row['sketch'] ?? '' );
				// `HEX()` answers well-formed digits; a value that is not one is a day that cannot be read.
				$bytes = '' !== $hex && 0 === strlen( $hex ) % 2 && ctype_xdigit( $hex ) ? hex2bin( $hex ) : false;

				if ( false !== $bytes && VisitorSketch::merge_encoded( $registers, $bytes ) ) {
					++$sketches;
				}
			}

			$last = end( $rows );
			if ( is_array( $last ) ) {
				$after = array(
					'blog_id' => (int) ( $last['blog_id'] ?? 0 ),
					'day'     => (string) ( $last['day'] ?? '' ),
				);
			}
			$got = count( $rows );
		} while ( self::SKETCH_PAGE === $got );

		return 0 === $sketches ? null : VisitorSketch::estimate( $registers );
	}

	/**
	 * Mean page-load timings per day over the days `[$from, $until)`, from the per-day sums.
	 *
	 * A day's mean is its sum over its count, and a network reach pools every blog's sums
	 * before dividing, which is the mean of the pooled samples — what the raw `AVG()` of the
	 * same window answers. A timing no sample carried is null, as the raw read leaves it.
	 *
	 * @param string $from  First day, `Y-m-d`, UTC.
	 * @param string $until Day after the last, `Y-m-d`, UTC.
	 * @return array<int,array{day:string,page_load_time:float|null,request_time:float|null,response_time:float|null,processing_time:float|null}> Days that have a row, ascending.
	 */
	public static function page_load_days( string $from, string $until ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `day`,'
				. ' SUM(`page_load_sum`) / NULLIF(SUM(`page_load_count`), 0) AS `page_load_time`,'
				. ' SUM(`request_sum`) / NULLIF(SUM(`request_count`), 0) AS `request_time`,'
				. ' SUM(`response_sum`) / NULLIF(SUM(`response_count`), 0) AS `response_time`,'
				. ' SUM(`processing_sum`) / NULLIF(SUM(`processing_count`), 0) AS `processing_time`'
				. ' FROM %i WHERE ' . BlogScope::report_where()
				. ' AND `day` >= %s AND `day` < %s GROUP BY `day` ORDER BY `day` ASC',
				TrafficAggregatesRepository::table_page_load_days(),
				$from,
				$until
			),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				return array(
					'day'             => (string) $row['day'],
					'page_load_time'  => null !== $row['page_load_time'] ? (float) $row['page_load_time'] : null,
					'request_time'    => null !== $row['request_time'] ? (float) $row['request_time'] : null,
					'response_time'   => null !== $row['response_time'] ? (float) $row['response_time'] : null,
					'processing_time' => null !== $row['processing_time'] ? (float) $row['processing_time'] : null,
				);
			},
			(array) $rows
		);
	}

	/**
	 * Distinct *threatening* visitors per country — the one report that genuinely
	 * crosses two dimensions, pre-resolved by the `country` / `threats` columns on the
	 * visitors table.
	 *
	 * Scoped by `threats > 0`, matching `system_type <> 'proxy'`: a visitor OWASP merely
	 * scored in LOG mode is not a threatening one, so `waf_events` here would inflate
	 * the figure on every site not running OWASP in BLOCK mode.
	 *
	 * @return array<string,int> country code => distinct threatening visitors.
	 */
	public static function threat_visitors_by_country( string $period ): array {
		$sql = Sql::prepare(
			'SELECT `country`, COUNT(DISTINCT `ip_hash`) AS `visitors` FROM %i'
			. ' WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s'
			. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
			. ' AND `threats` > 0 AND `country` <> %s'
			. ' GROUP BY `country`',
			TrafficAggregatesRepository::table_visitors(),
			AnalyticsTier::visitors_resolution( $period ),
			''
		);

		$counts = array();
		foreach ( self::results( $sql ) as $row ) {
			$counts[ (string) $row['country'] ] = (int) $row['visitors'];
		}

		return $counts;
	}

	/**
	 * Project rows from any method here onto the `{period, value}` wire shape the
	 * single-series reports expect.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array{period:string,value:int}>
	 */
	public static function as_value_series( array $rows, string $column ): array {
		return array_map(
			static function ( array $row ) use ( $column ): array {
				return array(
					'period' => (string) $row['period'],
					'value'  => (int) ( $row[ $column ] ?? 0 ),
				);
			},
			$rows
		);
	}

	// ── Internals ─────────────────────────────────────────────────────────────────

	/**
	 * Shared prefix of every label read: the validated metrics, the FROM/WHERE tail and
	 * its bound arguments. Null when the dimension or the metric set is not valid, so
	 * the caller returns empty instead of issuing a query.
	 *
	 * The exclusions in the tail are `__other__` (the truncated tail, which outranks
	 * real labels) and — unless $allow_empty — the empty label.
	 *
	 * @param string[] $metrics
	 * @return array{metrics:string[],from_where:string,args:array<int,string>}|null
	 * @phpstan-return array{metrics:list<literal-string>,from_where:literal-string,args:array<int,string>}|null
	 */
	private static function label_read( string $period, string $dimension, array $metrics, bool $allow_empty ): ?array {
		$metrics = self::valid_metrics( $metrics );
		if ( empty( $metrics ) || ! self::is_dimension( $dimension ) ) {
			return null;
		}

		$args = array(
			TrafficAggregatesRepository::table_dimensions(),
			AnalyticsTier::dimensions_resolution( $period ),
			$dimension,
			TrafficDimensions::LABEL_OTHER,
		);

		if ( ! $allow_empty ) {
			$args[] = '';
		}

		return array(
			'metrics'    => $metrics,
			'from_where' => ' FROM %i WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s AND `dimension` = %s'
				. ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
				. ' AND `label` <> %s' . ( $allow_empty ? '' : ' AND `label` <> %s' ),
			'args'       => $args,
		);
	}

	/**
	 * One metric summed per label, the labels bound as values; `$range_sql` is the
	 * caller's `bucket_started_at` bound, built from integers and SQL literals only.
	 *
	 * @param string[] $labels
	 * @param bool     $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 * @return array<string,int>
	 *
	 * @phpstan-param literal-string $range_sql
	 */
	private static function label_sums( string $dimension, array $labels, string $metric, string $resolution, string $range_sql, bool $installation ): array {
		$labels = array_values( array_unique( array_map( 'strval', $labels ) ) );
		if ( empty( $labels ) || ! self::is_dimension( $dimension ) || ! TrafficMetrics::is_metric( $metric ) ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT `label`, ' . self::sum_list( self::valid_metrics( array( $metric ) ) ) . ' FROM %i WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() )
			. ' AND `resolution` = %s AND `dimension` = %s AND ' . $range_sql
			. ' AND `label` IN (' . self::placeholders( $labels ) . ') GROUP BY `label`',
			TrafficAggregatesRepository::table_dimensions(),
			$resolution,
			$dimension,
			...$labels
		);

		$sums = array();
		foreach ( self::results( $sql ) as $row ) {
			$label          = (string) $row['label'];
			$sums[ $label ] = ( $sums[ $label ] ?? 0 ) + (int) $row[ $metric ];
		}

		return $sums;
	}

	/**
	 * `bucket_started_at` within `[$from, $until)`, both bounds rendered as UTC literals.
	 *
	 * @phpstan-return literal-string
	 */
	private static function between_sql( int $from, int $until ): string {
		return '`bucket_started_at` >= ' . TimeSeriesHelper::utc_literal( $from )
			. ' AND `bucket_started_at` < ' . TimeSeriesHelper::utc_literal( $until );
	}

	/**
	 * Drop anything that is not a real metric column, preserving caller order. The names
	 * are interpolated into the SELECT, so this whitelist is all that stands between a
	 * typo and broken SQL — and a future caller-supplied key and an injection.
	 *
	 * @param string[] $metrics
	 * @return string[]
	 * @phpstan-return list<literal-string>
	 */
	private static function valid_metrics( array $metrics ): array {
		// @phpstan-ignore return.type (TrafficMetrics::is_metric() keeps only the names in TrafficMetrics::COLUMNS.)
		return array_values(
			array_unique(
				array_filter( $metrics, array( TrafficMetrics::class, 'is_metric' ) )
			)
		);
	}

	/**
	 * {@see self::valid_metrics()} for a read of `traffic_totals`, which alone holds the
	 * byte bands ({@see TrafficMetrics::TOTALS_ONLY_COLUMNS}); the dimensions table has
	 * no such column, so its reads keep the narrower list.
	 *
	 * @param string[] $metrics
	 * @return string[]
	 * @phpstan-return list<literal-string>
	 */
	private static function valid_totals_metrics( array $metrics ): array {
		// @phpstan-ignore return.type (TrafficMetrics::is_totals_metric() keeps only the names in TrafficMetrics::totals_columns().)
		return array_values(
			array_unique(
				array_filter( $metrics, array( TrafficMetrics::class, 'is_totals_metric' ) )
			)
		);
	}

	private static function is_dimension( string $dimension ): bool {
		return in_array( $dimension, TrafficDimensions::all(), true );
	}

	/**
	 * `HAVING` predicate dropping label rows where every requested metric is zero.
	 *
	 * A dimension bucket exists as soon as the label saw *any* traffic, so a filtered
	 * metric is legitimately zero for most labels; without this, top-N lists would be
	 * padded with them. The test sums *all* requested metrics rather than checking the
	 * first, because the score buckets are read together and a row with `score_15p > 0`
	 * but `score_1_4 = 0` has to survive.
	 *
	 * @param string[] $metrics Already passed through {@see self::valid_metrics()}.
	 *
	 * @phpstan-param list<literal-string> $metrics
	 * @phpstan-return literal-string
	 */
	private static function nonzero_having( array $metrics ): string {
		$parts = array();
		foreach ( $metrics as $metric ) {
			$parts[] = 'COALESCE(SUM(`' . $metric . '`), 0)';
		}

		return '(' . implode( ' + ', $parts ) . ') > 0';
	}

	/**
	 * `COALESCE(SUM(`col`), 0) AS `col`` list for whitelisted metric columns.
	 *
	 * @param string[] $metrics Already passed through {@see self::valid_metrics()}.
	 *
	 * @phpstan-param list<literal-string> $metrics
	 * @phpstan-return literal-string
	 */
	private static function sum_list( array $metrics ): string {
		$parts = array();
		foreach ( $metrics as $metric ) {
			$parts[] = 'COALESCE(SUM(`' . $metric . '`), 0) AS `' . $metric . '`';
		}
		return implode( ', ', $parts );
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

	/**
	 * Single-row metric read, zero-filled when the window holds nothing.
	 *
	 * @param string|null $sql     Prepared statement; null when preparing it failed.
	 * @param string[]    $metrics
	 * @return array<string,int>
	 */
	private static function metric_row( ?string $sql, array $metrics ): array {
		global $wpdb;

		$row = null === $sql ? null : $wpdb->get_row( $sql, ARRAY_A );

		return is_array( $row ) ? self::pluck_metrics( $row, $metrics ) : array_fill_keys( $metrics, 0 );
	}

	/**
	 * Extract the metric columns from a result row as ints.
	 *
	 * @param array<string,mixed> $row
	 * @param string[]            $metrics
	 * @return array<string,int>
	 */
	private static function pluck_metrics( array $row, array $metrics ): array {
		$values = array();
		foreach ( $metrics as $metric ) {
			$values[ $metric ] = (int) ( $row[ $metric ] ?? 0 );
		}
		return $values;
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
