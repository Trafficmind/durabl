<?php
namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\MetricLog;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\RequestLogMetrics;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\AiReferralDomains;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\Tools\Analytics\CrawlerDimensions;
use Durabl\Plugin\Tools\Analytics\CrawlerMetrics;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;
use Durabl\Plugin\Tools\Analytics\TrafficMetrics;
use Durabl\Plugin\Tools\Analytics\VisitorSketch;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Write/fold/trim access to the five pre-aggregated traffic tables. Reporting reads
 * live in {@see Query\TrafficAggregateQueries} and {@see Query\TrafficCrawlerQueries}.
 *
 * Four rules everything else depends on:
 *
 * 1. **Buckets are rewritten, never incremented.** Every write is an
 *    `INSERT … ON DUPLICATE KEY UPDATE col = VALUES(col)` over a complete recount, so
 *    a repeated pass is idempotent and a still-open coarse bucket can be refreshed.
 * 2. **A bucket range is replaced, not upserted.** A recomputed bucket's label set can
 *    *shrink*, so the range is cleared for every dimension of the vocabulary before it
 *    is refilled — see {@see self::replace_dimension_ranges()}.
 * 3. **A bucket key never passes through the session timezone.** `FROM_UNIXTIME()` /
 *    `UNIX_TIMESTAMP()` apply it while the columns store UTC, so both are banned. Reads
 *    that shape rows in PHP group by {@see self::bucket_expr()} and carry the bucket as a
 *    UTC epoch (`bucket_ts`) all the way to the writer, which is the only place it becomes
 *    a datetime; writes that keep their rows in the server truncate the stored value's
 *    calendar fields instead ({@see self::bucket_datetime_expr()}). Both are pure
 *    functions of the stored UTC value and produce the same grid.
 * 4. **Only the rollup writes these tables**, one window at a time under
 *    {@see self::acquire_rollup_lock()}. The range clears rely on it: they are scoped by
 *    (resolution, bucket range) and would discard a concurrent writer's rows.
 * 5. **Every grouped statement ends `ORDER BY NULL`.** MariaDB sorts a `GROUP BY` unless
 *    told not to, and nothing here reads its rows in order. A no-op on MySQL 8.
 * 6. **A pass folds one blog, so every source read carries the owner predicate.** The rows
 *    written already do — `blog_id` is part of the aggregate primary keys and
 *    {@see self::insert_select()} puts it first — so an unscoped *read* would not corrupt
 *    another blog's series, it would fold the whole network's traffic into this one's and
 *    report a subsite's dashboard as the network's total. The two statements that stay
 *    network-wide say so in their own docblock: {@see self::delete_older_than()} (retention
 *    belongs to the table) and {@see self::earliest_bucket()} (a floor, and an earlier floor
 *    is free).
 */
class TrafficAggregatesRepository {

	/**
	 * Rows per INSERT statement — one statement spans every dimension of a window, so this
	 * is what bounds statement size. A dimension row binds ~600 bytes of placeholders,
	 * keeping a chunk under 1 MB against the 4 MB `max_allowed_packet` of a frugal host.
	 */
	private const INSERT_CHUNK = 1000;

	/** Rows per DELETE statement in {@see self::delete_older_than()}. */
	private const DELETE_CHUNK = 5000;

	/** Advisory-lock name prefix; see {@see self::acquire_rollup_lock()}. */
	private const ROLLUP_LOCK_PREFIX = 'tm_rollup_';

	/** Aggregate kind => table suffix in {@see Tables}. */
	private const KIND_TABLES = array(
		AnalyticsTier::KIND_TOTALS     => Tables::TRAFFIC_TOTALS,
		AnalyticsTier::KIND_DIMENSIONS => Tables::TRAFFIC_DIMENSIONS,
		AnalyticsTier::KIND_VISITORS   => Tables::TRAFFIC_VISITORS,
		AnalyticsTier::KIND_CRAWLERS   => Tables::TRAFFIC_CRAWLERS,
		AnalyticsTier::KIND_REFERRALS  => Tables::TRAFFIC_REFERRALS,
	);

	/**
	 * `DATE_FORMAT` masks truncating a stored datetime to a bucket start.
	 *
	 * `m5` is deliberately absent: a five-minute bucket is not a format string, and no
	 * server-side write targets one. Asking for it raises rather than silently producing
	 * a minute grid.
	 *
	 * Every percent sign is written doubled: the mask goes into a statement prepared by
	 * `Sql::prepare()`, which turns `%%` back into the single `%` DATE_FORMAT reads.
	 */
	private const BUCKET_DATETIME_MASKS = array(
		AnalyticsTier::RES_M1 => '%%Y-%%m-%%d %%H:%%i:00',
		AnalyticsTier::RES_H1 => '%%Y-%%m-%%d %%H:00:00',
		AnalyticsTier::RES_D1 => '%%Y-%%m-%%d 00:00:00',
	);

	/** Physical table for an aggregate kind; unknown kinds fall back to totals. */
	public static function table_for_kind( string $kind ): string {
		return Tables::name( self::KIND_TABLES[ $kind ] ?? Tables::TRAFFIC_TOTALS );
	}

	public static function table_totals(): string {
		return self::table_for_kind( AnalyticsTier::KIND_TOTALS );
	}

	public static function table_dimensions(): string {
		return self::table_for_kind( AnalyticsTier::KIND_DIMENSIONS );
	}

	public static function table_visitors(): string {
		return self::table_for_kind( AnalyticsTier::KIND_VISITORS );
	}

	public static function table_crawlers(): string {
		return self::table_for_kind( AnalyticsTier::KIND_CRAWLERS );
	}

	/** The per-day distinct-visitor sketches; not an aggregate kind, so no tier ladder. */
	public static function table_visitor_sketches(): string {
		return Tables::name( Tables::TRAFFIC_VISITOR_SKETCHES );
	}

	/** The per-day page-load sums; not an aggregate kind either. */
	public static function table_page_load_days(): string {
		return Tables::name( Tables::TRAFFIC_PAGE_LOAD_DAYS );
	}

	/**
	 * Take the rollup's advisory lock, or report that another writer holds it. Two
	 * concurrent passes rewrite the same ranges and deadlock — see
	 * Tools/Analytics/Rollup/CLAUDE.md.
	 *
	 * Static: the lock belongs to the `$wpdb` connection and dies with it, so a killed
	 * pass cannot wedge the chain. A NULL result (no `GET_LOCK` on the server) counts as
	 * acquired — a rollup that never runs loses history, a deadlock costs one window.
	 *
	 * @param int  $timeout        Seconds to wait; 0 to give up at once.
	 * @param bool $strict_success Require an explicit `1`. Maintenance DDL uses
	 *                             this because running without a lock is unsafe;
	 *                             rollup keeps the legacy NULL-as-acquired fallback
	 *                             because losing the writer loses raw history.
	 */
	public static function acquire_rollup_lock( int $timeout = 0, bool $strict_success = false ): bool {
		global $wpdb;

		$result = $wpdb->get_var(
			Sql::prepare( 'SELECT GET_LOCK(%s, %d)', self::rollup_lock_name(), max( 0, $timeout ) )
		);

		return $strict_success ? '1' === (string) $result : '0' !== (string) $result;
	}

	/** Release the rollup's advisory lock. Harmless when it was never held. */
	public static function release_rollup_lock(): void {
		global $wpdb;

		$wpdb->query( Sql::prepare( 'SELECT RELEASE_LOCK(%s)', self::rollup_lock_name() ) );
	}

	/**
	 * A named lock is scoped to the MySQL *server*, so the name carries the site.
	 *
	 * Still one lock **per blog** now that the aggregate tables are shared across the
	 * network: each blog folds its own rows and clears its own (blog, resolution,
	 * bucket) ranges, so two blogs rolling up at once contend for nothing. The blog id
	 * comes from {@see BlogScope} rather than `$wpdb->prefix` — the prefix no longer
	 * varies per blog for this plugin's tables, so it would collapse every blog's lock
	 * into one and serialise passes that do not overlap.
	 */
	private static function rollup_lock_name(): string {
		global $wpdb;

		$scope = ( defined( 'DB_NAME' ) ? (string) DB_NAME : '' )
			. '|' . $wpdb->base_prefix
			. '|' . BlogScope::current();

		return self::ROLLUP_LOCK_PREFIX . substr( md5( $scope ), 0, 20 );
	}

	// ── Probing the raw log ───────────────────────────────────────────────────────

