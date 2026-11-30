<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\MetricLog;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\Analytics\WebVitalsThresholds;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

class MetricLogRepository {

	/** Hard safety bound for every retention DELETE statement. */
	private const MAX_DELETE_ROWS = 10000;

	/**
	 * Maps API dimension keys to physical column names in durabl_metric_logs.
	 * Callers pass API keys; this map resolves them to safe, whitelisted column names.
	 */
	private const DIM_COLS = array(
		'url'              => 'uri',
		'browser'          => 'browser',
		'operating_system' => 'os',
		'country'          => 'country',
		'device_type'      => 'device_type',
		'referer'          => 'referer',
		'host'             => 'host',
		'element'          => 'lcp_element',   // LCP-specific dimension
	);

	// ── Write operations ──────────────────────────────────────────────────────

	/**
	 * INSERT IGNORE a stub row and then UPDATE page-load timing fields.
	 *
	 * @param string      $request_id      UUID that identifies the page-load session.
	 * @param string      $uri             Full URI of the page.
	 * @param string      $host            Hostname.
	 * @param string      $referer         HTTP referer value.
	 * @param string      $country         Two-letter country code.
	 * @param string      $browser         Parsed browser name.
	 * @param string      $os              Parsed OS name.
	 * @param string      $device_type     Parsed device type.
	 * @param float|null  $page_load_time  Total page load duration (ms).
	 * @param float|null  $request_time    Network request duration (ms).
	 * @param float|null  $response_time   Server response duration (ms).
	 * @param float|null  $processing_time DOM processing duration (ms).
	 */
	public function save_load_event(
		string $request_id,
		string $uri,
		string $host,
		string $referer,
		string $country,
		string $browser,
		string $os,
		string $device_type,
		?float $page_load_time,
		?float $request_time,
		?float $response_time,
		?float $processing_time
	): void {
		$this->ensure_row( $request_id );

		$data = array(
			'uri'             => $uri,
			'host'            => $host,
			'referer'         => $referer,
			'country'         => $country,
			'browser'         => $browser,
			'os'              => $os,
			'device_type'     => $device_type,
			'page_load_time'  => $page_load_time,
			'request_time'    => $request_time,
			'response_time'   => $response_time,
			'processing_time' => $processing_time,
		);

		$formats = array(
			'%s', // uri
			'%s', // host
			'%s', // referer
			'%s', // country
			'%s', // browser
			'%s', // os
			'%s', // device_type
			'%f', // page_load_time
			'%f', // request_time
			'%f', // response_time
			'%f', // processing_time
		);

		$this->update_fields( $request_id, $data, $formats );
	}

	/**
	 * INSERT IGNORE a stub row and then UPDATE Core Web Vitals fields.
	 *
	 * @param string      $request_id   UUID that identifies the page-load session.
	 * @param float|null  $lcp          Largest Contentful Paint (ms).
	 * @param string|null $lcp_element  CSS selector of the LCP element.
	 * @param float|null  $inp          Interaction to Next Paint (ms).
	 * @param string|null $inp_element  CSS selector of the INP element.
	 * @param float|null  $cls          Cumulative Layout Shift score.
	 */
	public function save_vitals_event(
		string $request_id,
		?float $lcp,
		?string $lcp_element,
		?float $inp,
		?string $inp_element,
		?float $cls
	): void {
		$this->ensure_row( $request_id );

		$data = array(
			'lcp'         => $lcp,
			'lcp_element' => $lcp_element,
			'inp'         => $inp,
			'inp_element' => $inp_element,
			'cls'         => $cls,
		);

		$formats = array(
			'%f', // lcp
			'%s', // lcp_element
			'%f', // inp
			'%s', // inp_element
			'%f', // cls
		);

		$this->update_fields( $request_id, $data, $formats );
	}

	// ── Retention operations ──────────────────────────────────────────────────

