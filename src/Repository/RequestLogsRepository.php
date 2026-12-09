<?php
namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TableMaintenance;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

class RequestLogsRepository {

	private const MAX_UNSIGNED_INT = 4294967295;

	/**
	 * Hard bound on the rows any one retention `DELETE` here may remove.
	 *
	 * The second of two layers. The service picks the batch size it wants
	 * ({@see \Durabl\Plugin\Service\RequestLogsService::DELETE_BATCH_SIZE}); this one
	 * exists so that a caller computing a bound from a row count — which is exactly how a
	 * statement here came to carry `LIMIT 6472333`, delete 6.5 M rows in one transaction and
	 * hold up every request's log insert behind it — cannot put an unbounded delete back on
	 * this table. Same figure and same shape as the sibling shared log's
	 * {@see \Durabl\Plugin\Repository\MetricLogRepository}.
	 *
	 * **Public because the batch loop has to know it**, not as an invitation to tune it from
	 * outside. The loop ends a pass when a statement comes back short, reading that as
	 * "nothing older is left"; a caller asking for more than this clamp would get a short
	 * answer from every batch and stop after the first, one rule silently unenforced and a
	 * misleading log line to show for it. Two constants at the same figure cannot guarantee
	 * that on their own — the caller takes the lower of the two.
	 */
	public const MAX_DELETE_ROWS = 10000;

	/**
	 * How long Clear log's `TRUNCATE` may wait for the table's metadata lock: below the
	 * nightly `OPTIMIZE`'s 10 seconds, since an administrator's click, not a quiet hour,
	 * decides when it runs.
	 */
	private const TRUNCATE_LOCK_WAIT_SECONDS = 3;

	public static function table(): string {
		return Tables::name( Tables::REQUEST_LOGS );
	}

	// `sent_mime_type` / `request_type` are rollup-only metadata. Keep them out of
	// the paginated Live Traffic payload until a UI/API consumer needs them.
	private const SELECT_COLUMNS = '`id`, `created_at`, `ip`, `country`, `host`, `method`, `path`, `uri`, `query_string`,
		`user_agent`, `crawler_code`, `referer`, `http_version`, `mime_type`, `x_forwarded_for`,
		`bytes_in`, `bytes_out`, `response_status`, `anomaly_score`,
		`system_type`, `details`, `user_id`, `username`,
		`x_requested_with`, `browser`, `os`, `device_type`, `ssl_protocol`';

	public const GROUP_IP                   = 'ip';
	public const GROUP_COUNTRY              = 'country';
	public const GROUP_URI                  = 'uri';
	public const GROUP_SYSTEM_TYPE          = 'system_type';
	public const GROUP_HTTP_RESPONSE_STATUS = 'response_status';

	public const GROUPS = array(
		self::GROUP_IP,
		self::GROUP_COUNTRY,
		self::GROUP_URI,
		self::GROUP_SYSTEM_TYPE,
		self::GROUP_HTTP_RESPONSE_STATUS,
	);

	private const GROUP_COLUMN_MAP = array(
		self::GROUP_IP                   => '`ip`',
		self::GROUP_COUNTRY              => '`country`',
		self::GROUP_URI                  => '`uri`',
		self::GROUP_SYSTEM_TYPE          => '`system_type`',
		self::GROUP_HTTP_RESPONSE_STATUS => '`response_status`',
	);