	/**
	 * Oldest and newest raw row **per blog**, across both inputs — installation-wide on purpose.
	 *
	 * The one read here that is not about the current blog: it answers "who has traffic
	 * nobody folded", which is what {@see \Durabl\Plugin\Tools\Analytics\Rollup\RollupSweeper}
	 * needs before it can fold for a blog whose own WP-Cron never fires. A per-blog probe
	 * cannot answer it — the blog that has to be asked about is precisely the one not
	 * running any code.
	 *
	 * One index scan for the whole network, one scan per source, shaped like the log trim's
	 * `counts_by_blog()`. `BlogScopeCoverageTest` does not report it (the `GROUP BY` names
	 * the owner column through {@see BlogScope::column()}), so `RollupSweeperTest` pins its
	 * shape instead — this must stay unscoped, and a "helpful" predicate would blind the
	 * sweeper to every blog but the one already folding itself.
	 *
	 * @return array<int,array{oldest:string,newest:string}> Keyed by blog, blogs with no
	 *         rows absent.
	 */
	public function raw_span_by_blog(): array {
		global $wpdb;

		$column = BlogScope::column();

		$spans = array();
		foreach ( array( RequestLogsRepository::table(), CrawlEventsRepository::table() ) as $table ) {
			$rows = $wpdb->get_results(
				Sql::prepare(
					'SELECT ' . $column . ' AS `owner`, MIN(`created_at`) AS `oldest`, MAX(`created_at`) AS `newest`'
					. ' FROM %i GROUP BY ' . $column . ' ORDER BY NULL',
					$table
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$owner           = (int) $row['owner'];
				$spans[ $owner ] = array(
					'oldest' => min( $spans[ $owner ]['oldest'] ?? $row['oldest'], $row['oldest'] ),
					'newest' => max( $spans[ $owner ]['newest'] ?? $row['newest'], $row['newest'] ),
				);
			}
		}

		return $spans;
	}

	/**
	 * Oldest `created_at` this blog still has in the raw log — where a first-ever rollup
	 * starts. Asked only while the phase has no watermark, so the index walk the predicate
	 * costs is paid once per tier, not per pass.
	 */
	public function earliest_raw_datetime(): ?string {
		global $wpdb;

		$values = array();
		foreach ( array( RequestLogsRepository::table(), CrawlEventsRepository::table() ) as $table ) {
			$value = $wpdb->get_var(
				Sql::prepare(
					'SELECT MIN(`created_at`) FROM %i WHERE ' . BlogScope::where(),
					$table
				)
			);

			if ( null !== $value ) {
				$values[] = (string) $value;
			}
		}
		$value = empty( $values ) ? null : min( $values );

		return null === $value ? null : (string) $value;
	}

	/**
	 * `created_at` of the oldest row at or after $from, or null when the log holds none.
	 *
	 * Answers both questions a raw window asks about a stretch of history: whether it
	 * holds any rows at all, and where its first one sits. `idx_created_blog_ip` leads with
	 * both columns the predicate names, so it stays an index-only probe and asking costs a
	 * fraction of reading the window.
	 *
	 * **The owner predicate is what keeps a quiet blog cheap.** Answered network-wide, this
	 * would report rows for a window holding only *other* blogs' traffic, and the caller
	 * would read that window through every dimension to write nothing. One walk of a
	 * two-column index run replaces ~20 wide `GROUP BY` scans.
	 *
	 * @param string $from UTC 'Y-m-d H:i:s', inclusive.
	 */
	public function first_raw_datetime_from( string $from ): ?string {
		global $wpdb;

		$values = array();
		foreach ( array( RequestLogsRepository::table(), CrawlEventsRepository::table() ) as $table ) {
			$value = $wpdb->get_var(
				Sql::prepare(
					'SELECT `created_at` FROM %i WHERE `created_at` >= %s AND ' . BlogScope::where()
					. ' ORDER BY `created_at` LIMIT 1',
					$table,
					$from
				)
			);

			if ( null !== $value ) {
				$values[] = (string) $value;
			}
		}
		$value = empty( $values ) ? null : min( $values );

		return null === $value ? null : (string) $value;
	}

	/**
	 * `created_at` of the row $offset places after $from, or null when the log holds
	 * fewer than that from there on.
	 *
	 * This is how the rollup sizes a pass by *rows* instead of by buckets: a window
	 * ending below this value cannot hold more than $offset rows of **this blog**,
	 * whatever the traffic rate was — and this blog's rows are what the pass holds in
	 * memory. `idx_created_blog_ip` keeps it an index-only scan, so measuring costs a
	 * fraction of reading the window it bounds.
	 *
	 * @param string $from   UTC 'Y-m-d H:i:s', inclusive.
	 * @param int    $offset Rows to skip.
	 */
	public function raw_datetime_at_offset( string $from, int $offset ): ?string {
		global $wpdb;

		$values = array();
		foreach ( array( RequestLogsRepository::table(), CrawlEventsRepository::table() ) as $table ) {
			$value = $wpdb->get_var(
				Sql::prepare(
					'SELECT `created_at` FROM %i WHERE `created_at` >= %s AND ' . BlogScope::where()
					. ' ORDER BY `created_at` LIMIT 1 OFFSET %d',
					$table,
					$from,
					max( 0, $offset )
				)
			);

			if ( null !== $value ) {
				$values[] = (string) $value;
			}
		}
		$value = empty( $values ) ? null : min( $values );

		return null === $value ? null : (string) $value;
	}

	/**
	 * Oldest bucket stored for a kind/resolution — of any blog — or null when the tier is
	 * empty.
	 *
	 * A fold with no watermark yet starts here: starting at "now" would park the
	 * watermark ahead of the data and the historical coarse buckets would never be
	 * built — the failure this method exists to prevent.
	 *
	 * **Deliberately blog-blind, and installation-wide with it.** What the caller wants is a
	 * *floor*, and another blog's older history — on this network or a neighbour's — is never
	 * later than this blog's own, so an unscoped answer can only make a fold start earlier,
	 * which costs an empty window whose scoped read writes nothing, never a wrong number. That
	 * is the one place in this family where the tenant boundary buys nothing: the answer is a
	 * timestamp, not a row, and it is read as a lower bound. The owner predicate would buy that
	 * precision for a per-pass scan
	 * of the whole resolution on the two tables whose primary key puts `dimension` before
	 * `blog_id`: with the prefix constant the server reads one index entry
	 * (`idx_tdim_purge` on those two, the primary key on the others), with a gap in it a
	 * `MIN()` has to walk the retention.
	 */
	public function earliest_bucket( string $kind, string $resolution ): ?string {
		global $wpdb;

		$value = $wpdb->get_var(
			Sql::prepare(
				'SELECT MIN(`bucket_started_at`) FROM %i WHERE `resolution` = %s',
				self::table_for_kind( $kind ),
				$resolution
			)
		);

		return null === $value ? null : (string) $value;
	}

	// ── Reads shaped in PHP ───────────────────────────────────────────────────────

	/**
	 * Per-label metric buckets for several dimensions at once, keyed by dimension, folded
	 * from `request_logs`.
	 *
	 * Batched by label shape rather than wholesale: a shared scan is paid for in the width
	 * of the `GROUP BY` key every dimension in it carries, so the narrow labels ride one
	 * expanded scan while each high-cardinality one gets a statement of its own.
	 * {@see self::dimension_scan_shape()} is that rule; the measurement behind it — and why
	 * batching the wide labels too is *slower* — is in Tools/Analytics/Rollup/CLAUDE.md. The
	 * crawler read applies the same rule by row shape; see {@see self::raw_crawler_buckets()}.
	 *
	 * Every label is returned untruncated — top-K happens in PHP, since neither window
	 * functions (MySQL 8 only) nor per-group LIMIT exist portably. The untruncated set
	 * is bounded by the distinct labels inside a single bucket, not by the window.
	 *
	 * @param string   $resolution Grid to group at, one per call. `m1` and `m5` are both
	 *                             folded straight from raw and the caller reads a window for
	 *                             each; nothing re-buckets one grid onto another, and a
	 *                             single scan feeding both was measured and rejected
	 *                             (Tools/Analytics/Rollup/CLAUDE.md).
	 * @param string[] $dimensions Dimension keys; each expression must be whitelisted.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public function raw_dimension_buckets( string $resolution, array $dimensions, string $from, string $to ): array {
		$shapes = array();

		foreach ( $dimensions as $dimension ) {
			$expr = TrafficDimensions::label_expr( $dimension );
			if ( null === $expr ) {
				continue;
			}

			$shapes[ $this->dimension_scan_shape( $dimension ) ][ $dimension ] = $expr;
		}

		$rows = array();
		foreach ( $shapes as $exprs ) {
			$rows += $this->raw_dimension_scan( $resolution, $exprs, $from, $to );
		}

		return $rows;
	}

	/**
	 * Which scan a dimension may share.
	 *
	 * A shared scan is paid for in the width of the `GROUP BY` key it builds, so narrow
	 * labels batch and high-cardinality ones never do — one `varchar(2000)` path label
	 * would otherwise widen the key every label in the batch shares. A verdict-scoped rule
	 * dimension shares nothing either: its scope is part of the `WHERE`.
	 */
	private function dimension_scan_shape( string $dimension ): string {
		return TrafficDimensions::is_high_cardinality( $dimension ) || '' !== $this->rule_scope_sql( $dimension )
			? 'alone:' . $dimension
			: 'narrow';
	}

	/**
	 * Referral input is recorded once in either full-log mode, including human visitors.
	 *
	 * @return array<string,array<int,array<string,mixed>>> Rows keyed by dimension.
	 */
	public function raw_referral_buckets( string $resolution, string $from, string $to ): array {
		global $wpdb;
		$rows = array();
		$code = AiReferralDomains::code_sql();
		foreach ( array(
			CrawlerDimensions::DIM_ALL  => "''",
			CrawlerDimensions::DIM_HOST => '`referer_host`',
			CrawlerDimensions::DIM_PATH => '`path`',
		) as $dimension => $label ) {
			$sql    = Sql::prepare(
				'SELECT ' . $this->bucket_expr( '`created_at`', $resolution ) . ' AS `bucket_ts`, '
				. $code . ' AS `crawler_code`, 0 AS `status_class`, ' . $label . ' AS `label`, COUNT(*) AS `requests`'
				. ' FROM %i WHERE `created_at` >= %s AND `created_at` < %s AND ' . BlogScope::where()
				. " AND `referer_host` <> '' AND (" . $code . ") <> ''"
				. ' GROUP BY `bucket_ts`, ' . $code . ', ' . $label . ' ORDER BY NULL',
				CrawlEventsRepository::table(),
				$from,
				$to
			);
			$result = $wpdb->get_results( $sql, ARRAY_A );
			if ( ! empty( $wpdb->last_error ) ) {
				throw new \RuntimeException( 'Durabl: failed to read referral inputs.' );
			}
			foreach ( $this->rows( $result ) as $row ) {
				$rows[ $dimension ][] = $this->shape_crawler_row( $row );
			}
		}
		return $rows;
	}

	/**
	 * One scan of the raw window, expanded across $exprs — which must share a shape.
	 *
	 * See {@see self::raw_crawler_scan()} for why `STRAIGHT_JOIN` is load-bearing, and why
	 * a shape holding one dimension is emitted without the join at all.
	 *
	 * @param array<string,string> $exprs Dimension => label expression, in index order.
	 * @return array<string,array<int,array<string,mixed>>>
	 * @phpstan-param array<string, literal-string> $exprs
	 */
	private function raw_dimension_scan( string $resolution, array $exprs, string $from, string $to ): array {
		global $wpdb;

		if ( empty( $exprs ) ) {
			return array();
		}

		$dimensions = array_keys( $exprs );
		$expanded   = count( $exprs ) > 1;

		$sql = Sql::prepare(
			'SELECT ' . $this->bucket_expr( '`created_at`', $resolution ) . ' AS `bucket_ts`, '
			. ( $expanded ? '`d`.`n`' : '0' ) . ' AS `n`, '
			. ( $expanded ? $this->dimension_label_case( $exprs ) : reset( $exprs ) ) . ' AS `label`, '
			. TrafficMetrics::raw_select_list()
			. ' FROM %i' . ( $expanded ? ' STRAIGHT_JOIN ' . $this->dimension_index_table( count( $exprs ) ) : '' )
			. ' WHERE `created_at` >= %s AND `created_at` < %s AND ' . BlogScope::where()
			// Every dimension of a shape shares its scope, so the first one decides it.
			. $this->rule_scope_sql( $dimensions[0] )
			. ' GROUP BY `bucket_ts`, ' . ( $expanded ? '`d`.`n`, ' : '' ) . '`label` ORDER BY NULL',
			RequestLogsRepository::table(),
			$from,
			$to
		);

		$grouped = array();

		foreach ( $this->rows( $wpdb->get_results( $sql, ARRAY_A ) ) as $row ) {
			$dimension = $dimensions[ (int) $row['n'] ] ?? null;
			if ( null !== $dimension ) {
				$grouped[ $dimension ][] = $this->shape_dimension_row( $row );
			}
		}

		return $grouped;
	}

	/**
	 * ` AND system_type IN (…) AND …` scoping a rule dimension, or '' for every other.
	 *
	 * Derived here rather than accepted as an argument: this is the one fragment of these
	 * reads that is not a bound value, so building it from the {@see RequestLogType}
	 * vocabulary in the same place that interpolates it is what keeps it out of reach of a
	 * caller.
	 *
	 * @phpstan-return literal-string
	 */
	private function rule_scope_sql( string $dimension ): string {
		$types = array_filter(
			TrafficDimensions::rule_scope( $dimension ),
			static function ( string $type ): bool {
				return in_array( $type, RequestLogType::SYSTEM_TYPES, true );
			}
		);

		if ( empty( $types ) ) {
			return '';
		}

		return " AND `system_type` IN ('" . implode( "', '", $types ) . "')"
			. " AND JSON_UNQUOTE(JSON_EXTRACT(`details`, '$.rule_id')) <> ''";
	}

	/**
	 * Scored raw rows for the OWASP-rule dimension, pre-grouped by rule set.
	 *
	 * That dimension is multi-valued — `details.owasp.rules` is an array, so one request
	 * counts once per matched rule — which no `GROUP BY` can express, so PHP expands it.
	 * Grouping by (bucket, rule set, score) first is what bounds that work: an attack
	 * repeats the same rule set, and adding a group's counters is the same sum as adding
	 * each row's.
	 *
	 * `anomaly_score` stays a grouping key rather than being bucketed here, so
	 * {@see TrafficMetrics::score_column()} remains the only place the band thresholds
	 * live. Only the `$.owasp.rules` subtree is selected, never the whole `details` blob.
	 *
	 * @param string $resolution Grid to group at; see {@see self::raw_dimension_buckets()}.
	 * @return array<int,array{bucket_ts:int,rules:string|null,anomaly_score:int,requests:int,bytes_out:int,waf_events:int}>
	 */
	public function raw_scored_rows( string $resolution, string $from, string $to ): array {
		global $wpdb;

		$sql = Sql::prepare(
			'SELECT ' . $this->bucket_expr( '`created_at`', $resolution ) . ' AS `bucket_ts`,'
			. " JSON_EXTRACT(`details`, '$.owasp.rules') AS `rules`, `anomaly_score`,"
			. ' COUNT(*) AS `requests`, COALESCE(SUM(`bytes_out`), 0) AS `bytes_out`,'
			. ' SUM(CASE WHEN ' . RequestLogMetrics::WAF_EVENTS . ' THEN 1 ELSE 0 END) AS `waf_events`'
			. ' FROM %i WHERE `created_at` >= %s AND `created_at` < %s AND ' . BlogScope::where()
			. ' AND `anomaly_score` > 0'
			. " AND JSON_EXTRACT(`details`, '$.owasp.rules') IS NOT NULL"
			. ' GROUP BY `bucket_ts`, `rules`, `anomaly_score` ORDER BY NULL',
			RequestLogsRepository::table(),
			$from,
			$to
		);

		return array_map(
			static function ( array $row ): array {
				return array(
					'bucket_ts'     => (int) $row['bucket_ts'],
					'rules'         => isset( $row['rules'] ) ? (string) $row['rules'] : null,
					'anomaly_score' => (int) $row['anomaly_score'],
					'requests'      => (int) $row['requests'],
					'bytes_out'     => (int) $row['bytes_out'],
					'waf_events'    => (int) $row['waf_events'],
				);
			},
			$this->rows( $wpdb->get_results( $sql, ARRAY_A ) )
		);
	}

	/**
	 * Per-crawler metric buckets for several breakdowns at once, keyed by dimension.
	 *
	 * Batched by row shape: only rows carrying a `crawler_code` are read — the filter that
	 * keeps this table small enough to justify a physical crawler axis — and the expansion
	 * happens after it, so the metric expressions are multiplied only over what survives.
	 * **That share is no longer small.** The filter once passed named crawlers alone; since
	 * `UserAgentParser::UNKNOWN_CRAWLER_CODE` it also passes every browserless automated
	 * client, which on an ordinary site is tens of per cent of the raw log rather than a
	 * few. The shape still holds — expanding after the filter is cheaper than before it
	 * either way — but it is no longer nearly free, so a new dimension in this batch costs
	 * proportionally more. Stored row counts are unaffected: top-K is applied per
	 * (bucket, crawler, status class). Labels come back untruncated.
	 *
	 * @param string   $resolution Grid to group at; see {@see self::raw_dimension_buckets()}.
	 * @param string[] $dimensions One or more CrawlerDimensions keys.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public function raw_crawler_buckets( string $resolution, array $dimensions, string $from, string $to ): array {
		$shapes = array();

		foreach ( $dimensions as $dimension ) {
			$expr = CrawlerDimensions::label_expr( $dimension );
			if ( null === $expr ) {
				continue;
			}

			// The status-class split and the representative columns are part of the SELECT,
			// so breakdowns differing in either cannot share a scan. That also keeps the
			// varchar(500) `path` label out of the short labels' GROUP BY key.
			$shape = ( CrawlerDimensions::is_classed( $dimension ) ? 'c' : '-' )
				. ( CrawlerDimensions::has_representatives( $dimension ) ? 'r' : '-' );

			$shapes[ $shape ][ $dimension ] = $expr;
		}

		$rows = array();
		foreach ( $shapes as $exprs ) {
			$full    = $this->raw_crawler_scan( $resolution, $exprs, $from, $to );
			$minimal = $this->raw_crawler_scan( $resolution, $exprs, $from, $to, true );
			foreach ( array_unique( array_merge( array_keys( $full ), array_keys( $minimal ) ) ) as $dimension ) {
				$merged = array();
				foreach ( array_merge( $full[ $dimension ] ?? array(), $minimal[ $dimension ] ?? array() ) as $row ) {
					$key = $row['bucket_ts'] . "\0" . $row['crawler_code'] . "\0" . $row['status_class'] . "\0" . $row['label'];
					if ( ! isset( $merged[ $key ] ) ) {
						$merged[ $key ] = $row;
						continue;
					}
					foreach ( CrawlerMetrics::COLUMNS as $column ) {
						$merged[ $key ][ $column ] += $row[ $column ];
					}
					foreach ( CrawlerMetrics::REPRESENTATIVE_COLUMNS as $column ) {
						$merged[ $key ][ $column ] = max( $merged[ $key ][ $column ] ?? '', $row[ $column ] ?? '' );
					}
				}
				$rows[ $dimension ] = array_values( $merged );
			}
		}

		return $rows;
	}

	/**
	 * One scan of the raw window, expanded across $exprs — which must share a row shape.
	 *
	 * `STRAIGHT_JOIN` is load-bearing: the breakdown list is the smaller table, so without
	 * it the optimizer drives from there and scans the log once per breakdown. A shape
	 * holding a single breakdown needs no expansion and is emitted without the join.
	 *
	 * @param array<string,string> $exprs Dimension => label expression, in index order.
	 * @return array<string,array<int,array<string,mixed>>>
	 * @phpstan-param array<string, literal-string> $exprs
	 */
	private function raw_crawler_scan( string $resolution, array $exprs, string $from, string $to, bool $supplemental = false ): array {
		global $wpdb;

		if ( empty( $exprs ) ) {
			return array();
		}

		$dimensions = array_keys( $exprs );
		$expanded   = count( $exprs ) > 1;

		// Every breakdown of the group shares its row shape, so the first one decides the
		// SELECT: a class expression for those split by response class, the literal
		// "no class" value for the rest. Both fragments are hardcoded.
		$class_sql = CrawlerDimensions::is_classed( $dimensions[0] )
			? CrawlerDimensions::STATUS_CLASS_EXPR
			: (string) CrawlerDimensions::STATUS_CLASS_ALL;

		$sql = Sql::prepare(
			'SELECT ' . $this->bucket_expr( '`created_at`', $resolution ) . ' AS `bucket_ts`, '
			. ( $expanded ? '`d`.`n`' : '0' ) . ' AS `n`,'
			. ' `crawler_code`, ' . $class_sql . ' AS `status_class`, '
			. ( $expanded ? $this->dimension_label_case( $exprs ) : reset( $exprs ) ) . ' AS `label`, '
			. CrawlerMetrics::raw_select_list()
			. $this->representative_select( $dimensions[0] )
			. ' FROM %i' . ( $expanded ? ' STRAIGHT_JOIN ' . $this->dimension_index_table( count( $exprs ) ) : '' )
			. ' WHERE `created_at` >= %s AND `created_at` < %s AND ' . BlogScope::where()
			. ' AND `crawler_code` IS NOT NULL AND `crawler_code` <> %s'
			. ' GROUP BY `bucket_ts`, ' . ( $expanded ? '`d`.`n`, ' : '' )
			. '`crawler_code`, `status_class`, `label` ORDER BY NULL',
			$supplemental ? CrawlEventsRepository::table() : RequestLogsRepository::table(),
			$from,
			$to,
			''
		);

		$grouped = array();

		foreach ( $this->rows( $wpdb->get_results( $sql, ARRAY_A ) ) as $row ) {
			$dimension = $dimensions[ (int) $row['n'] ] ?? null;
			if ( null !== $dimension ) {
				$grouped[ $dimension ][] = $this->shape_crawler_row( $row );
			}
		}

		return $grouped;
	}

	/**
	 * Re-aggregate several dimensions' rows of $source_res into $target_res buckets,
	 * keyed by dimension.
	 *
	 * One statement rather than one per dimension: `dimension` is the second column of
	 * the primary key, so an `IN` list resolves to a range scan per dimension — the same
	 * access path a single-dimension predicate gets, in one round trip.
	 *
	 * Only the dimensions that need PHP come through here; the rest fold in the server
	 * ({@see self::fold_dimensions_into()}). The source tier's `__other__` rows fold like
	 * any other label, so the sum invariant survives, and the target re-applies its own,
	 * larger top-K.
	 *
	 * @param string[] $dimensions
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public function fold_dimensions( string $source_res, string $target_res, array $dimensions, string $from, string $to ): array {
		global $wpdb;

		$dimensions = array_values( array_intersect( $dimensions, TrafficDimensions::all() ) );
		if ( empty( $dimensions ) ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT ' . $this->bucket_expr( '`bucket_started_at`', $target_res ) . ' AS `bucket_ts`, `dimension`, `label`, '
			. TrafficMetrics::sum_select_list()
			. ' FROM %i WHERE `resolution` = %s AND `dimension` IN ( ' . $this->dimension_in_list( $dimensions ) . ' )'
			. ' AND ' . BlogScope::where() . ' AND `bucket_started_at` >= %s AND `bucket_started_at` < %s'
			. ' GROUP BY `bucket_ts`, `dimension`, `label` ORDER BY NULL',
			array_merge( array( self::table_dimensions(), $source_res ), $dimensions, array( $from, $to ) )
		);

		$grouped = array();
		foreach ( $this->rows( $wpdb->get_results( $sql, ARRAY_A ) ) as $row ) {
			$grouped[ (string) $row['dimension'] ][] = array_merge(
				array(
					'bucket_ts' => (int) $row['bucket_ts'],
					'label'     => (string) ( $row['label'] ?? '' ),
				),
				TrafficMetrics::from_row( $row )
			);
		}

		return $grouped;
	}

	/**
	 * Re-aggregate several crawler breakdowns of $source_res into $target_res buckets,
	 * keyed by dimension. Batched for the reason {@see self::fold_dimensions()} gives.
	 *
	 * `crawler_code` and `status_class` stay in the GROUP BY: they are axes of the row,
	 * not metrics, so dropping them would make the coarse tier answer a different
	 * question than the fine one.
	 *
	 * @param string[] $dimensions
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public function fold_crawler_dimensions( string $source_res, string $target_res, array $dimensions, string $from, string $to ): array {
		return $this->fold_code_dimensions( AnalyticsTier::KIND_CRAWLERS, $source_res, $target_res, $dimensions, $from, $to );
	}

	/**
	 * Re-aggregate the referral path breakdown of $source_res into $target_res buckets.
	 *
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	public function fold_referral_dimensions( string $source_res, string $target_res, string $from, string $to ): array {
		return $this->fold_code_dimensions( AnalyticsTier::KIND_REFERRALS, $source_res, $target_res, array( CrawlerDimensions::DIM_PATH ), $from, $to );
	}

	/**
	 * Shared fold for {@see self::fold_crawler_dimensions()} and {@see self::fold_referral_dimensions()}.
	 *
	 * @param string[] $dimensions
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function fold_code_dimensions( string $kind, string $source_res, string $target_res, array $dimensions, string $from, string $to ): array {
		global $wpdb;

		$dimensions = array_values( array_filter( $dimensions, array( CrawlerDimensions::class, 'is_dimension' ) ) );
		if ( empty( $dimensions ) ) {
			return array();
		}

		$sql = Sql::prepare(
			'SELECT ' . $this->bucket_expr( '`bucket_started_at`', $target_res ) . ' AS `bucket_ts`, `dimension`,'
			. ' `crawler_code`, `status_class`, `label`, ' . CrawlerMetrics::sum_select_list()
			. $this->representative_max_select()
			. ' FROM %i WHERE `resolution` = %s AND `dimension` IN ( ' . $this->dimension_in_list( $dimensions ) . ' )'
			. ' AND ' . BlogScope::where() . ' AND `bucket_started_at` >= %s AND `bucket_started_at` < %s'
			. ' GROUP BY `bucket_ts`, `dimension`, `crawler_code`, `status_class`, `label` ORDER BY NULL',
			array_merge( array( self::table_for_kind( $kind ), $source_res ), $dimensions, array( $from, $to ) )
		);

		$grouped = array();
		$result  = $wpdb->get_results( $sql, ARRAY_A );
		if ( AnalyticsTier::KIND_REFERRALS === $kind && ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Durabl: failed to read referral buckets.' );
		}
		foreach ( $this->rows( $result ) as $row ) {
			$grouped[ (string) $row['dimension'] ][] = $this->shape_crawler_row( $row );
		}

		return $grouped;
	}

	// ── Writes that keep their rows in the server ─────────────────────────────────

	/**
	 * Write one window of all-up metric buckets, from the raw log or a finer tier.
	 *
	 * One statement: a bucket is one row of additive counters, with nothing for PHP to
	 * decide.
	 *
	 * `unique_ips` is written as 0 and assigned on the duplicate path, exactly as the
	 * counters are: it is not additive and is recounted afterwards by
	 * {@see self::refresh_unique_ips()}. Leaving it out instead would keep a stale count
	 * on a bucket whose visitor rows have since been trimmed.
	 *
	 * @param string|null $source Resolution to fold from, or null to read the raw log.
	 * @throws \RuntimeException When the statement fails, so the caller's watermark stays.
	 */
	public function write_totals_buckets( string $resolution, string $from, string $to, ?string $source = null ): int {
		$now = current_time( 'mysql', true );

		if ( null === $source ) {
			$bucket  = $this->bucket_datetime_expr( '`created_at`', $resolution );
			$metrics = TrafficMetrics::totals_raw_selects();
			$window  = ' FROM %i WHERE ' . BlogScope::where() . ' AND `created_at` >= %s AND `created_at` < %s';
			$args    = array( $resolution, $now, RequestLogsRepository::table(), $from, $to );
		} else {
			$bucket  = $this->bucket_datetime_expr( '`bucket_started_at`', $resolution );
			$metrics = TrafficMetrics::totals_sum_selects();
			$window  = ' FROM %i WHERE `resolution` = %s AND ' . BlogScope::where()
				. ' AND `bucket_started_at` >= %s AND `bucket_started_at` < %s';
			$args    = array( $resolution, $now, self::table_totals(), $source, $from, $to );
		}

		$columns = array_merge(
			array(
				'resolution'        => '%s',
				'bucket_started_at' => $bucket,
			),
			$metrics,
			array(
				'unique_ips' => '0',
				'updated_at' => '%s',
			)
		);

		return $this->run_insert_select(
			'INSERT INTO %i ' . $this->insert_select( $columns ) . $window
			. ' GROUP BY ' . $bucket . ' ORDER BY NULL'
			. ' ON DUPLICATE KEY UPDATE ' . TrafficMetrics::totals_upsert_assignments()
			. ', `unique_ips` = VALUES(`unique_ips`), `updated_at` = VALUES(`updated_at`)',
			array_merge( array( self::table_totals() ), $args ),
			"{$resolution} totals buckets"
		);
	}

	/**
	 * Write one window of per-visitor buckets, from the raw log or a finer tier.
	 *
	 * The one write that must never materialise its rows: it holds a row per distinct
	 * visitor per bucket, so a `d1` fold over a month of a busy site is millions of rows,
	 * and the rollup's raw-row budget bounds only the *window*.
	 *
	 * `country` is taken with `MAX()`, not `MIN()`: an empty string sorts first, so `MAX()`
	 * prefers a resolved code over a blank one for the same visitor.
	 *
	 * `ip` is the address of a visitor with blocked requests in the bucket and `NULL` on every
	 * other row, so the aggregates keep only addresses that were blocked. It is the address
	 * the request log holds, shortened there while "Anonymize IP" is on; a fold takes it with
	 * `MAX()`, which skips `NULL`, so a coarser row holds it exactly when its `blocked` is
	 * above zero.
	 *
	 * A fold reads and writes `traffic_visitors`, which is safe: `resolution` is the first
	 * primary-key column, so the rows read and the rows written are disjoint sets.
	 *
	 * @param string|null $source Resolution to fold from, or null to read the raw log.
	 * @throws \RuntimeException When the statement fails, so the caller's watermark stays.
	 */
	public function write_visitor_buckets( string $resolution, string $from, string $to, ?string $source = null ): int {
		if ( null === $source ) {
			$bucket   = $this->bucket_datetime_expr( '`created_at`', $resolution );
			$visitor  = TrafficDimensions::label_hash_sql( '`ip`' );
			$blocked  = 'COUNT(CASE WHEN ' . RequestLogMetrics::blocked() . ' THEN 1 END)';
			$counters = array(
				'requests'   => 'COUNT(*)',
				'waf_events' => 'COUNT(CASE WHEN ' . RequestLogMetrics::WAF_EVENTS . ' THEN 1 END)',
				'threats'    => 'COUNT(CASE WHEN ' . RequestLogMetrics::THREATS . ' THEN 1 END)',
				'blocked'    => $blocked,
				'ip'         => 'CASE WHEN ' . $blocked . ' > 0 THEN `ip` END',
			);
			$window   = ' FROM %i WHERE ' . BlogScope::where()
				. ' AND `created_at` >= %s AND `created_at` < %s AND `ip` <> %s'
				. ' GROUP BY ' . $bucket . ', `ip`';
			$args     = array( $resolution, RequestLogsRepository::table(), $from, $to, '' );
		} else {
			$bucket   = $this->bucket_datetime_expr( '`bucket_started_at`', $resolution );
			$visitor  = '`ip_hash`';
			$counters = array(
				'requests'   => 'SUM(`requests`)',
				'waf_events' => 'SUM(`waf_events`)',
				'threats'    => 'SUM(`threats`)',
				'blocked'    => 'SUM(`blocked`)',
				'ip'         => 'MAX(`ip`)',
			);
			$window   = ' FROM %i WHERE `resolution` = %s AND ' . BlogScope::where()
				. ' AND `bucket_started_at` >= %s AND `bucket_started_at` < %s'
				. ' GROUP BY ' . $bucket . ', `ip_hash`';
			$args     = array( $resolution, self::table_visitors(), $source, $from, $to );
		}

		$columns = array_merge(
			array(
				'resolution'        => '%s',
				'bucket_started_at' => $bucket,
				'ip_hash'           => $visitor,
				'country'           => 'MAX(`country`)',
			),
			$counters
		);

		return $this->run_insert_select(
			'INSERT INTO %i ' . $this->insert_select( $columns ) . $window . ' ORDER BY NULL'
			. ' ON DUPLICATE KEY UPDATE `country` = VALUES(`country`), `requests` = VALUES(`requests`),'
			. ' `waf_events` = VALUES(`waf_events`), `threats` = VALUES(`threats`), `blocked` = VALUES(`blocked`),'
			. ' `ip` = VALUES(`ip`)',
			array_merge( array( self::table_visitors() ), $args ),
			"{$resolution} visitor buckets"
		);
	}

	/**
	 * Recount distinct visitors per bucket straight into `traffic_totals.unique_ips`.
	 *
	 * One row per visitor is guaranteed by the visitors primary key, so a plain
	 * `COUNT(*)` is the distinct count. It is counted where it lives: the visitor rows
	 * carry the same `bucket_started_at` as the totals rows of that resolution, so no
	 * count crosses into PHP and no bucket key is converted at all. `blog_id` is in that
	 * primary key too, so the predicate keeps a distinct count per blog — the one metric
	 * that cannot be re-derived once two blogs' visitors are counted as one.
	 *
	 * Runs after {@see self::write_totals_buckets()} so the target rows exist; a bucket
	 * with visitors but no requests is impossible, and the duplicate path leaves the
	 * metric columns untouched.
	 *
	 * @throws \RuntimeException When the statement fails, so the caller's watermark stays.
	 */
	public function refresh_unique_ips( string $resolution, string $from, string $to ): int {
		return $this->run_insert_select(
			'INSERT INTO %i ' . $this->insert_select(
				array(
					'resolution'        => '%s',
					'bucket_started_at' => '`bucket_started_at`',
					'unique_ips'        => 'COUNT(*)',
					'updated_at'        => '%s',
				)
			)
			. ' FROM %i WHERE `resolution` = %s AND ' . BlogScope::where()
			. ' AND `bucket_started_at` >= %s AND `bucket_started_at` < %s'
			. ' GROUP BY `bucket_started_at` ORDER BY NULL'
			. ' ON DUPLICATE KEY UPDATE `unique_ips` = VALUES(`unique_ips`), `updated_at` = VALUES(`updated_at`)',
			array(
				self::table_totals(),
				$resolution,
				current_time( 'mysql', true ),
				self::table_visitors(),
				$resolution,
				$from,
				$to,
			),
			"{$resolution} unique_ips"
		);
	}

	// ── Distinct-visitor sketches ────────────────────────────────────────────────

	/**
	 * The HyperLogLog registers of one day of `d1` visitors, computed where the rows are.
	 *
	 * One statement scans the day's visitor rows once and answers at most 4 096 (register,
	 * rank) pairs, so no visitor reaches PHP. The arithmetic is the reference of
	 * {@see VisitorSketch}: the register is the first 12 bits of `ip_hash`, the rank the
	 * position of the first set bit among the 52 after them, plus one — `53 - bits`, where
	 * `bits` is the length of the number in binary, and 53 when those bits are all zero.
	 * `ip_hash` is the first 8 bytes of an MD5, so its bits are uniform. The 52 bits are
	 * taken from bytes 2 to 8 (56 bits, which fits a signed BIGINT) masked down, and
	 * `BIN()` + `CHAR_LENGTH()` count them exactly where `LOG2()` would round at a power of two.
	 *
	 * One row per visitor per day is guaranteed by the visitors primary key, so `COUNT(*)`
	 * is the day's distinct count.
	 *
	 * @param string $day A day, `Y-m-d`, UTC.
	 * @return array{registers:array<int,int>,visitors:int}
	 * @throws \RuntimeException When the statement fails, so the caller's watermark stays.
	 */
	public function visitor_day_registers( string $day ): array {
		global $wpdb;

		$word = '(CONV(HEX(SUBSTRING(`ip_hash`, 2)), 16, 10) & ' . VisitorSketch::RANK_MASK_SQL . ')';

		$sql = Sql::prepare(
			'SELECT (CONV(HEX(LEFT(`ip_hash`, 2)), 16, 10) >> 4) AS `register`,'
			. ' MAX(IF(' . $word . ' = 0, ' . VisitorSketch::RANK_MAX . ', ' . VisitorSketch::RANK_MAX . ' - CHAR_LENGTH(BIN(' . $word . ')))) AS `reg_rank`,'
			. ' COUNT(*) AS `visitors`'
			. ' FROM %i WHERE `resolution` = %s AND ' . BlogScope::where()
			. ' AND `bucket_started_at` = %s'
			. ' GROUP BY `register`',
			self::table_visitors(),
			AnalyticsTier::RES_D1,
			$day . ' 00:00:00'
		);

		$rows = $wpdb->get_results( $sql, ARRAY_A );

		if ( '' !== (string) $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal rollup failure; the exception is logged, not rendered.
			throw new \RuntimeException( "Durabl: failed to read the visitors of {$day}: {$wpdb->last_error}" );
		}

		$registers = array();
		$visitors  = 0;

		foreach ( (array) $rows as $row ) {
			$registers[ (int) $row['register'] ] = (int) $row['reg_rank'];
			$visitors                           += (int) $row['visitors'];
		}

		return array(
			'registers' => $registers,
			'visitors'  => $visitors,
		);
	}

	/**
	 * Store the sketch of one day, replacing a sketch already stored for it.
	 *
	 * The bytes travel as hex through `UNHEX()`: a binary value in a string literal is not
	 * valid text on a utf8mb4 connection, and the statement would fail or be altered.
	 *
	 * @param string         $day       A day, `Y-m-d`, UTC.
	 * @param array<int,int> $registers {@see VisitorSketch::encode()}'s input.
	 * @param int            $visitors  The exact distinct count the day was sketched from.
	 * @throws \RuntimeException When the blog has no owner or the statement fails.
	 */
	public function save_visitor_sketch( string $day, array $registers, int $visitors ): void {
		BlogScope::assert_owner( Tables::TRAFFIC_VISITOR_SKETCHES );

		$this->run_insert_select(
			'INSERT INTO %i (`blog_id`, `day`, `sketch`, `visitors`, `updated_at`)'
			. ' VALUES (%d, %s, UNHEX(%s), %d, %s)'
			. ' ON DUPLICATE KEY UPDATE `sketch` = VALUES(`sketch`), `visitors` = VALUES(`visitors`),'
			. ' `updated_at` = VALUES(`updated_at`)',
			array(
				self::table_visitor_sketches(),
				BlogScope::current(),
				$day,
				bin2hex( VisitorSketch::encode( $registers ) ),
				$visitors,
				current_time( 'mysql', true ),
			),
			'visitor sketch'
		);
	}

	/**
	 * Delete the sketches of days before `$cutoff`.
	 *
	 * @param string $cutoff A day, `Y-m-d`, UTC; days strictly before it go.
	 * @throws \RuntimeException When a chunk fails.
	 */
	public function delete_visitor_sketches_older_than( string $cutoff ): int {
		return $this->delete_days_older_than( self::table_visitor_sketches(), $cutoff, BlogScope::maintenance_where() );
	}

	// ── Page-load day sums ───────────────────────────────────────────────────────

	/**
	 * The page-load timings of one day of `metric_logs`, summed and counted per timing.
	 *
	 * A mean is not additive, but its sum and its count are, so a window's mean of day means
	 * is read back from these without the raw rows. Each timing is counted over the page
	 * loads that carry it and, like the report this feeds, only over page loads that carry
	 * `page_load_time` — a load without it is not one the report averages at all.
	 *
	 * @param string $day A day, `Y-m-d`, UTC.
	 * @return array<string,array{sum:float,count:int}> Keyed `page_load`, `request`, `response`, `processing`.
	 * @throws \RuntimeException When the statement fails, so the caller's watermark stays.
	 */
	public function page_load_day_totals( string $day ): array {
		global $wpdb;

		$sql = Sql::prepare(
			'SELECT SUM(`page_load_time`) AS `page_load_sum`, COUNT(`page_load_time`) AS `page_load_count`,'
			. ' SUM(`request_time`) AS `request_sum`, COUNT(`request_time`) AS `request_count`,'
			. ' SUM(`response_time`) AS `response_sum`, COUNT(`response_time`) AS `response_count`,'
			. ' SUM(`processing_time`) AS `processing_sum`, COUNT(`processing_time`) AS `processing_count`'
			. ' FROM %i WHERE ' . BlogScope::where()
			. ' AND `created_at` >= %s AND `created_at` < %s AND `page_load_time` IS NOT NULL',
			MetricLog::table(),
			$day . ' 00:00:00',
			gmdate( 'Y-m-d', (int) strtotime( $day . ' UTC' ) + DAY_IN_SECONDS ) . ' 00:00:00'
		);

		$row = $wpdb->get_row( $sql, ARRAY_A );

		if ( '' !== (string) $wpdb->last_error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal rollup failure; the exception is logged, not rendered.
			throw new \RuntimeException( "Durabl: failed to read the page-load timings of {$day}: {$wpdb->last_error}" );
		}

		$row    = is_array( $row ) ? $row : array();
		$totals = array();

		foreach ( array( 'page_load', 'request', 'response', 'processing' ) as $timing ) {
			$totals[ $timing ] = array(
				'sum'   => (float) ( $row[ $timing . '_sum' ] ?? 0 ),
				'count' => (int) ( $row[ $timing . '_count' ] ?? 0 ),
			);
		}

		return $totals;
	}

	/**
	 * Store the page-load sums of one day, replacing the row already stored for it.
	 *
	 * @param string                                     $day    A day, `Y-m-d`, UTC.
	 * @param array<string,array{sum:float,count:int}>   $totals {@see self::page_load_day_totals()}'s answer.
	 * @throws \RuntimeException When the blog has no owner or the statement fails.
	 */
	public function save_page_load_day( string $day, array $totals ): void {
		BlogScope::assert_owner( Tables::TRAFFIC_PAGE_LOAD_DAYS );

		$args = array( self::table_page_load_days(), BlogScope::current(), $day );
		foreach ( array( 'page_load', 'request', 'response', 'processing' ) as $timing ) {
			$args[] = (float) ( $totals[ $timing ]['sum'] ?? 0 );
			$args[] = (int) ( $totals[ $timing ]['count'] ?? 0 );
		}
		$args[] = current_time( 'mysql', true );

		$this->run_insert_select(
			'INSERT INTO %i (`blog_id`, `day`, `page_load_sum`, `page_load_count`, `request_sum`, `request_count`,'
			. ' `response_sum`, `response_count`, `processing_sum`, `processing_count`, `updated_at`)'
			. ' VALUES (%d, %s, %f, %d, %f, %d, %f, %d, %f, %d, %s)'
			. ' ON DUPLICATE KEY UPDATE `page_load_sum` = VALUES(`page_load_sum`), `page_load_count` = VALUES(`page_load_count`),'
			. ' `request_sum` = VALUES(`request_sum`), `request_count` = VALUES(`request_count`),'
			. ' `response_sum` = VALUES(`response_sum`), `response_count` = VALUES(`response_count`),'
			. ' `processing_sum` = VALUES(`processing_sum`), `processing_count` = VALUES(`processing_count`),'
			. ' `updated_at` = VALUES(`updated_at`)',
			$args,
			'page-load day'
		);
	}

	/**
	 * Delete the page-load sums of days before `$cutoff`.
	 *
	 * @param string $cutoff A day, `Y-m-d`, UTC; days strictly before it go.
	 * @throws \RuntimeException When a chunk fails.
	 */
	public function delete_page_load_days_older_than( string $cutoff ): int {
		return $this->delete_days_older_than( self::table_page_load_days(), $cutoff, BlogScope::maintenance_where() );
	}

	/**
	 * Delete the rows of a per-day table for days before `$cutoff`, in chunks that each
	 * commit, like {@see self::delete_older_than()}: an age limit is the table's, so it names
	 * no blog and is bounded to this network only where a second one exists.
	 *
	 * @param string $table  A per-day table keyed by a `day` column.
	 * @param string $cutoff A day, `Y-m-d`, UTC; days strictly before it go.
	 * @param string $bound  The caller's {@see BlogScope::maintenance_where()}, stated where the table is named.
	 * @throws \RuntimeException When a chunk fails.
	 *
	 * @phpstan-param literal-string $bound
	 */
	private function delete_days_older_than( string $table, string $cutoff, string $bound ): int {
		global $wpdb;

		$sql = Sql::prepare(
			'DELETE FROM %i WHERE `day` < %s' . ( '' === $bound ? '' : ' AND ' . $bound ) . ' LIMIT %d',
			$table,
			$cutoff,
			self::DELETE_CHUNK
		);

		$deleted = 0;

		do {
			$result = $wpdb->query( $sql );

			if ( false === $result ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal purge failure; the exception is logged, not rendered.
				throw new \RuntimeException( "Durabl: failed to purge {$table} after {$deleted}: {$wpdb->last_error}" );
			}

			$deleted += (int) $result;
		} while ( self::DELETE_CHUNK === (int) $result );

		return $deleted;
	}

	// ── Replacing a bucket range ─────────────────────────────────────────────────

	/**
	 * Replace one window of `traffic_dimensions`: clear the range, then refill it.
	 *
	 * An upsert alone is not enough: a recomputed bucket's label set can *shrink* — a top-K
	 * label dropping into `__other__` — and the stale row left behind counts its traffic
	 * twice, under its own label and inside `__other__`. That breaks the sum invariant only
	 * on buckets folded more than once, which a single-pass test cannot see. Clearing the
	 * range also covers a bucket that legitimately recomputes to nothing.
	 *
	 * The clear is scoped by (resolution, bucket range), **not** by dimension: the rollup
	 * always rewrites the whole vocabulary for a window, so a per-dimension predicate would
	 * turn one range scan into twenty-one and a dimension recomputing to no rows would keep
	 * its stale ones.
	 *
	 * The window is the unit of atomicity because the watermark is — it advances per
	 * (kind, resolution), so a partially written window is redone whole anyway.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension Rows computed
	 *        in PHP, keyed by dimension; each row: bucket, label + metric columns.
	 * @param string|null                                  $fold_source Resolution whose
	 *        remaining dimensions fold in the server; null when $rows_by_dimension holds
	 *        every dimension.
	 * @throws \RuntimeException When the clear or the refill fails.
	 */
	public function replace_dimension_ranges( string $resolution, array $rows_by_dimension, string $from, string $to, ?string $fold_source = null ): int {
		$kind = AnalyticsTier::KIND_DIMENSIONS;

		if ( null === $fold_source && ! self::has_rows( $rows_by_dimension, TrafficDimensions::all() ) ) {
			$this->clear_bucket_range( $kind, $resolution, $from, $to );

			return 0;
		}

		return $this->replace_range(
			$kind,
			$resolution,
			$from,
			$to,
			function () use ( $resolution, $rows_by_dimension, $fold_source, $from, $to ): int {
				$written = null === $fold_source
					? 0
					: $this->fold_dimensions_into( $fold_source, $resolution, $from, $to );

				return $written + $this->upsert_dimensions( $resolution, $rows_by_dimension );
			}
		);
	}

	/**
	 * Replace one window of `traffic_crawlers`. Same reasoning as
	 * {@see self::replace_dimension_ranges()}, except that here the label set can shrink
	 * along three axes at once: a crawler stops appearing, a status class stops
	 * appearing, or a path drops out of the per-crawler top-K.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension Rows keyed by
	 *        dimension; each row: bucket, crawler_code, status_class, label + counters.
	 * @param string|null                                  $fold_source See
	 *        {@see self::replace_dimension_ranges()}.
	 * @throws \RuntimeException When the clear or the refill fails.
	 */
	public function replace_crawler_ranges( string $resolution, array $rows_by_dimension, string $from, string $to, ?string $fold_source = null ): int {
		return $this->replace_code_ranges( AnalyticsTier::KIND_CRAWLERS, $resolution, $rows_by_dimension, $from, $to, $fold_source );
	}

	/**
	 * Replace the referral rows of a bucket range, as {@see self::replace_crawler_ranges()} does.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension
	 * @throws \RuntimeException When the clear or the refill fails.
	 */
	public function replace_referral_ranges( string $resolution, array $rows_by_dimension, string $from, string $to, ?string $fold_source = null ): int {
		return $this->replace_code_ranges( AnalyticsTier::KIND_REFERRALS, $resolution, $rows_by_dimension, $from, $to, $fold_source );
	}

	/**
	 * Shared replace for {@see self::replace_crawler_ranges()} and {@see self::replace_referral_ranges()}.
	 *
	 * @param key-of<self::KIND_TABLES>                    $kind
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension
	 * @throws \RuntimeException When the clear or the refill fails.
	 */
	private function replace_code_ranges( string $kind, string $resolution, array $rows_by_dimension, string $from, string $to, ?string $fold_source ): int {

		if ( null === $fold_source && ! self::has_rows( $rows_by_dimension, CrawlerDimensions::all() ) ) {
			$this->clear_bucket_range( $kind, $resolution, $from, $to );

			return 0;
		}

		return $this->replace_range(
			$kind,
			$resolution,
			$from,
			$to,
			function () use ( $kind, $resolution, $rows_by_dimension, $fold_source, $from, $to ): int {
				$written = null === $fold_source
					? 0
					: $this->fold_crawlers_into( $fold_source, $resolution, $from, $to, $kind );

				return $written + $this->upsert_crawlers( $resolution, $rows_by_dimension, $kind );
			}
		);
	}

	/**
	 * Drop every row of one resolution older than the cutoff, a chunk per statement.
	 *
	 * Chunked because the volume is not bounded by the cutoff: the daily purge of a tier
	 * retained for hours removes most of it. One statement would be a long transaction
	 * whose rollback on a host's timeout leaves *nothing* purged; each chunk commits on its
	 * own instead. Readers cannot see the seam — every row dropped is past the retention,
	 * so outside any window a report asks for.
	 *
	 * `idx_tdim_purge` / `idx_tcrawl_purge`, and the primary key on the other two tables,
	 * make each chunk a range scan from the low end of what is left.
	 *
	 * **No owner predicate.** A tier's retention is a property of the table, not of a blog:
	 * every row past the cutoff is outside every window any blog can ask for, and the two purge
	 * indexes are `(resolution, bucket_started_at)` precisely so one sweep walks it once instead
	 * of once per blog. The sweep therefore also runs once per network —
	 * {@see \Durabl\Plugin\Tools\Analytics\Rollup\TrafficRollupCron::run_purge()} holds it
	 * under {@see \Durabl\Plugin\Cron\NetworkJobGuard}.
	 *
	 * It does stop at the **network** where the installation runs a second one
	 * ({@see BlogScope::maintenance_where()}), which is one materialisation of `wp_blogs` per
	 * chunk and nothing at all on a single-network install. Today's cutoffs are
	 * {@see \Durabl\Plugin\Tools\Analytics\AnalyticsTier} constants, so both networks agree
	 * on every row this deletes — the bound is drawn against the boundary, not against that
	 * agreement, and retention sits one step away from the per-network entitlements
	 * (`plan_features`) that would end it.
	 *
	 * @param string $kind One of the AnalyticsTier::KIND_* constants.
	 * @throws \RuntimeException When a chunk fails; the chunks before it stay committed.
	 */
	public function delete_older_than( string $kind, string $resolution, string $cutoff ): int {
		global $wpdb;

		$table = self::table_for_kind( $kind );
		$bound = BlogScope::maintenance_where();
		$sql   = Sql::prepare(
			'DELETE FROM %i WHERE `resolution` = %s AND `bucket_started_at` < %s'
				. ( '' === $bound ? '' : ' AND ' . $bound ) . ' LIMIT %d',
			$table,
			$resolution,
			$cutoff,
			self::DELETE_CHUNK
		);

		$deleted = 0;

		do {
			$result = $wpdb->query( $sql );

			if ( false === $result ) {
				$message = "Durabl: failed to purge {$resolution} rows from {$table} after {$deleted}: {$wpdb->last_error}";

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal purge failure; the exception is logged, not rendered.
				throw new \RuntimeException( $message );
			}

			$deleted += (int) $result;
		} while ( self::DELETE_CHUNK === (int) $result );

		return $deleted;
	}

	// ── Server-side folds ────────────────────────────────────────────────────────

	/**
	 * Fold the dimensions that need no truncation straight into $target_res.
	 *
	 * Top-K is the only part of a dimension fold PHP is needed for, and only five of the
	 * twenty-one dimensions are truncated. The rest are a plain `SUM()` per label and never
	 * leave the server, which is what keeps an `h1` fold's peak memory flat — its source is
	 * an aggregate tier, whose volume no raw-row budget bounds.
	 *
	 * `label_hash` is carried over rather than recomputed; grouping by `(label_hash, label)`
	 * is the same partition as grouping by `label` alone, since the hash is a function of
	 * it, and it matches the primary key.
	 *
	 * The dimensions are listed positively, never as `NOT IN` the truncated ones:
	 * `dimension` is the **second** primary-key column, so an `IN` list seeks once per
	 * dimension with the bucket range while a negation cannot seek at all.
	 *
	 * @throws \RuntimeException When the statement fails.
	 */
	private function fold_dimensions_into( string $source_res, string $target_res, string $from, string $to ): int {
		$dimensions = TrafficDimensions::low_cardinality_dimensions();
		$bucket     = $this->bucket_datetime_expr( '`bucket_started_at`', $target_res );

		$columns = array_merge(
			array(
				'resolution'        => '%s',
				'dimension'         => '`dimension`',
				'bucket_started_at' => $bucket,
				'label_hash'        => '`label_hash`',
				'label'             => '`label`',
			),
			TrafficMetrics::sum_selects(),
			array( 'updated_at' => '%s' )
		);

		return $this->run_insert_select(
			'INSERT INTO %i ' . $this->insert_select( $columns )
			. ' FROM %i WHERE `resolution` = %s'
			. ' AND `dimension` IN ( ' . $this->dimension_in_list( $dimensions ) . ' )'
			. ' AND ' . BlogScope::where() . ' AND `bucket_started_at` >= %s AND `bucket_started_at` < %s'
			. ' GROUP BY `dimension`, ' . $bucket . ', `label_hash`, `label` ORDER BY NULL'
			. ' ON DUPLICATE KEY UPDATE ' . TrafficMetrics::upsert_assignments()
			. ', `label` = VALUES(`label`), `updated_at` = VALUES(`updated_at`)',
			array_merge(
				array(
					self::table_dimensions(),
					$target_res,
					current_time( 'mysql', true ),
					self::table_dimensions(),
					$source_res,
				),
				$dimensions,
				array( $from, $to )
			),
			"{$target_res} dimension fold"
		);
	}

	/**
	 * Fold the crawler breakdowns that need no truncation straight into $target_res —
	 * four of five. See {@see self::fold_dimensions_into()}.
	 *
	 * @throws \RuntimeException When the statement fails.
	 */
	private function fold_crawlers_into( string $source_res, string $target_res, string $from, string $to, string $kind = AnalyticsTier::KIND_CRAWLERS ): int {
		$dimensions = CrawlerDimensions::low_cardinality_dimensions();
		$bucket     = $this->bucket_datetime_expr( '`bucket_started_at`', $target_res );

		$columns = array_merge(
			array(
				'resolution'        => '%s',
				'dimension'         => '`dimension`',
				'bucket_started_at' => $bucket,
				'crawler_code'      => '`crawler_code`',
				'status_class'      => '`status_class`',
				'label_hash'        => '`label_hash`',
				'label'             => '`label`',
			),
			CrawlerMetrics::sum_selects(),
			array(
				'host'         => 'MAX(`host`)',
				'request_type' => 'MAX(`request_type`)',
				'updated_at'   => '%s',
			)
		);

		return $this->run_insert_select(
			'INSERT INTO %i ' . $this->insert_select( $columns )
			. ' FROM %i WHERE `resolution` = %s'
			. ' AND `dimension` IN ( ' . $this->dimension_in_list( $dimensions ) . ' )'
			. ' AND ' . BlogScope::where() . ' AND `bucket_started_at` >= %s AND `bucket_started_at` < %s'
			. ' GROUP BY `dimension`, ' . $bucket . ', `crawler_code`, `status_class`, `label_hash`, `label` ORDER BY NULL'
			. ' ON DUPLICATE KEY UPDATE ' . CrawlerMetrics::upsert_assignments()
			. ', `label` = VALUES(`label`), `updated_at` = VALUES(`updated_at`)',
			array_merge(
				array(
					self::table_for_kind( $kind ),
					$target_res,
					current_time( 'mysql', true ),
					self::table_for_kind( $kind ),
					$source_res,
				),
				$dimensions,
				array( $from, $to )
			),
			"{$target_res} crawler fold"
		);
	}

	// ── Internals ─────────────────────────────────────────────────────────────────

	/**
	 * Upsert per-label buckets across dimensions. Private because a recomputed window
	 * must go through {@see self::replace_dimension_ranges()} — an upsert cannot remove a
	 * label that dropped out of the recomputed set.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension Rows keyed by dimension.
	 */
	private function upsert_dimensions( string $resolution, array $rows_by_dimension ): int {
		$now = current_time( 'mysql', true );

		BlogScope::assert_owner( 'traffic_dimensions' );

		return $this->upsert_rows(
			self::table_dimensions(),
			BlogScope::column() . ', `resolution`, `dimension`, `bucket_started_at`, `label_hash`, `label`, '
			. TrafficMetrics::column_list() . ', `updated_at`',
			'(%d, %s, %s, %s, UNHEX(%s), %s, ' . $this->int_placeholders( TrafficMetrics::COLUMNS ) . ', %s)',
			self::rows_with_dimension( $rows_by_dimension, TrafficDimensions::all() ),
			static function ( array $row ) use ( $resolution, $now ): array {
				$label = TrafficDimensions::normalize_label( (string) ( $row['label'] ?? '' ) );
				$args  = array(
					BlogScope::current(),
					$resolution,
					(string) $row['dimension'],
					gmdate( 'Y-m-d H:i:s', (int) $row['bucket_ts'] ),
					bin2hex( TrafficDimensions::label_hash( $label ) ),
					$label,
				);
				foreach ( TrafficMetrics::COLUMNS as $column ) {
					$args[] = (int) ( $row[ $column ] ?? 0 );
				}
				$args[] = $now;

				return $args;
			},
			TrafficMetrics::upsert_assignments() . ', `label` = VALUES(`label`), `updated_at` = VALUES(`updated_at`)'
		);
	}

	/**
	 * Upsert per-crawler rows across breakdowns. Private for the same reason as
	 * {@see self::upsert_dimensions()}.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension Rows keyed by dimension.
	 * @param key-of<self::KIND_TABLES>                    $kind              The aggregate kind.
	 */
	private function upsert_crawlers( string $resolution, array $rows_by_dimension, string $kind = AnalyticsTier::KIND_CRAWLERS ): int {
		BlogScope::assert_owner( self::KIND_TABLES[ $kind ] );

		$now = current_time( 'mysql', true );

		return $this->upsert_rows(
			self::table_for_kind( $kind ),
			BlogScope::column() . ', `resolution`, `dimension`, `bucket_started_at`, `crawler_code`, `status_class`, `label_hash`, `label`, '
			. CrawlerMetrics::column_list() . ', `host`, `request_type`, `updated_at`',
			'(%d, %s, %s, %s, %s, %d, UNHEX(%s), %s, ' . $this->int_placeholders( CrawlerMetrics::COLUMNS ) . ', %s, %s, %s)',
			self::rows_with_dimension( $rows_by_dimension, CrawlerDimensions::all() ),
			static function ( array $row ) use ( $resolution, $now ): array {
				$label = CrawlerDimensions::normalize_label( (string) ( $row['label'] ?? '' ) );
				$args  = array(
					BlogScope::current(),
					$resolution,
					(string) $row['dimension'],
					gmdate( 'Y-m-d H:i:s', (int) $row['bucket_ts'] ),
					substr( (string) ( $row['crawler_code'] ?? '' ), 0, 64 ),
					(int) ( $row['status_class'] ?? CrawlerDimensions::STATUS_CLASS_ALL ),
					bin2hex( CrawlerDimensions::label_hash( $label ) ),
					$label,
				);
				foreach ( CrawlerMetrics::COLUMNS as $column ) {
					$args[] = (int) ( $row[ $column ] ?? 0 );
				}
				$args[] = substr( (string) ( $row['host'] ?? '' ), 0, 255 );
				$args[] = substr( (string) ( $row['request_type'] ?? '' ), 0, 8 );
				$args[] = $now;

				return $args;
			},
			CrawlerMetrics::upsert_assignments() . ', `label` = VALUES(`label`), `updated_at` = VALUES(`updated_at`)'
		);
	}

	/**
	 * Walk a dimension-keyed row map as one stream, carrying the dimension on each row so
	 * a single multi-row insert can span dimensions.
	 *
	 * A generator, not a flattened list: writing `dimension` onto a row copies it, so
	 * materialising the whole stream held a second copy of every row alongside the map the
	 * caller still owns — on the widest window that doubled the pass's peak for no reason.
	 * Yielded one at a time, only the row being bound exists twice.
	 *
	 * `array_intersect_key` is shallow, so filtering the vocabulary copies the ~21 outer
	 * entries and none of the rows under them.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension
	 * @param string[]                                     $allowed Dimension vocabulary.
	 * @return \Generator<int,array<string,mixed>>
	 */
	private static function rows_with_dimension( array $rows_by_dimension, array $allowed ): \Generator {
		foreach ( array_intersect_key( $rows_by_dimension, array_flip( $allowed ) ) as $dimension => $rows ) {
			foreach ( $rows as $row ) {
				$row['dimension'] = $dimension;

				yield $row;
			}
		}
	}

	/**
	 * Whether any allowed dimension holds a row — the emptiness test that used to be
	 * `empty()` on the flattened list, without building one.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension
	 * @param string[]                                     $allowed Dimension vocabulary.
	 */
	private static function has_rows( array $rows_by_dimension, array $allowed ): bool {
		foreach ( array_intersect_key( $rows_by_dimension, array_flip( $allowed ) ) as $rows ) {
			if ( array() !== $rows ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Clear a (resolution, bucket range) and write the recomputed rows in its place, in
	 * one transaction so readers never see the gap.
	 *
	 * The transaction is only half of it: committing a clear whose refill failed leaves
	 * the range empty for good, because the caller's watermark moves past it and nothing
	 * recomputes those buckets again. So both parts are checked and any failure rolls
	 * back and throws — the rollup treats that as "this window is not folded" and leaves
	 * its watermark where it was
	 * ({@see \Durabl\Plugin\Tools\Analytics\Rollup\TrafficRollupService}).
	 *
	 * @param string         $kind  One of the AnalyticsTier::KIND_* constants; the table it
	 *                              names is resolved by the clear, so a caller never holds
	 *                              one — and so the owner predicate cannot be forgotten at
	 *                              the call site.
	 * @param callable():int $write Writes the fresh rows; returns rows written.
	 * @throws \RuntimeException When the clear or the write fails.
	 */
	private function replace_range( string $kind, string $resolution, string $from, string $to, callable $write ): int {
		global $wpdb;

		$wpdb->query( 'START TRANSACTION' );

		try {
			$this->clear_bucket_range( $kind, $resolution, $from, $to );

			$written = $write();
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );

			throw $e;
		}

		$wpdb->query( 'COMMIT' );

		return $written;
	}

	/**
	 * Delete every row of one resolution inside a bucket range, across all dimensions —
	 * **of this blog only**.
	 *
	 * The `blog_id` predicate is what makes the clear safe on a shared table: the rows this
	 * pass is about to rewrite are its own, and a clear without it would take every other
	 * blog's rows for the same window with them, inside the same transaction that then
	 * writes back only one blog's.
	 *
	 * @param string $kind One of the AnalyticsTier::KIND_* constants.
	 * @throws \RuntimeException When the statement fails.
	 */
	private function clear_bucket_range( string $kind, string $resolution, string $from, string $to ): int {
		global $wpdb;

		$table   = self::table_for_kind( $kind );
		$deleted = $wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `resolution` = %s AND ' . BlogScope::where()
				. ' AND `bucket_started_at` >= %s AND `bucket_started_at` < %s',
				$table,
				$resolution,
				$from,
				$to
			)
		);

		if ( false === $deleted ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal rollup failure; the exception is logged, not rendered.
			throw new \RuntimeException( "Durabl: failed to clear the {$resolution} bucket range in {$table}: {$wpdb->last_error}" );
		}

		return (int) $deleted;
	}

	/**
	 * Run one `INSERT … SELECT` and report the rows it wrote.
	 *
	 * @param array<int,mixed> $args    Values for $sql, table identifiers first.
	 * @param string           $subject Names the write in the failure message.
	 * @throws \RuntimeException When the statement fails.
	 * @phpstan-param literal-string $sql
	 */
	private function run_insert_select( string $sql, array $args, string $subject ): int {
		global $wpdb;

		$result = $wpdb->query( Sql::prepare( $sql, $args ) );

		if ( false === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal rollup failure; the exception is logged, not rendered.
			throw new \RuntimeException( "Durabl: failed to write {$subject}: {$wpdb->last_error}" );
		}

		return (int) $result;
	}

	/**
	 * Chunked multi-row upsert.
	 *
	 * VALUES() (not the MySQL 8.0.20+ row-alias form) because MariaDB has no alias
	 * syntax, and the plugin supports both engines.
	 *
	 * A failed chunk throws rather than counting as zero rows written: inside
	 * {@see self::replace_range()} it has to roll back the clear that preceded it, and
	 * on its own it must still stop the rollup from marking the window as folded.
	 *
	 * `$rows` is consumed as a stream and bound a row at a time, rather than handed to
	 * `array_chunk()`: that built a second full copy of the row set — every row, re-grouped
	 * — on top of the one the caller holds, and the whole point of this path is that peak
	 * memory stays flat whatever the window holds.
	 *
	 * @param string                                         $placeholder One row's placeholder group.
	 * @param iterable<array<string,mixed>>                  $rows        List or generator.
	 * @param callable(array<string,mixed>):array<int,mixed> $bind        Bound values for one row.
	 * @throws \RuntimeException When a chunk fails to write.
	 * @phpstan-param literal-string $columns
	 * @phpstan-param literal-string $placeholder
	 * @phpstan-param literal-string $assignments
	 */
	private function upsert_rows( string $table, string $columns, string $placeholder, iterable $rows, callable $bind, string $assignments ): int {
		$written = 0;
		$chunk   = array();

		foreach ( $rows as $row ) {
			$chunk[] = $bind( $row );

			if ( count( $chunk ) >= self::INSERT_CHUNK ) {
				$written += $this->write_upsert_chunk( $table, $columns, $placeholder, $chunk, $assignments );
				$chunk    = array();
			}
		}

		if ( array() !== $chunk ) {
			$written += $this->write_upsert_chunk( $table, $columns, $placeholder, $chunk, $assignments );
		}

		return $written;
	}

	/**
	 * Write one bound chunk as a single multi-row upsert.
	 *
	 * @param array<int,array<int,mixed>> $chunk One entry per row, already bound.
	 * @throws \RuntimeException When the chunk fails to write.
	 * @phpstan-param literal-string $columns
	 * @phpstan-param literal-string $placeholder
	 * @phpstan-param literal-string $assignments
	 */
	private function write_upsert_chunk( string $table, string $columns, string $placeholder, array $chunk, string $assignments ): int {
		global $wpdb;

		$args = array( $table );
		foreach ( $chunk as $values ) {
			foreach ( $values as $value ) {
				$args[] = $value;
			}
		}

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholder count is built from the row set.
		$sql = Sql::prepare(
			'INSERT INTO %i (' . $columns . ') VALUES '
			. implode( ', ', array_fill( 0, count( $chunk ), $placeholder ) )
			. ' ON DUPLICATE KEY UPDATE ' . $assignments,
			$args
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$result = $wpdb->query( $sql );

		if ( false === $result ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal rollup failure; the exception is logged, not rendered.
			throw new \RuntimeException( 'Durabl: failed to write ' . count( $chunk ) . " aggregate rows into {$table}: {$wpdb->last_error}" );
		}

		return (int) $result;
	}

	/**
	 * `%d, %d, …` for a counter column list.
	 *
	 * @param string[] $columns
	 * @phpstan-return literal-string
	 */
	private function int_placeholders( array $columns ): string {
		return implode( ', ', array_fill( 0, count( $columns ), '%d' ) );
	}

	/**
	 * `(`a`, `b`, …) SELECT <expr> AS `a`, <expr> AS `b`, …` for an `INSERT … SELECT`.
	 *
	 * Both clauses are generated from one ordered map. An `INSERT … SELECT` is correct only
	 * while its target columns and the values it selects line up one for one, and written as
	 * two separate lists that correspondence rests on nothing but care — in a statement of
	 * sixteen columns neither a reader nor a static analyser can check it. The aliases are
	 * ignored by the server, which maps positionally; they are there so the pairing is
	 * visible in the statement too.
	 *
	 * @param array<string,string> $columns Target column => expression selecting its value,
	 *                                      in the order the statement writes them.
	 *
	 * @phpstan-param array<string, literal-string> $columns
	 * @phpstan-return literal-string
	 */
	private function insert_select( array $columns ): string {
		// No owner, no write. A fold that cannot name its blog would otherwise stamp `0`,
		// which in these tables is not the network's row but nobody's: unreadable by every
		// report and untouched by the blog-deletion purge. Raising leaves the watermark where
		// it is, so the window is folded properly once the blog resolves.
		BlogScope::assert_owner( 'traffic_*' );

		// Owner first, and as an integer *literal* rather than a placeholder: every caller
		// passes its bound arguments positionally, so a placeholder here would shift all of
		// them by one and the misalignment would be silent in a sixteen-column statement.
		// The value is an int by construction ({@see BlogScope::current()}), so there is
		// nothing to bind.
		$columns = array( BlogScope::COLUMN => (string) BlogScope::current() ) + $columns;

		$targets = array();
		$values  = array();

		foreach ( $columns as $column => $expression ) {
			$targets[] = '`' . $column . '`';
			$values[]  = $expression . ' AS `' . $column . '`';
		}

		// @phpstan-ignore return.type (not written as literals: the owner, BlogScope::current(), an int, and the column names, which are the keys of the callers' literal maps and of the MetricColumns maps built from COLUMNS.)
		return '(' . implode( ', ', $targets ) . ') SELECT ' . implode( ', ', $values );
	}

	/**
	 * `%s, %s, …` for an `IN` list of dimension keys, one placeholder per key; the caller
	 * binds the keys in the same order.
	 *
	 * @param string[] $dimensions Vocabulary keys.
	 * @phpstan-return literal-string
	 */
	private function dimension_in_list( array $dimensions ): string {
		return implode( ', ', array_fill( 0, count( $dimensions ), '%s' ) );
	}

	/**
	 * `( SELECT 0 AS `n` UNION ALL … ) AS `d`` — one row per dimension of a batched scan,
	 * which is what expands one pass over the log into a row per (log row, dimension).
	 *
	 * An integer index rather than the dimension name: it is compared once per expanded row
	 * and returned on every group, so it stays four bytes wide and out of collation
	 * questions. Purely positional; the reader maps it back by list order.
	 *
	 * @phpstan-return literal-string
	 */
	private function dimension_index_table( int $count ): string {
		$parts = array_map(
			static function ( int $index ): string {
				return 'SELECT ' . $index . ' AS `n`';
			},
			range( 0, max( 1, $count ) - 1 )
		);

		// @phpstan-ignore return.type (the only part not written here is each index, an int from range().)
		return '( ' . implode( ' UNION ALL ', $parts ) . ' ) AS `d`';
	}

	/**
	 * `CASE `d`.`n` WHEN 0 THEN <expr> … END` — the label an expanded row stands for. Only
	 * the matching branch is evaluated, so the batch pays for one label expression per row.
	 *
	 * @param array<string,string> $exprs Label expressions from the dimension vocabulary,
	 *                                    never from input, in index order.
	 *
	 * @phpstan-param array<string, literal-string> $exprs
	 * @phpstan-return literal-string
	 */
	private function dimension_label_case( array $exprs ): string {
		$parts = array();
		foreach ( array_values( $exprs ) as $index => $expr ) {
			$parts[] = 'WHEN ' . $index . ' THEN ' . $expr;
		}

		// @phpstan-ignore return.type (the only part not written as a literal is each index, an int from array_values().)
		return 'CASE `d`.`n` ' . implode( ' ', $parts ) . ' END';
	}

	/**
	 * Bucket-start expression as a UTC epoch integer, for the reads whose rows PHP
	 * shapes. See rule 3 of the class docblock.
	 *
	 * @param string $column Quoted column reference.
	 * @phpstan-param literal-string $column
	 * @phpstan-return literal-string
	 */
	private function bucket_expr( string $column, string $resolution ): string {
		$width = AnalyticsTier::bucket_seconds( $resolution );

		// @phpstan-ignore return.type (the only part not written here is the bucket width, an int.)
		return 'FLOOR(' . TimeSeriesHelper::epoch_sql( $column ) . ' / ' . $width . ') * ' . $width;
	}

	/**
	 * Bucket-start expression as a `DATETIME`, for the writes that compute their target
	 * key in the server.
	 *
	 * A lexical truncation of the stored value rather than `FROM_UNIXTIME(<epoch>)`:
	 * zeroing the calendar fields below the bucket width touches no timezone, so it is
	 * the same grid {@see self::bucket_expr()} produces.
	 *
	 * @param string $column Quoted column reference.
	 * @throws \InvalidArgumentException When the resolution has no datetime form.
	 * @phpstan-param literal-string $column
	 * @phpstan-return literal-string
	 */
	private function bucket_datetime_expr( string $column, string $resolution ): string {
		if ( ! isset( self::BUCKET_DATETIME_MASKS[ $resolution ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal programming error; hardcoded resolution keys only.
			throw new \InvalidArgumentException( "Durabl: {$resolution} has no datetime bucket expression." );
		}

		// The mask's percent signs are already doubled, so they survive Sql::prepare().
		$mask = self::BUCKET_DATETIME_MASKS[ $resolution ];

		return "DATE_FORMAT({$column}, '{$mask}')";
	}

	/**
	 * Representative-column select for the dimensions carrying them, or '' for the rest.
	 *
	 * `MAX()` because these are display values, not measures: any deterministic pick is
	 * as correct as another, but it has to be the *same* pick on both sources or a path's
	 * host would flip between them. One fragment serves both because `request_logs` and
	 * `traffic_crawlers` name these columns identically — keep it that way rather than
	 * branching per source.
	 *
	 * @phpstan-return literal-string
	 */
	private function representative_select( string $dimension ): string {
		return CrawlerDimensions::has_representatives( $dimension )
			? $this->representative_max_select()
			: '';
	}

	/**
	 * `, MAX(`host`) AS `host`, MAX(`request_type`) AS `request_type`` — selected
	 * unconditionally by the reads that span dimensions, and ignored on the ones that do
	 * not carry representatives.
	 *
	 * @phpstan-return literal-string
	 */
	private function representative_max_select(): string {
		$parts = array();
		foreach ( CrawlerMetrics::REPRESENTATIVE_COLUMNS as $column ) {
			$parts[] = ', MAX(`' . $column . '`) AS `' . $column . '`';
		}

		return implode( '', $parts );
	}

	/**
	 * Guard a $wpdb result set into an array.
	 *
	 * @param mixed $rows Result of $wpdb->get_results( …, ARRAY_A ).
	 * @return array<int,array<string,mixed>>
	 */
	private function rows( $rows ): array {
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Normalise one dimension query row: the bucket stays a UTC epoch, metrics become ints.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function shape_dimension_row( array $row ): array {
		$shaped = TrafficMetrics::from_row( $row );

		$shaped['bucket_ts'] = (int) $row['bucket_ts'];
		$shaped['label']     = (string) ( $row['label'] ?? '' );

		return $shaped;
	}

	/**
	 * Normalise one crawler query row.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private function shape_crawler_row( array $row ): array {
		$shaped = CrawlerMetrics::from_row( $row );

		$shaped['bucket_ts']    = (int) $row['bucket_ts'];
		$shaped['crawler_code'] = (string) ( $row['crawler_code'] ?? '' );
		$shaped['status_class'] = (int) ( $row['status_class'] ?? CrawlerDimensions::STATUS_CLASS_ALL );
		$shaped['label']        = (string) ( $row['label'] ?? '' );
		$shaped['host']         = (string) ( $row['host'] ?? '' );
		$shaped['request_type'] = (string) ( $row['request_type'] ?? '' );

		return $shaped;
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