	/**
	 * Delete the oldest rows outside the supported retention window.
	 *
	 * Blog-blind by design: age is a property of the shared table, and a row before the cutoff
	 * is outside every blog's supported report window. The strict `<` keeps a row exactly on
	 * the cutoff. One call is bounded so an overdue cron converges over several runs instead of
	 * issuing one unbounded DELETE.
	 *
	 * It still stops at the **network** where the installation runs a second one
	 * ({@see BlogScope::maintenance_where()}), and that bound is about the boundary rather than
	 * about today's harm: the window is a plugin constant, so both networks currently agree on
	 * every row this deletes. Should it ever become a setting, one tenant's cron would be
	 * enforcing the other's retention. Residue is still swept — that predicate is a complement
	 * — and on a single-network installation it renders nothing, leaving the statement
	 * unchanged.
	 *
	 * @return int|null Rows deleted, or null when the SQL statement failed.
	 */
	public function delete_older_than( \DateTimeInterface $cutoff, int $limit ): ?int {
		global $wpdb;

		$limit = self::delete_limit( $limit );
		if ( 0 === $limit ) {
			return 0;
		}

		$bound = BlogScope::maintenance_where();

		$sql = Sql::prepare(
			'DELETE FROM %i WHERE `created_at` < %s' . ( '' === $bound ? '' : ' AND ' . $bound )
				. ' ORDER BY `created_at` LIMIT %d',
			MetricLog::table(),
			$cutoff->format( 'Y-m-d H:i:s' ),
			$limit
		);
		$res = $wpdb->query( $sql );

		return false === $res ? null : (int) $res;
	}