	/**
	 * Insert one row representing a single HTTP request.
	 *
	 * @param array<string,mixed> $data Keys: ip, country, asn, asn_organization, host,
	 *                                  method, path, uri,
	 *                                  query_string, user_agent, referer, http_version,
	 *                                  mime_type, sent_mime_type, request_type,
	 *                                  x_forwarded_for, bytes_in, bytes_out, response_status,
	 *                                  anomaly_score, system_type, details, user_id,
	 *                                  username, browser, os, device_type, ssl_protocol.
	 *
	 * @return int|null The generated `id`, or null if the insert failed.
	 */
	public function insert( array $data ): ?int {
		global $wpdb;

		// `id` is omitted on purpose: it is an AUTO_INCREMENT key (Migration0003),
		// and supplying a value would defeat the point of it.
		$row = array(
			'created_at'       => current_time( 'mysql', true ),
			'ip'               => self::str( $data['ip'] ?? '', 45 ),
			'country'          => self::str( $data['country'] ?? '', 2 ),
			'asn'              => max( 0, (int) ( $data['asn'] ?? 0 ) ),
			'asn_organization' => self::str( $data['asn_organization'] ?? '', 255 ),
			'host'             => self::str( $data['host'] ?? '', 255 ),
			'method'           => self::str( $data['method'] ?? '', 10 ),
			'path'             => self::str( $data['path'] ?? '', 500 ),
			'uri'              => self::str( $data['uri'] ?? '', 2000 ),
			'query_string'     => self::null_or_str( $data['query_string'] ?? null ),
			'user_agent'       => self::str( $data['user_agent'] ?? '', 500 ),
			'crawler_code'     => self::null_or_str( $data['crawler_code'] ?? null ),
			'referer'          => self::str( $data['referer'] ?? '', 500 ),
			'http_version'     => self::str( $data['http_version'] ?? '', 16 ),
			'mime_type'        => self::str( $data['mime_type'] ?? '', 64 ),
			'sent_mime_type'   => self::str( $data['sent_mime_type'] ?? '', 64 ),
			'request_type'     => self::str( $data['request_type'] ?? '', 8 ),
			'x_forwarded_for'  => self::str( $data['x_forwarded_for'] ?? '', 255 ),
			'x_requested_with' => self::str( $data['x_requested_with'] ?? '', 64 ),
			'bytes_in'         => max( 0, (int) ( $data['bytes_in'] ?? 0 ) ),
			'bytes_out'        => min( self::MAX_UNSIGNED_INT, max( 0, (int) ( $data['bytes_out'] ?? 0 ) ) ),
			'response_status'  => max( 0, (int) ( $data['response_status'] ?? 0 ) ),
			'anomaly_score'    => max( 0, (int) ( $data['anomaly_score'] ?? 0 ) ),
			'system_type'      => self::str( $data['system_type'] ?? 'proxy', 64 ),
			'details'          => self::encode_details( $data['details'] ?? null ),
			'user_id'          => self::null_or_int( $data['user_id'] ?? null ),
			'username'         => self::null_or_str( $data['username'] ?? null ),
			'browser'          => self::str( $data['browser'] ?? 'unknown', 32 ),
			'os'               => self::str( $data['os'] ?? 'unknown', 32 ),
			'device_type'      => self::str( $data['device_type'] ?? 'unknown', 16 ),
			'ssl_protocol'     => self::str( $data['ssl_protocol'] ?? '', 16 ),
		);

		// No owner, no row. This runs in a shutdown handler, so raising here would surface as
		// a fatal on a page that had already been served — and one log line lost to an
		// unresolved blog costs less than a row no report can read and no purge removes
		// ({@see BlogScope::resolved()}).
		if ( ! BlogScope::resolved() ) {
			Logger::log_warning( 'Request log row dropped: no owning blog resolved for this request.' );

			return null;
		}

		// Owner column first, so `$formats` below stays column-order-matched from the top.
		$row = BlogScope::row() + $row;

		// Column-order-matched formats. `$wpdb->insert()` emits a literal NULL
		// for any null value regardless of the format, which is what we want
		// for `details` (JSON), `query_string`, `user_id`, `username`.
		$formats = array(
			BlogScope::FORMAT, // blog_id
			'%s', // created_at
			'%s', // ip
			'%s', // country
			'%d', // asn
			'%s', // asn_organization
			'%s', // host
			'%s', // method
			'%s', // path
			'%s', // uri
			'%s', // query_string
			'%s', // user_agent
			'%s', // crawler_code
			'%s', // referer
			'%s', // http_version
			'%s', // mime_type
			'%s', // sent_mime_type
			'%s', // request_type
			'%s', // x_forwarded_for
			'%s', // x_requested_with
			'%d', // bytes_in
			'%d', // bytes_out
			'%d', // response_status
			'%d', // anomaly_score
			'%s', // system_type
			'%s', // details
			'%d', // user_id
			'%s', // username
			'%s', // browser
			'%s', // os
			'%s', // device_type
			'%s', // ssl_protocol
		);

		$suppress = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert( self::table(), $row, $formats );
		$wpdb->suppress_errors( $suppress );

		if ( false === $ok ) {
			if ( ! empty( $wpdb->last_error ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'Durabl: request_logs insert failed: ' . Redactor::redact_text( (string) $wpdb->last_error ) );
			}
			return null;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Exact `COUNT(*)` over the whole table, or null when the statement failed.
	 *
	 * The measurement half of the count trim; {@see self::delete_oldest()} is the other.
	 * They used to be one method, and fusing them is what made the delete unbounded: the
	 * overflow the count produced *was* the `LIMIT`. Split, the count answers a question and
	 * the service decides how much work one run may do with the answer
	 * ({@see \Durabl\Plugin\Service\RequestLogsService::purge_excess()}).
	 *
	 * Exact rather than `information_schema.TABLE_ROWS`, whose InnoDB estimate can be off by
	 * an order of magnitude — the same reason {@see TableMaintenance::count_rows()}
	 * gives. It is O(rows), but at steady state the table holds at most the budget, so it
	 * scans the cap; it is only expensive while the table is far over it, which is the state
	 * the batched delete exists to end.
	 *
	 * **No owner predicate** — the budget is a size limit on the shared table, so the trim
	 * measures all of it. Which owners the answer is then divided between is the service's
	 * business; see {@see self::counts_by_blog()} for the per-owner form.
	 */
	public function count_rows(): ?int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var( Sql::prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return null === $count ? null : max( 0, (int) $count );
	}

	/**
	 * Empty the whole table at once. False when the server refused it (no DROP
	 * privilege) or another statement held the table past the lock wait; the caller
	 * then deletes in batches.
	 *
	 * The wait is bounded ({@see TableMaintenance::with_lock_wait_timeout()}) because
	 * every page's log insert queues behind a `TRUNCATE` waiting for its lock — behind
	 * the nightly `OPTIMIZE`, say — so the bound is how long a page can stall.
	 */
	public function truncate(): bool {
		global $wpdb;

		// Prepared here, not in the closure: this method is the one `BlogScopeCoverageTest`
		// exempts for naming the whole table, and the closure only has to run the statement.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$statement = Sql::prepare( 'TRUNCATE TABLE %i', self::table() );

		$truncated = TableMaintenance::with_lock_wait_timeout(
			self::TRUNCATE_LOCK_WAIT_SECONDS,
			static function () use ( $wpdb, $statement ): bool {
				return false !== $wpdb->query( $statement );
			}
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( true !== $truncated ) {
			self::log_statement_failure( 'Clearing the log' );
			return false;
		}

		return true;
	}

	/**
	 * Delete at most $rows of the table's oldest rows, by `created_at`.
	 *
	 * **No `blog_id` predicate, by design** — this is the statement for the case where there
	 * is nothing to divide: a single-site install, or a network where one blog is the table's
	 * only owner. There the whole budget is that blog's, so the table's oldest rows *are*
	 * that blog's oldest rows. With two owners it stops being correct: see
	 * {@see \Durabl\Plugin\Service\RequestLogsService::purge_excess()}, which measures
	 * per blog ({@see self::counts_by_blog()}) and deletes per blog
	 * ({@see self::delete_oldest_for_blog()}) so the busiest blog cannot evict a quiet
	 * neighbour's history. How the budget divides is policy and lives with the service; this
	 * file only ever measures and deletes.
	 *
	 * A **second** condition on reaching this statement, and the service is where it is
	 * enforced: the whole table has to belong to this network. Owning no owner predicate at
	 * all, it would otherwise meet one network's budget out of another's oldest rows on the
	 * installations that share the table between networks.
	 *
	 * `created_at` leads three of this table's keys ({@see \Durabl\Plugin\Migration\Migration0003CreateRequestLogs}),
	 * so the ordering needs no index of its own and each batch resumes where the last one
	 * stopped — the rows it removed are gone, so the next scan starts past them.
	 *
	 * @param  int         $rows  Upper bound on rows to delete; clamped to
	 *                            {@see self::MAX_DELETE_ROWS}, and below 1 nothing is issued.
	 * @param  string|null $floor UTC `Y-m-d H:i:s` the delete must stay below — the rollup's
	 *                            fold horizon, so a burst is not aggregated away before it is
	 *                            folded ({@see \Durabl\Plugin\Tools\Analytics\Rollup\RollupWatermarks}).
	 *                            Null trims without that restraint, which is what a stalled or
	 *                            never-run rollup gets.
	 * @return int|null Rows deleted, or null when the statement failed — the caller has to be
	 *                  able to tell "nothing left to delete" from "the delete did not run".
	 */
	public function delete_oldest( int $rows, ?string $floor = null ): ?int {
		global $wpdb;

		$rows = self::delete_limit( $rows );
		if ( 0 === $rows ) {
			return 0;
		}

		$table = self::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$res = null === $floor
			? $wpdb->query(
				Sql::prepare( 'DELETE FROM %i ORDER BY `created_at` LIMIT %d', $table, $rows )
			)
			: $wpdb->query(
				Sql::prepare(
					'DELETE FROM %i WHERE `created_at` < %s ORDER BY `created_at` LIMIT %d',
					$table,
					$floor,
					$rows
				)
			);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

		if ( false === $res ) {
			self::log_statement_failure( 'A retention delete' );

			return null;
		}

		return (int) $res;
	}

	/**
	 * Say once, here, why a statement did not run.
	 *
	 * This layer owns `$wpdb`, so this is where the driver's message is available and where
	 * it gets redacted — it can quote the failing statement and the schema name, and no log
	 * line of this plugin may carry either. The batch loop upstream only has to stop.
	 *
	 * The caller names itself because the line is read by someone sent to it: both privacy
	 * responses tell the administrator processing the request to look in the error log, and
	 * a line calling either a *retention* delete points them at the wrong subsystem.
	 *
	 * @param string $caller What failed, as the sentence's subject.
	 */
	private static function log_statement_failure( string $caller ): void {
		global $wpdb;

		Logger::log_error(
			'[request_logs] ' . $caller . ' failed; this run stops here.',
			array( 'error' => TableMaintenance::redact( (string) $wpdb->last_error ) )
		);
	}

	/** Every retention delete's `LIMIT`, clamped. Nothing here may exceed one batch. */
	private static function delete_limit( int $rows ): int {
		return min( self::MAX_DELETE_ROWS, max( 0, $rows ) );
	}

	/**
	 * Rows held per owning blog — the measurement the fair-share trim divides.
	 *
	 * Costs what the trim's `COUNT(*)` already cost: InnoDB answers both by scanning the
	 * narrowest secondary index, and grouping adds one accumulator per blog in memory,
	 * not another pass. `blog_id` is not the leading column of any key, so there is no
	 * cheaper form of this question — and no reason to want one, since it replaces the
	 * count rather than joining it.
	 *
	 * Blogs holding no rows are simply absent: they claim nothing from the budget, and
	 * the water-filling division would hand their share away regardless
	 * ({@see \Durabl\Plugin\RequestLog\LogBudget::shares()}).
	 *
	 * @return array<int,int> `blog_id => rows`, largest first.
	 */
	public function counts_by_blog(): array {
		global $wpdb;

		$column = BlogScope::column();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . $column . ' AS `owner`, COUNT(*) AS `held` FROM %i GROUP BY ' . $column . ' ORDER BY `held` DESC',
				self::table()
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$counts = array();

		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['owner'] ] = (int) $row['held'];
		}

		return $counts;
	}

	/**
	 * Delete at most $rows of one blog's oldest rows.
	 *
	 * The predicate names an explicit blog rather than {@see BlogScope::where()}: the trim
	 * runs on behalf of the network, enforcing a budget over every owner, and the blog whose
	 * rows have to go is rarely the one serving the request that triggered the cron. That is
	 * also why the bound comes from the caller — the division is one decision over all owners
	 * at once, not a per-blog measurement.
	 *
	 * `created_at` leads `idx_created_blog_ip`, so the delete walks the log from its oldest
	 * end and stops after $rows rows of this blog, with `blog_id` tested in the index as it
	 * goes. **Successive batches do not resume where the last one stopped** — that is the
	 * blog-blind statement's property ({@see self::delete_oldest()}), not this one's: only
	 * this blog's rows leave, so every batch re-walks the entries of the blogs that are *not*
	 * being trimmed before it reaches the ones that are. Worst case is a blog whose rows are
	 * newer than its neighbours', where each batch skips their whole history again. The skip
	 * is index-only and the run's bound caps how often it can happen
	 * ({@see \Durabl\Plugin\RequestLog\RetentionBudget}), which is what keeps this a
	 * cost rather than a problem — and a cursor is not the cheap answer it looks like:
	 * `DELETE` does not report the row it stopped at, so finding it takes another statement
	 * over the same skipped prefix.
	 *
	 * The floor is that blog's own fold horizon, not the network's: one blog's stalled rollup
	 * must not hold another's rows in the shared table.
	 *
	 * @param  int         $blog_id Owner whose rows to trim.
	 * @param  int         $rows    Upper bound on rows to delete; clamped to
	 *                              {@see self::MAX_DELETE_ROWS}, and below 1 nothing is issued.
	 * @param  string|null $floor   UTC `Y-m-d H:i:s` the delete must stay below; see
	 *                              {@see self::delete_oldest()}.
	 * @return int|null Rows deleted, or null when the statement failed.
	 */
	public function delete_oldest_for_blog( int $blog_id, int $rows, ?string $floor = null ): ?int {
		global $wpdb;

		$rows = self::delete_limit( $rows );
		if ( 0 === $rows ) {
			return 0;
		}

		$owner = BlogScope::column() . ' = %d';

		// Two whole statements rather than one assembled from parts, so the placeholders and
		// the arguments read together at each call. The count sniff still cannot see through
		// the concatenated owner fragment, hence the exemption — the counts are right.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql = null === $floor
			? Sql::prepare(
				'DELETE FROM %i WHERE ' . $owner . ' ORDER BY `created_at` LIMIT %d',
				self::table(),
				$blog_id,
				$rows
			)
			: Sql::prepare(
				'DELETE FROM %i WHERE ' . $owner . ' AND `created_at` < %s ORDER BY `created_at` LIMIT %d',
				self::table(),
				$blog_id,
				$floor,
				$rows
			);

		$res = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( false === $res ) {
			self::log_statement_failure( 'A retention delete' );

			return null;
		}

		return (int) $res;
	}

	/**
	 * Paginated listing with simple filters.
	 *
	 * @param array<string,mixed> $filters Keys: system_type, exclude_system_type, ip, country, method, url,
	 *                                    referer, user_agent, username, user_id,
	 *                                    response_status, since, until,
	 *                                    security_only, action, owasp_rule_id.
	 * @return array{data:array<int,array<string,mixed>>, total:int}
	 */
	public function find_all( array $filters, int $page, int $per_page ): array {
		global $wpdb;

		$offset = max( 0, ( $page - 1 ) * $per_page );

		[ $where_sql, $params ] = $this->build_where( $filters );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count_sql = Sql::prepare( 'SELECT COUNT(*) FROM %i' . $where_sql, ...$params );
		$total     = (int) $wpdb->get_var( $count_sql );

		$items_params = array_merge( $params, array( $per_page, $offset ) );
		$items_sql    = Sql::prepare(
			'SELECT ' . self::SELECT_COLUMNS . ' FROM %i' . $where_sql . ' ORDER BY `created_at` DESC LIMIT %d OFFSET %d',
			...$items_params
		);
		$rows         = $wpdb->get_results( $items_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'data'  => array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * Aggregated listing grouped by one column. Returns one row per distinct
	 * value of the group column with counters and totals. Ordered by request
	 * count descending.
	 *
	 * @param array<string,mixed> $filters Same filters as find_all().
	 * @return array{data:array<int,array<string,mixed>>, total:int}
	 */
	public function find_grouped( array $filters, string $group_by, int $page, int $per_page ): array {
		global $wpdb;

		if ( ! isset( self::GROUP_COLUMN_MAP[ $group_by ] ) ) {
			return array(
				'data'  => array(),
				'total' => 0,
			);
		}

		$offset    = max( 0, ( $page - 1 ) * $per_page );
		$group_col = self::GROUP_COLUMN_MAP[ $group_by ];

		[ $where_sql, $params ] = $this->build_where( $filters );

		$proxy        = RequestLogType::SYSTEM_TYPE_PROXY;
		$challenge_in = implode( ', ', array_fill( 0, count( RequestLogType::SYSTEM_TYPES_CHALLENGE ), '%s' ) );

		$select_sql = 'SELECT ' . $group_col . ' AS group_value,'
			. ' COUNT(*) AS requests,'
			. ' SUM(`system_type` = %s) AS proxied,'
			. ' SUM(`system_type` != %s AND `system_type` NOT IN (' . $challenge_in . ')) AS blocked,'
			. ' SUM(`system_type` IN (' . $challenge_in . ')) AS challenged,'
			. ' SUM(`bytes_out`) AS bytes_out,'
			. ' MAX(`created_at`) AS last_seen';

		$select_params = array_merge(
			array( $proxy, $proxy ),
			RequestLogType::SYSTEM_TYPES_CHALLENGE,
			RequestLogType::SYSTEM_TYPES_CHALLENGE
		);

		$group_sql = ' GROUP BY ' . $group_col;
		$order_sql = ' ORDER BY requests DESC';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count_sql = Sql::prepare(
			'SELECT COUNT(*) FROM ( SELECT ' . $group_col . ' FROM %i' . $where_sql . $group_sql . ' ) AS t',
			...$params
		);
		$total     = (int) $wpdb->get_var( $count_sql );

		$items_params = array_merge( $select_params, $params, array( $per_page, $offset ) );
		$items_sql    = Sql::prepare(
			$select_sql . ' FROM %i' . $where_sql . $group_sql . $order_sql . ' LIMIT %d OFFSET %d',
			...$items_params
		);
		$rows         = $wpdb->get_results( $items_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$rows = is_array( $rows ) ? $rows : array();
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_by'    => $group_by,
				'group_value' => null !== $row['group_value'] ? (string) $row['group_value'] : '',
				'requests'    => (int) $row['requests'],
				'proxied'     => (int) $row['proxied'],
				'blocked'     => (int) $row['blocked'],
				'challenged'  => (int) $row['challenged'],
				'bytes_out'   => (int) $row['bytes_out'],
				'last_seen'   => null !== $row['last_seen'] ? (string) $row['last_seen'] : null,
			);
		}

		return array(
			'data'  => $data,
			'total' => $total,
		);
	}

	/**
	 * Grouped blocked requests in `[$since, $until)` at installation reach, for the
	 * attack-threshold summary. `null` when either query failed.
	 *
	 * @return array{data:array<int,array{group_by:string,group_value:string,requests:int}>,total:int}|null
	 */
	public function find_blocked_grouped( int $since, int $until, string $group_by, int $limit, string $exclude_system_type = '' ): ?array {
		global $wpdb;

		if ( ! isset( self::GROUP_COLUMN_MAP[ $group_by ] ) ) {
			return array(
				'data'  => array(),
				'total' => 0,
			);
		}

		[ $from_sql, $params ] = self::installation_from( $since, $until, $exclude_system_type );
		$group_col             = self::GROUP_COLUMN_MAP[ $group_by ];
		$group_sql             = ' GROUP BY ' . $group_col;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(*) FROM ( SELECT ' . $group_col . $from_sql . $group_sql . ' ) AS t',
				...$params
			)
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_report_failure( 'Blocked groups' );
			return null;
		}

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . $group_col . ' AS `group_value`, COUNT(*) AS `requests`' . $from_sql . $group_sql . ' ORDER BY `requests` DESC LIMIT %d',
				...array_merge( $params, array( max( 1, $limit ) ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( '' !== $wpdb->last_error ) {
			self::log_report_failure( 'Blocked groups' );
			return null;
		}

		$data = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$data[] = array(
				'group_by'    => $group_by,
				'group_value' => null !== $row['group_value'] ? (string) $row['group_value'] : '',
				'requests'    => (int) $row['requests'],
			);
		}

		return array(
			'data'  => $data,
			'total' => (int) $total,
		);
	}

	/**
	 * The installation reports' figures of blocked requests in `[$since, $until)`: how
	 * many, from how many addresses and from how many countries. Challenges and log-only
	 * matches are not blocks and are not counted. `null` when the query failed.
	 *
	 * @return array{blocked:int,ips:int,countries:int}|null
	 */
	public function blocked_summary( int $since, int $until ): ?array {
		global $wpdb;

		[ $from_sql, $params ] = self::installation_from( $since, $until );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row = $wpdb->get_row(
			Sql::prepare(
				"SELECT COUNT(*) AS `blocked`, COUNT(DISTINCT `ip`) AS `ips`, COUNT(DISTINCT NULLIF(`country`, '')) AS `countries`" . $from_sql,
				...$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( '' !== $wpdb->last_error ) {
			self::log_report_failure( 'Blocked summary' );
			return null;
		}

		$row = is_array( $row ) ? $row : array();

		return array(
			'blocked'   => (int) ( $row['blocked'] ?? 0 ),
			'ips'       => (int) ( $row['ips'] ?? 0 ),
			'countries' => (int) ( $row['countries'] ?? 0 ),
		);
	}

	/**
	 * The installation reports' blocked requests in `[$since, $until)`, newest first, in
	 * the listing's row shape. `null` when the query failed.
	 *
	 * @return array<int,array<string,mixed>>|null
	 */
	public function find_blocked( int $since, int $until, int $limit, string $exclude_system_type = '' ): ?array {
		global $wpdb;

		[ $from_sql, $params ] = self::installation_from( $since, $until, $exclude_system_type );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . self::SELECT_COLUMNS . $from_sql . ' ORDER BY `created_at` DESC, `id` DESC LIMIT %d',
				...array_merge( $params, array( max( 1, $limit ) ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( '' !== $wpdb->last_error ) {
			self::log_report_failure( 'Blocked requests' );
			return null;
		}

		return array_map( array( $this, 'hydrate' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The latest requests logged from `$ip` since `$since`, newest first, across the
	 * installation: time, method, path and response status. `null` when the query failed.
	 *
	 * The range walks `idx_created_blog_ip` backwards and matches the address in the index,
	 * so the walk stops at the limit without a filesort. Ordering by anything beyond
	 * `created_at` would force a filesort of the whole range.
	 *
	 * @return array<int,array{created_at:string,method:string,path:string,response_status:int}>|null
	 */
	public function recent_for_ip( string $ip, int $since, int $limit ): ?array {
		global $wpdb;

		[ $from_sql, $params ] = self::installation_from( null, null );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `created_at`, `method`, `path`, `response_status`' . $from_sql . ' AND `created_at` >= %s AND `ip` = %s ORDER BY `created_at` DESC LIMIT %d',
				...array_merge( $params, array( gmdate( 'Y-m-d H:i:s', $since ), $ip, max( 1, $limit ) ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( '' !== $wpdb->last_error ) {
			self::log_report_failure( 'Recent requests of an address' );
			return null;
		}

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'created_at'      => (string) $row['created_at'],
				'method'          => (string) $row['method'],
				'path'            => (string) $row['path'],
				'response_status' => (int) $row['response_status'],
			);
		}

		return $out;
	}

	/**
	 * The time of the oldest row the installation reports can read (UTC `Y-m-d H:i:s`),
	 * `''` when the log is empty: a window that starts before it is only partly logged.
	 * `null` when the query failed.
	 */
	public function oldest_report_row(): ?string {
		global $wpdb;

		[ $from_sql, $params ] = self::installation_from( null, null );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$oldest = $wpdb->get_var( Sql::prepare( 'SELECT MIN(`created_at`)' . $from_sql, ...$params ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( '' !== $wpdb->last_error ) {
			self::log_report_failure( 'Oldest row' );
			return null;
		}

		return is_string( $oldest ) ? $oldest : '';
	}

	/**
	 * The `FROM … WHERE` of the installation reports and its values: the table, every blog
	 * of this network whichever blog the cron tick that builds the report runs in, and —
	 * given a range — the blocked verdicts in `[$since, $until)`.
	 *
	 * {@see BlogScope::report_where()} widens to the network only for a Network Admin
	 * screen, so a cron tick would read the blog it runs in. An installation report
	 * describes the whole network and is sent to its administrators, never served to a
	 * browser, so it takes the same network reach without the screen's header and
	 * capability check. Like {@see self::build_where()}, the table and the owner predicate
	 * are resolved together.
	 *
	 * @return array{0: string, 1: array<int, string>}
	 * @phpstan-return array{0: literal-string, 1: array<int, string>}
	 */
	private static function installation_from( ?int $since, ?int $until, string $exclude_system_type = '' ): array {
		$sql    = ' FROM %i WHERE ' . BlogScope::installation_where();
		$params = array( self::table() );
		if ( null !== $since && null !== $until ) {
			$placeholders = implode( ', ', array_fill( 0, count( RequestLogType::SYSTEM_TYPES_BLOCK ), '%s' ) );

			$sql   .= ' AND `system_type` IN (' . $placeholders . ') AND `created_at` >= %s AND `created_at` < %s';
			$params = array_merge(
				$params,
				RequestLogType::SYSTEM_TYPES_BLOCK,
				array( gmdate( 'Y-m-d H:i:s', $since ), gmdate( 'Y-m-d H:i:s', $until ) )
			);
		}
		if ( '' !== $exclude_system_type && in_array( $exclude_system_type, RequestLogType::SYSTEM_TYPES, true ) ) {
			$sql     .= ' AND `system_type` <> %s';
			$params[] = $exclude_system_type;
		}

		return array( $sql, $params );
	}

	/**
	 * Logs a refused report read with the server's reason, redacted.
	 *
	 * @param string $what What failed, as the sentence's subject.
	 */
	private static function log_report_failure( string $what ): void {
		global $wpdb;

		Logger::log_error(
			'[request_logs] ' . $what . ' query failed.',
			array( 'error' => TableMaintenance::redact( (string) $wpdb->last_error ) )
		);
	}

	/**
	 * Delete rows older than the cutoff. Used by the cleanup cron.
	 *
	 * Blog-blind for the same reason as {@see delete_oldest()}: age retention is a property of
	 * the shared table, every blog answers to the same cutoff, and `created_at` leads the key
	 * that serves it.
	 *
	 * It does stop at the **network**, and only where there is a second one to stop at
	 * ({@see BlogScope::maintenance_where()}): the cutoff comes from a network option, so
	 * applying it across the installation would let one network's retention delete its
	 * neighbour's history. Residue is still swept — see that predicate for why it is stated as
	 * a complement — and on a single-network installation the fragment is empty.
	 *
	 * **`ORDER BY` is not decoration here.** The cutoff alone bounds nothing: on a first run,
	 * or after the age setting is lowered, everything behind it is one statement's work. With
	 * a `LIMIT` the batches have to take the *oldest* matching rows in turn, or successive
	 * ones would pick arbitrarily inside the range and the caller's "a short batch means
	 * there is nothing left" would stop being true.
	 *
	 * @param  \DateTimeInterface $cutoff Rows strictly older than this go.
	 * @param  int                $rows   Upper bound on rows to delete; clamped to
	 *                                    {@see self::MAX_DELETE_ROWS}, and below 1 nothing is
	 *                                    issued.
	 * @return int|null Rows deleted, or null when the statement failed.
	 */
	public function delete_older_than( \DateTimeInterface $cutoff, int $rows ): ?int {
		global $wpdb;

		$rows = self::delete_limit( $rows );
		if ( 0 === $rows ) {
			return 0;
		}

		$bound = BlogScope::maintenance_where();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql = Sql::prepare(
			'DELETE FROM %i WHERE created_at < %s' . ( '' === $bound ? '' : ' AND ' . $bound )
				. ' ORDER BY `created_at` LIMIT %d',
			self::table(),
			$cutoff->format( 'Y-m-d H:i:s' ),
			$rows
		);
		$res = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( false === $res ) {
			self::log_statement_failure( 'A retention delete' );

			return null;
		}

		return (int) $res;
	}

	/**
	 * One page of a single account's rows, oldest first, for a personal-data export.
	 *
	 * Keyed on `user_id` alone: the recorder writes `username` from the same
	 * `WP_User` and only when `ID > 0` ({@see \Durabl\Plugin\RequestLog\RequestRecorder}),
	 * so the id is the complete key and matching the login as well could only
	 * ever widen the set to a different account that reused the name.
	 *
	 * Bounded by {@see BlogScope::maintenance_where()} — the *delete*-side
	 * predicate — rather than `report_where()`, deliberately and for two reasons:
	 * a subject must be shown exactly the set an erasure would remove, and the
	 * reporting predicate answers "this blog" for a caller with no `X-TM-Scope`
	 * header, which every privacy request is. On multisite that means the whole
	 * network, which is the reach the screen already demands (core maps
	 * `manage_privacy_options` to `manage_network`); on single-site the fragment
	 * is empty and this is simply every row for the account.
	 *
	 * Both forms ride `idx_user_id` ({@see \Durabl\Plugin\Migration\Migration0012RequestLogsUserIndex}),
	 * without which either statement is a full scan of a table budgeted to a
	 * million rows.
	 *
	 * **The cursor is preferred and the offset is a last resort.** Core drives the
	 * exporter by page number, so the caller carries the last id it saw
	 * ({@see \Durabl\Plugin\Admin\PersonalDataRequests}); with it, a page
	 * resumes where the previous one stopped and a retention delete removing this
	 * account's oldest rows mid-export cannot shift the window and skip a row the
	 * subject was owed. Without it the offset form still answers, which keeps the
	 * export finishing instead of looping — but it is not an equivalent: `id` is
	 * `AUTO_INCREMENT`, so nothing written during the export lands before the offset
	 * and the fallback cannot repeat a page; the one divergence is that same trim,
	 * which shifts the rows down so the offset lands past the row it should have taken.
	 * A lost cursor is therefore a silently short export, not a duplicated one.
	 *
	 * It reports a failed statement as **null**, the read-side counterpart of
	 * {@see self::delete_for_user()}'s. `get_results()` cannot do it on its own: it
	 * builds its answer from `$wpdb->last_result`, which is an empty array both for
	 * "no rows" and for a statement the server refused, so a lock-wait timeout, a
	 * deadlock or a crashed table arrives here looking exactly like the last page of
	 * the export — and a short page is what tells the caller it has finished.
	 * `$wpdb->last_error` is the only thing that tells them apart, and it is reliable
	 * because `wpdb::query()` clears it at the start of every statement.
	 *
	 * @param  int $user_id  Account whose rows to read.
	 * @param  int $offset   Rows to skip; used only when $after_id is 0.
	 * @param  int $limit    Rows to return.
	 * @param  int $after_id Resume past this row id; 0 means "no cursor".
	 * @return array<int, array<string, mixed>>|null Raw rows, one per request, or null
	 *                                               when the statement failed.
	 */
	public function find_for_user( int $user_id, int $offset, int $limit, int $after_id = 0 ): ?array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}

		$bound = BlogScope::maintenance_where();
		$owner = '`user_id` = %d' . ( '' === $bound ? '' : ' AND ' . $bound );

		// Two whole statements rather than one assembled from parts, so the placeholders and
		// the arguments read together at each call — the shape delete_oldest() already uses.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql  = $after_id > 0
			? Sql::prepare(
				'SELECT ' . self::SELECT_COLUMNS . ' FROM %i WHERE ' . $owner
					. ' AND `id` > %d ORDER BY `id` ASC LIMIT %d',
				self::table(),
				$user_id,
				$after_id,
				$limit
			)
			: Sql::prepare(
				'SELECT ' . self::SELECT_COLUMNS . ' FROM %i WHERE ' . $owner
					. ' ORDER BY `id` ASC LIMIT %d OFFSET %d',
				self::table(),
				$user_id,
				$limit,
				$offset
			);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Asked of the driver rather than of the value, which cannot answer it; see above.
		if ( '' !== (string) $wpdb->last_error ) {
			self::log_statement_failure( 'A personal-data export read' );

			return null;
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Deletes up to `$limit` of one account's rows, for a personal-data erasure.
	 *
	 * Chunked because a busy account can hold far more rows than one request may
	 * delete, and core drives the eraser in pages; the caller repeats until this
	 * returns 0. Scoped exactly like {@see self::find_for_user()}, so the erasure
	 * removes the set the export reported, and riding the same `idx_user_id`.
	 *
	 * The `LIMIT` goes through {@see self::delete_limit()} like every other delete on
	 * this table: a caller computing a bound from a row count cannot put an unbounded
	 * delete back on it, and a bound below 1 issues no statement at all.
	 *
	 * A deleted account passes `$every_network`: the account was the installation's, so
	 * its rows go on every network, not only the one that deleted it.
	 *
	 * @param  int  $user_id       Account whose rows to delete.
	 * @param  int  $limit         Maximum rows to delete in this call; clamped to
	 *                             {@see self::MAX_DELETE_ROWS}, and below 1 nothing is issued.
	 * @param  bool $every_network Skip the network bound.
	 * @return int|null Rows deleted, or null when the statement failed — the same
	 *                  contract as the three retention deletes, and here it is what
	 *                  keeps a lock-wait timeout from reading as "nothing left to
	 *                  delete", which is the condition that ends core's erasure loop
	 *                  and marks the request complete
	 *                  ({@see \Durabl\Plugin\Admin\PersonalDataRequests::erase()}).
	 */
	public function delete_for_user( int $user_id, int $limit, bool $every_network = false ): ?int {
		global $wpdb;

		$limit = self::delete_limit( $limit );

		if ( $user_id <= 0 || 0 === $limit ) {
			return 0;
		}

		$bound = $every_network ? '' : BlogScope::maintenance_where();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql = Sql::prepare(
			'DELETE FROM %i WHERE `user_id` = %d'
				. ( '' === $bound ? '' : ' AND ' . $bound )
				. ' LIMIT %d',
			self::table(),
			$user_id,
			$limit
		);
		$res = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( false === $res ) {
			self::log_statement_failure( 'A personal-data erasure delete' );

			return null;
		}

		return (int) $res;
	}

	/**
	 * `WHERE` fragment and bound values for both listings, table name included.
	 *
	 * It resolves the table itself rather than taking it from the caller so that the
	 * name and the owner predicate come from one place: a listing cannot name the
	 * shared table without also getting the predicate that says whose rows it may show.
	 *
	 * That predicate is {@see BlogScope::report_where()}: this blog's rows, and every blog's
	 * for the network admin, whose Live Traffic screen configures the log for the whole
	 * network ({@see \Durabl\Plugin\Service\LiveTrafficSettingsService}) and whose
	 * widgets on that same screen already report network-wide. Rows carry `host` and `uri`,
	 * so a mixed listing still says which blog served the request.
	 *
	 * @param array<string,mixed> $filters
	 * @return array{0: string, 1: array<int, mixed>}
	 * @phpstan-return array{0: literal-string, 1: array<int, mixed>}
	 */
	private function build_where( array $filters ): array {
		// Owner first and unconditional — everything below is the caller's filter, this
		// one is the boundary, so `$where` is never empty and `WHERE` is never omitted.
		$where  = array( BlogScope::report_where() );
		$params = array( self::table() );

		if ( ! empty( $filters['security_only'] ) ) {
			$where[] = "(`system_type` <> 'proxy' OR `anomaly_score` > 0)";
		}
		if ( ! empty( $filters['system_type'] ) && in_array( $filters['system_type'], RequestLogType::SYSTEM_TYPES, true ) ) {
			$where[]  = '`system_type` = %s';
			$params[] = $filters['system_type'];
		}
		if ( ! empty( $filters['action'] ) ) {
			if ( 'block' === $filters['action'] ) {
				$placeholders = implode( ', ', array_fill( 0, count( RequestLogType::SYSTEM_TYPES_BLOCK ), '%s' ) );
				$where[]      = '`system_type` IN (' . $placeholders . ')';
				$params       = array_merge( $params, RequestLogType::SYSTEM_TYPES_BLOCK );
			} elseif ( 'challenge' === $filters['action'] ) {
				$placeholders = implode( ', ', array_fill( 0, count( RequestLogType::SYSTEM_TYPES_CHALLENGE ), '%s' ) );
				$where[]      = '`system_type` IN (' . $placeholders . ')';
				$params       = array_merge( $params, RequestLogType::SYSTEM_TYPES_CHALLENGE );
			} elseif ( 'log' === $filters['action'] ) {
				$where[]  = '`system_type` = %s AND `anomaly_score` > 0';
				$params[] = RequestLogType::SYSTEM_TYPE_PROXY;
			}
		}
		if ( ! empty( $filters['exclude_system_type'] ) && in_array( $filters['exclude_system_type'], RequestLogType::SYSTEM_TYPES, true ) ) {
			$where[]  = '`system_type` <> %s';
			$params[] = $filters['exclude_system_type'];
		}
		if ( ! empty( $filters['ip'] ) ) {
			global $wpdb;
			$where[]  = '`ip` LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $filters['ip'] ) . '%';
		}
		if ( ! empty( $filters['country'] ) ) {
			$where[]  = '`country` = %s';
			$params[] = strtoupper( substr( (string) $filters['country'], 0, 2 ) );
		}
		if ( ! empty( $filters['method'] ) ) {
			$where[]  = '`method` = %s';
			$params[] = strtoupper( (string) $filters['method'] );
		}
		if ( ! empty( $filters['url'] ) ) {
			global $wpdb;
			$like     = '%' . $wpdb->esc_like( (string) $filters['url'] ) . '%';
			$where[]  = '(`path` LIKE %s OR `uri` LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}
		if ( ! empty( $filters['referer'] ) ) {
			global $wpdb;
			$where[]  = '`referer` LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $filters['referer'] ) . '%';
		}
		if ( ! empty( $filters['user_agent'] ) ) {
			global $wpdb;
			$where[]  = '`user_agent` LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $filters['user_agent'] ) . '%';
		}
		if ( ! empty( $filters['username'] ) ) {
			global $wpdb;
			$where[]  = '`username` LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $filters['username'] ) . '%';
		}
		if ( isset( $filters['user_id'] ) && '' !== $filters['user_id'] ) {
			$where[]  = '`user_id` = %d';
			$params[] = (int) $filters['user_id'];
		}
		if ( isset( $filters['response_status'] ) && '' !== $filters['response_status'] ) {
			$where[]  = '`response_status` = %d';
			$params[] = (int) $filters['response_status'];
		}
		if ( isset( $filters['owasp_rule_id'] ) && '' !== $filters['owasp_rule_id'] ) {
			$where[]  = "JSON_CONTAINS(`details`, %s, '$.owasp.rules')";
			$params[] = (string) (int) $filters['owasp_rule_id'];
		}
		if ( ! empty( $filters['since'] ) ) {
			$where[]  = '`created_at` >= %s';
			$params[] = self::format_datetime( $filters['since'] );
		}
		if ( ! empty( $filters['until'] ) ) {
			$where[]  = '`created_at` <  %s';
			$params[] = self::format_datetime( $filters['until'] );
		}

		return array( ' WHERE ' . implode( ' AND ', $where ), $params );
	}

	/**
	 * Cast a request log row to the listing's wire shape, `details` decoded.
	 *
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		$details = null;
		if ( ! empty( $row['details'] ) ) {
			$decoded = json_decode( (string) $row['details'], true );
			$details = is_array( $decoded ) ? $decoded : null;
		}

		return array(
			'id'               => (string) $row['id'],
			'created_at'       => (string) $row['created_at'],
			'ip'               => (string) $row['ip'],
			'country'          => (string) $row['country'],
			'host'             => (string) $row['host'],
			'method'           => (string) $row['method'],
			'path'             => (string) $row['path'],
			'uri'              => (string) $row['uri'],
			'query_string'     => null !== $row['query_string'] ? (string) $row['query_string'] : null,
			'user_agent'       => (string) $row['user_agent'],
			'crawler_code'     => null !== $row['crawler_code'] ? (string) $row['crawler_code'] : null,
			'referer'          => (string) $row['referer'],
			'http_version'     => (string) $row['http_version'],
			'mime_type'        => (string) $row['mime_type'],
			'x_forwarded_for'  => (string) $row['x_forwarded_for'],
			'x_requested_with' => (string) $row['x_requested_with'],
			'bytes_in'         => (int) $row['bytes_in'],
			'bytes_out'        => (int) $row['bytes_out'],
			'response_status'  => (int) $row['response_status'],
			'anomaly_score'    => (int) $row['anomaly_score'],
			'system_type'      => (string) $row['system_type'],
			'details'          => $details,
			'user_id'          => null !== $row['user_id'] ? (int) $row['user_id'] : null,
			'username'         => null !== $row['username'] ? (string) $row['username'] : null,
			'browser'          => (string) $row['browser'],
			'os'               => (string) $row['os'],
			'device_type'      => (string) $row['device_type'],
			'ssl_protocol'     => (string) $row['ssl_protocol'],
		);
	}

	/**
	 * A scalar as a string cut to `$max_len` bytes; anything else as `''`.
	 *
	 * @param mixed $value
	 */
	private static function str( $value, int $max_len ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		return Utf8::cut( $value, $max_len );
	}

	/**
	 * A scalar as a string, or null for null, `''` and anything that is not a scalar.
	 *
	 * @param mixed $value
	 */
	private static function null_or_str( $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		$value = is_scalar( $value ) ? (string) $value : '';
		return '' === $value ? null : $value;
	}

	/**
	 * A numeric value as an int, or null for anything else.
	 *
	 * @param mixed $value
	 */
	private static function null_or_int( $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		return is_numeric( $value ) ? (int) $value : null;
	}

	/**
	 * The details payload as stored: a string as it is, anything else JSON-encoded, null when empty.
	 *
	 * @param mixed $details
	 */
	private static function encode_details( $details ): ?string {
		if ( null === $details || '' === $details ) {
			return null;
		}
		if ( is_string( $details ) ) {
			return $details;
		}
		$encoded = wp_json_encode( $details );
		return false === $encoded ? null : $encoded;
	}

	/**
	 * A date filter as a MySQL datetime: a date object, a Unix timestamp or a string as given.
	 *
	 * @param mixed $value
	 */
	private static function format_datetime( $value ): string {
		if ( $value instanceof \DateTimeInterface ) {
			return $value->format( 'Y-m-d H:i:s' );
		}
		if ( is_numeric( $value ) ) {
			return gmdate( 'Y-m-d H:i:s', (int) $value );
		}
		return (string) $value;
	}
}