	/**
	 * Count the rows currently held by each blog in the shared table.
	 *
	 * Missing owners are intentionally absent: they claim no row budget. Returning null
	 * for a failed query keeps a database failure distinct from a genuinely empty table.
	 *
	 * @return array<int,int>|null `blog_id => rows`, largest count first; null on failure.
	 */
	public function counts_by_blog(): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$column           = BlogScope::column();
		$wpdb->last_error = '';
		$rows             = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . $column . ' AS `owner`, COUNT(*) AS `held` FROM %i GROUP BY ' . $column . ' ORDER BY `held` DESC',
				MetricLog::table()
			),
			ARRAY_A
		);

		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ (int) $row['owner'] ] = (int) $row['held'];
		}

		return $counts;
	}

	/**
	 * Delete the oldest rows in the whole shared table.
	 *
	 * Used only when no fair division is needed (single-site, or one confirmed existing owner
	 * holding a table that no other network writes to — it names no owner at all, so beside a
	 * neighbour it would meet one network's cap out of the other's oldest rows). The caller
	 * decides the overflow; this method only applies the bounded database operation.
	 *
	 * @return int|null Rows deleted, or null when the SQL statement failed.
	 */
	public function delete_oldest( int $rows ): ?int {
		global $wpdb;

		$rows = self::delete_limit( $rows );
		if ( 0 === $rows ) {
			return 0;
		}

		$res = $wpdb->query(
			Sql::prepare(
				'DELETE FROM %i ORDER BY `created_at` LIMIT %d',
				MetricLog::table(),
				$rows
			)
		);

		return false === $res ? null : (int) $res;
	}

	/**
	 * Delete the oldest rows held by one explicit owner.
	 *
	 * This deliberately does not use the current-blog predicate: the retention service
	 * acts for the network and may need to trim any owner, including a deleted
	 * blog whose rows remain in the table.
	 *
	 * @return int|null Rows deleted, or null when the SQL statement failed.
	 */
	public function delete_oldest_for_blog( int $blog_id, int $rows ): ?int {
		global $wpdb;

		$rows = self::delete_limit( $rows );
		if ( 0 === $rows ) {
			return 0;
		}

		$res = $wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE ' . BlogScope::column() . ' = %d ORDER BY `created_at` LIMIT %d',
				MetricLog::table(),
				$blog_id,
				$rows
			)
		);

		return false === $res ? null : (int) $res;
	}

	// ── Read operations ───────────────────────────────────────────────────────
	//
	// Every read below is a **report**, so each carries {@see BlogScope::report_where()}
	// rather than the plain owner predicate: a blog's Performance screen answers for its own
	// pages, and the network admin's for every blog's, the same reach the traffic and
	// security reports take. The write path above keeps `where()` — see
	// {@see self::update_fields()}.

	/**
	 * Average load-time metrics grouped by period bucket.
	 *
	 * @param string $period   One of the supported analytics periods.
	 * @param bool   $previous Read the window right before the period's instead, on the same
	 *                         bucket width, ending where the period's own window starts. On a
	 *                         day grid (30d) it is read from the per-day sums, because the
	 *                         raw rows keep 31 days and the window before reaches back 60.
	 * @return array<int,array{period:string,page_load_time:float|null,request_time:float|null,response_time:float|null,processing_time:float|null}>
	 */
	public function load_summary( string $period, bool $previous = false ): array {
		global $wpdb;

		if ( $previous && DAY_IN_SECONDS === TimeSeriesHelper::interval_seconds( $period ) ) {
			return $this->previous_load_summary_from_days( $period );
		}

		$table      = MetricLog::table();
		$period_sql = TimeSeriesHelper::period_sql( 'created_at', $period );
		$start_sql  = TimeSeriesHelper::start_sql( $period );
		$range_sql  = $previous
			? '`created_at` >= ' . TimeSeriesHelper::previous_start_sql( $period ) . ' AND `created_at` < ' . $start_sql
			: '`created_at` >= ' . $start_sql;

		$sql = Sql::prepare(
			'SELECT ' . $period_sql . ' AS period,'
			. ' AVG(`page_load_time`) AS page_load_time,'
			. ' AVG(`request_time`) AS request_time,'
			. ' AVG(`response_time`) AS response_time,'
			. ' AVG(`processing_time`) AS processing_time'
			. ' FROM %i'
			. ' WHERE ' . BlogScope::report_where()
			. ' AND ' . $range_sql
			. ' AND `page_load_time` IS NOT NULL'
			. ' GROUP BY period'
			. ' ORDER BY period ASC',
			$table
		);

		return array_map(
			static function ( array $row ) use ( $period ): array {
				return array(
					'period'          => TimeSeriesHelper::format_period( $row['period'], $period ),
					'page_load_time'  => null !== $row['page_load_time'] ? (float) $row['page_load_time'] : null,
					'request_time'    => null !== $row['request_time'] ? (float) $row['request_time'] : null,
					'response_time'   => null !== $row['response_time'] ? (float) $row['response_time'] : null,
					'processing_time' => null !== $row['processing_time'] ? (float) $row['processing_time'] : null,
				);
			},
			$wpdb->get_results( $sql, ARRAY_A ) ?? array()
		);
	}

	/**
	 * The window before a day-grid period, from the per-day sums the rollup keeps for 62 days.
	 *
	 * @return array<int,array{period:string,page_load_time:float|null,request_time:float|null,response_time:float|null,processing_time:float|null}>
	 */
	private function previous_load_summary_from_days( string $period ): array {
		$start = TimeSeriesHelper::window_start( $period );

		return array_map(
			static function ( array $row ) use ( $period ): array {
				return array(
					'period'          => TimeSeriesHelper::format_period( $row['day'], $period ),
					'page_load_time'  => $row['page_load_time'],
					'request_time'    => $row['request_time'],
					'response_time'   => $row['response_time'],
					'processing_time' => $row['processing_time'],
				);
			},
			TrafficAggregateQueries::page_load_days(
				gmdate( 'Y-m-d', $start - TimeSeriesHelper::period_seconds( $period ) ),
				gmdate( 'Y-m-d', $start )
			)
		);
	}

	/**
	 * Top-N countries with average page-load time.
	 *
	 * @param string $period One of the supported analytics periods.
	 * @param int    $limit  Maximum rows to return.
	 * @return array<int,array{country:string,count:int,load_time:float}>
	 */
	public function country_with_avg_load( string $period, int $limit ): array {
		$rows = $this->top_with_avg_load( $period, 'country', max( 1, $limit ) );

		return array_map(
			static function ( array $row ): array {
				return array(
					'country'   => $row['label'],
					'count'     => $row['count'],
					'load_time' => $row['load_time'],
				);
			},
			$rows
		);
	}

	/**
	 * Combined per-dimension top-N listing.
	 *
	 * @param string $period One of the supported analytics periods.
	 * @param int    $limit  Number of top values per dimension.
	 * @return array<string,array<int,array<string,int|float|string>>>
	 */
	public function stats_with_avg_load( string $period, int $limit ): array {
		$top = max( 1, $limit );

		$referer_rows = $this->top_with_avg_load( $period, 'referer', $top );
		$host_rows    = $this->top_with_avg_load( $period, 'host', $top );
		$os_rows      = $this->top_with_avg_load( $period, 'os', $top );
		$uri_rows     = $this->top_with_avg_load( $period, 'uri', $top );
		$browser_rows = $this->top_with_avg_load( $period, 'browser', $top );
		$device_rows  = $this->top_with_avg_load( $period, 'device_type', $top );

		return array(
			'referers'          => array_map(
				static function ( array $r ): array {
					return array(
						'referer'   => $r['label'],
						'count'     => $r['count'],
						'load_time' => $r['load_time'],
					);
				},
				$referer_rows
			),
			'hosts'             => array_map(
				static function ( array $r ): array {
					return array(
						'host'      => $r['label'],
						'count'     => $r['count'],
						'load_time' => $r['load_time'],
					);
				},
				$host_rows
			),
			'operating_systems' => array_map(
				static function ( array $r ): array {
					return array(
						'os'        => $r['label'],
						'count'     => $r['count'],
						'load_time' => $r['load_time'],
					);
				},
				$os_rows
			),
			'paths'             => array_map(
				static function ( array $r ): array {
					return array(
						'path'      => $r['label'],
						'count'     => $r['count'],
						'load_time' => $r['load_time'],
					);
				},
				$uri_rows
			),
			'browsers'          => array_map(
				static function ( array $r ): array {
					return array(
						'browser'   => $r['label'],
						'count'     => $r['count'],
						'load_time' => $r['load_time'],
					);
				},
				$browser_rows
			),
			'device_types'      => array_map(
				static function ( array $r ): array {
					return array(
						'device_type' => $r['label'],
						'count'       => $r['count'],
						'load_time'   => $r['load_time'],
					);
				},
				$device_rows
			),
		);
	}

	/**
	 * Average page load time over `[$from, $until)`, in milliseconds; null when no page
	 * load was measured in that window.
	 *
	 * @param bool $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 */
	public function page_load_between( int $from, int $until, bool $installation = false ): ?float {
		global $wpdb;

		$sql = Sql::prepare(
			'SELECT AVG(`page_load_time`) FROM %i'
			. ' WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() )
			. ' AND `created_at` >= ' . TimeSeriesHelper::utc_literal( $from )
			. ' AND `created_at` < ' . TimeSeriesHelper::utc_literal( $until )
			. ' AND `page_load_time` IS NOT NULL',
			MetricLog::table()
		);

		$value = null === $sql ? null : $wpdb->get_var( $sql );

		return is_numeric( $value ) ? (float) $value : null;
	}

	/**
	 * The pages with the most measured page loads over `[$from, $until)`, each with the
	 * number of page loads and their average load time in milliseconds. A page is the
	 * path and query the beacon recorded.
	 *
	 * @param bool $installation Read every blog of the network ({@see BlogScope::installation_where()}).
	 * @return array<int,array{uri:string,count:int,load_time:float}>
	 */
	public function page_loads_by_uri_between( int $from, int $until, int $limit, bool $installation = false ): array {
		global $wpdb;

		$sql = Sql::prepare(
			'SELECT `uri`, COUNT(*) AS `count`, AVG(`page_load_time`) AS `load_time`'
			. ' FROM %i'
			. ' WHERE ' . ( $installation ? BlogScope::installation_where() : BlogScope::report_where() )
			. ' AND `created_at` >= ' . TimeSeriesHelper::utc_literal( $from )
			. ' AND `created_at` < ' . TimeSeriesHelper::utc_literal( $until )
			. " AND `page_load_time` IS NOT NULL AND `uri` <> ''"
			. ' GROUP BY `uri`'
			. ' ORDER BY COUNT(*) DESC, `uri` ASC'
			. ' LIMIT %d',
			MetricLog::table(),
			max( 1, $limit )
		);

		$rows = null === $sql ? null : $wpdb->get_results( $sql, ARRAY_A );

		return array_map(
			static function ( array $row ): array {
				return array(
					'uri'       => (string) $row['uri'],
					'count'     => (int) $row['count'],
					'load_time' => (float) $row['load_time'],
				);
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Aggregate good / needs-improvement / poor counts for all three Core Web
	 * Vitals over the period window.
	 *
	 * @param string $period One of the supported analytics periods.
	 * @return array{lcp_good:int,lcp_ni:int,lcp_poor:int,inp_good:int,inp_ni:int,inp_poor:int,cls_good:int,cls_ni:int,cls_poor:int}
	 */
	public function vitals_aggregate( string $period ): array {
		global $wpdb;

		$table     = MetricLog::table();
		$start_sql = TimeSeriesHelper::start_sql( $period );

		$lcp_good = (float) WebVitalsThresholds::METRIC_THRESHOLDS['lcp']['good'];
		$lcp_poor = (float) WebVitalsThresholds::METRIC_THRESHOLDS['lcp']['poor'];
		$inp_good = (float) WebVitalsThresholds::METRIC_THRESHOLDS['inp']['good'];
		$inp_poor = (float) WebVitalsThresholds::METRIC_THRESHOLDS['inp']['poor'];
		$cls_good = WebVitalsThresholds::METRIC_THRESHOLDS['cls']['good'];
		$cls_poor = WebVitalsThresholds::METRIC_THRESHOLDS['cls']['poor'];

		$sql = Sql::prepare(
			'SELECT'
			. ' SUM(`lcp` > 0 AND `lcp` <= %f) AS lcp_good,'
			. ' SUM(`lcp` > %f AND `lcp` <= %f) AS lcp_ni,'
			. ' SUM(`lcp` > %f) AS lcp_poor,'
			. ' SUM(`inp` > 0 AND `inp` <= %f) AS inp_good,'
			. ' SUM(`inp` > %f AND `inp` <= %f) AS inp_ni,'
			. ' SUM(`inp` > %f) AS inp_poor,'
			. ' SUM(`cls` >= 0 AND `cls` <= %f) AS cls_good,'
			. ' SUM(`cls` > %f AND `cls` <= %f) AS cls_ni,'
			. ' SUM(`cls` > %f) AS cls_poor'
			. ' FROM %i WHERE ' . BlogScope::report_where()
			. ' AND `created_at` >= ' . $start_sql,
			$lcp_good,
			$lcp_good,
			$lcp_poor,
			$lcp_poor,
			$inp_good,
			$inp_good,
			$inp_poor,
			$inp_poor,
			$cls_good,
			$cls_good,
			$cls_poor,
			$cls_poor,
			$table
		);

		$row = $wpdb->get_row( $sql, ARRAY_A );

		if ( ! is_array( $row ) ) {
			return array(
				'lcp_good' => 0,
				'lcp_ni'   => 0,
				'lcp_poor' => 0,
				'inp_good' => 0,
				'inp_ni'   => 0,
				'inp_poor' => 0,
				'cls_good' => 0,
				'cls_ni'   => 0,
				'cls_poor' => 0,
			);
		}

		return array(
			'lcp_good' => (int) ( $row['lcp_good'] ?? 0 ),
			'lcp_ni'   => (int) ( $row['lcp_ni'] ?? 0 ),
			'lcp_poor' => (int) ( $row['lcp_poor'] ?? 0 ),
			'inp_good' => (int) ( $row['inp_good'] ?? 0 ),
			'inp_ni'   => (int) ( $row['inp_ni'] ?? 0 ),
			'inp_poor' => (int) ( $row['inp_poor'] ?? 0 ),
			'cls_good' => (int) ( $row['cls_good'] ?? 0 ),
			'cls_ni'   => (int) ( $row['cls_ni'] ?? 0 ),
			'cls_poor' => (int) ( $row['cls_poor'] ?? 0 ),
		);
	}

	/**
	 * Categorised vital counts broken down by a dimension. Both $metric and
	 * $dimension are validated against whitelists before delegating to the
	 * query layer.
	 *
	 * @param string $metric    API metric key (one of 'lcp', 'inp', 'cls').
	 * @param string $dimension API dimension key (one of DIM_COLS keys).
	 * @param string $period    One of the supported analytics periods.
	 * @param int    $limit     Maximum rows to return.
	 * @return array<int,array{key:string,good:int,needsImprovement:int,poor:int,total:int}>
	 */
	public function metric_values_by_dim( string $metric, string $dimension, string $period, int $limit ): array {
		if ( ! isset( WebVitalsThresholds::METRIC_THRESHOLDS[ $metric ] ) ) {
			return array();
		}

		$dim_col = self::DIM_COLS[ $dimension ] ?? null;
		if ( null === $dim_col ) {
			return array();
		}

		$good = (float) WebVitalsThresholds::METRIC_THRESHOLDS[ $metric ]['good'];
		$poor = (float) WebVitalsThresholds::METRIC_THRESHOLDS[ $metric ]['poor'];

		return $this->query_metric_values_by_dim( $metric, $good, $poor, $dim_col, $period, max( 1, $limit ) );
	}

	/**
	 * All LCP values per period bucket, pre-sorted ASC — for PHP-side percentile
	 * computation in the service layer.
	 *
	 * @param string $period One of the supported analytics periods.
	 * @return array<int,array{period:string,lcp:float}>
	 */
	public function lcp_percentiles_raw( string $period ): array {
		global $wpdb;

		$table      = MetricLog::table();
		$period_sql = TimeSeriesHelper::period_sql( 'created_at', $period );
		$start_sql  = TimeSeriesHelper::start_sql( $period );

		$sql = Sql::prepare(
			'SELECT ' . $period_sql . ' AS period, `lcp`'
			. ' FROM %i'
			. ' WHERE ' . BlogScope::report_where()
			. ' AND `created_at` >= ' . $start_sql
			. ' AND `lcp` IS NOT NULL AND `lcp` > 0'
			. ' ORDER BY period ASC, `lcp` ASC',
			$table
		);

		return array_map(
			static function ( array $row ) use ( $period ): array {
				return array(
					'period' => TimeSeriesHelper::format_period( $row['period'], $period ),
					'lcp'    => (float) $row['lcp'],
				);
			},
			$wpdb->get_results( $sql, ARRAY_A ) ?? array()
		);
	}

	/**
	 * Average LCP grouped by LCP element, ordered by hit count descending.
	 *
	 * @param string $period One of the supported analytics periods.
	 * @param int    $limit  Maximum rows to return.
	 * @return array<int,array{element:string,avg_lcp:float,counts:int}>
	 */
	public function lcp_by_elements( string $period, int $limit ): array {
		global $wpdb;

		$table     = MetricLog::table();
		$start_sql = TimeSeriesHelper::start_sql( $period );

		$sql = Sql::prepare(
			'SELECT `lcp_element` AS element,'
			. ' AVG(`lcp`) AS avg_lcp,'
			. ' COUNT(*) AS counts'
			. ' FROM %i'
			. ' WHERE ' . BlogScope::report_where()
			. ' AND `created_at` >= ' . $start_sql
			. ' AND `lcp_element` IS NOT NULL AND `lcp_element` != %s'
			. ' AND `lcp` IS NOT NULL AND `lcp` > 0'
			. ' GROUP BY element'
			. ' ORDER BY counts DESC'
			. ' LIMIT %d',
			$table,
			'',
			max( 1, $limit )
		);

		return array_map(
			static function ( array $row ): array {
				return array(
					'element' => (string) $row['element'],
					'avg_lcp' => (float) $row['avg_lcp'],
					'counts'  => (int) $row['counts'],
				);
			},
			$wpdb->get_results( $sql, ARRAY_A ) ?? array()
		);
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/** Clamp a requested delete size to the per-statement safety bound. */
	private static function delete_limit( int $rows ): int {
		return min( self::MAX_DELETE_ROWS, max( 0, $rows ) );
	}

	/**
	 * INSERT IGNORE a stub row for the given request_id so subsequent UPDATE
	 * calls have a row to target.
	 *
	 * The created_at column is written as UTC via current_time( 'mysql', true ) —
	 * NOT the MySQL DEFAULT CURRENT_TIMESTAMP / NOW(), which would store
	 * server-local time. TimeSeriesHelper bucketing and request_logs
	 * (RequestLogsRepository) both assume UTC; mixing in local time skews every
	 * period filter.
	 *
	 * The owner is the blog that answered the beacon, which is the blog that served
	 * the page. `request_id` is the primary key on its own — a client-generated UUID
	 * is unique across the network in practice — so `INSERT IGNORE` keeps the first
	 * writer's owner and {@see update_fields()} is what stops the id from becoming a
	 * cross-blog handle.
	 */
	private function ensure_row( string $request_id ): void {
		global $wpdb;

		// Same trade-off as the request log's insert: a beacon whose blog did not resolve is
		// dropped rather than stored under owner `0`, where no report would read it and no
		// blog's deletion would remove it. The route answers 204 either way.
		if ( ! BlogScope::resolved() ) {
			Logger::log_warning( 'RUM row dropped: no owning blog resolved for this request.' );

			return;
		}

		$sql = Sql::prepare(
			'INSERT IGNORE INTO %i (`request_id`, ' . BlogScope::column() . ', `created_at`) VALUES (UNHEX(%s), %d, %s)',
			MetricLog::table(),
			$request_id,
			BlogScope::current(),
			current_time( 'mysql', true )
		);

		$wpdb->query( $sql );
	}

	/**
	 * Partial UPDATE for any set of fields on an existing row.
	 *
	 * Scoped to the current blog, and that is a boundary rather than a formality: the
	 * `request_id` arrives from an unauthenticated browser on a public route, so
	 * without the predicate a beacon replayed against another blog would overwrite
	 * that blog's row. With it the update matches nothing and the sample is dropped,
	 * which is the right outcome for a mismatched pair.
	 *
	 * {@see BlogScope::where()} and never `report_where()`: this is the request path, where
	 * there is no admin and nothing to report. The reads below take the other one.
	 *
	 * @param string               $request_id UUID string.
	 * @param array<string,mixed>  $data        Column → value pairs.
	 * @param array<int,string>    $formats     wpdb format per $data entry.
	 * @phpstan-param array<literal-string, mixed> $data
	 * @phpstan-param array<int, literal-string> $formats
	 */
	private function update_fields( string $request_id, array $data, array $formats ): void {
		global $wpdb;

		$set_clauses = array();
		$values      = array();
		$i           = 0;

		foreach ( $data as $col => $val ) {
			if ( null !== $val ) {
				$set_clauses[] = '`' . $col . '` = ' . $formats[ $i ];
				$values[]      = $val;
			}
			++$i;
		}

		if ( empty( $set_clauses ) ) {
			return;
		}

		$values[] = $request_id;

		$sql = Sql::prepare(
			'UPDATE %i SET ' . implode( ', ', $set_clauses )
			. ' WHERE ' . BlogScope::where() . ' AND `request_id` = UNHEX(%s)',
			array_merge( array( MetricLog::table() ), $values )
		);

		$wpdb->query( $sql );
	}

	/**
	 * Top-N rows for a whitelisted dimension column, with request count and
	 * average page load time.
	 *
	 * @param string $period  One of the supported analytics periods.
	 * @param string $dim_col Physical column name — whitelisted by the caller.
	 * @param int    $limit   Maximum rows to return.
	 * @return array<int,array{label:string,count:int,load_time:float}>
	 */
	private function top_with_avg_load( string $period, string $dim_col, int $limit ): array {
		global $wpdb;

		$table     = MetricLog::table();
		$start_sql = TimeSeriesHelper::start_sql( $period );

		$sql = Sql::prepare(
			'SELECT %i AS label,'
			. ' COUNT(*) AS count,'
			. ' COALESCE(AVG(`page_load_time`), 0) AS load_time'
			. ' FROM %i'
			. ' WHERE ' . BlogScope::report_where()
			. ' AND `created_at` >= ' . $start_sql
			. " AND %i != ''"
			. ' GROUP BY label'
			. ' ORDER BY count DESC'
			. ' LIMIT %d',
			$dim_col,
			$table,
			$dim_col,
			$limit
		);

		return array_map(
			static function ( array $row ): array {
				return array(
					'label'     => (string) $row['label'],
					'count'     => (int) $row['count'],
					'load_time' => (float) $row['load_time'],
				);
			},
			$wpdb->get_results( $sql, ARRAY_A ) ?? array()
		);
	}

	/**
	 * Categorised vital counts broken down by a dimension column. Both
	 * $metric_col and $dim_col are whitelisted by the caller.
	 *
	 * @param string $metric_col      Physical column name for the vital metric.
	 * @param float  $good_threshold  Upper bound (inclusive) for "good" category.
	 * @param float  $poor_threshold  Upper bound (inclusive) for "needs improvement" category.
	 * @param string $dim_col         Physical column name for the grouping dimension.
	 * @param string $period          One of the supported analytics periods.
	 * @param int    $limit           Maximum rows to return.
	 * @return array<int,array{key:string,good:int,needsImprovement:int,poor:int,total:int}>
	 */
	private function query_metric_values_by_dim(
		string $metric_col,
		float $good_threshold,
		float $poor_threshold,
		string $dim_col,
		string $period,
		int $limit
	): array {
		global $wpdb;

		$table     = MetricLog::table();
		$start_sql = TimeSeriesHelper::start_sql( $period );

		// $metric_col is whitelisted to 'lcp'/'inp'/'cls' by the caller and bound with %i.
		$sql = Sql::prepare(
			'SELECT %i AS `key`,'
			. ' SUM(%i >= 0 AND %i <= %f) AS `good`,'
			. ' SUM(%i > %f AND %i <= %f) AS `needsImprovement`,'
			. ' SUM(%i > %f) AS `poor`,'
			. ' SUM(%i >= 0) AS `total`'
			. ' FROM %i'
			. ' WHERE ' . BlogScope::report_where()
			. ' AND `created_at` >= ' . $start_sql
			. ' AND %i IS NOT NULL'
			. " AND %i != ''"
			. ' GROUP BY `key`'
			. ' ORDER BY `total` DESC'
			. ' LIMIT %d',
			$dim_col,
			$metric_col,
			$metric_col,
			$good_threshold,
			$metric_col,
			$good_threshold,
			$metric_col,
			$poor_threshold,
			$metric_col,
			$poor_threshold,
			$metric_col,
			$table,
			$metric_col,
			$dim_col,
			$limit
		);

		return array_map(
			static function ( array $row ): array {
				return array(
					'key'              => (string) $row['key'],
					'good'             => (int) ( $row['good'] ?? 0 ),
					'needsImprovement' => (int) ( $row['needsImprovement'] ?? 0 ),
					'poor'             => (int) ( $row['poor'] ?? 0 ),
					'total'            => (int) ( $row['total'] ?? 0 ),
				);
			},
			$wpdb->get_results( $sql, ARRAY_A ) ?? array()
		);
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
