<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\ScanLog;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

class ScanLogsRepository {

	/** Hard ceiling on rows returned by a single find_by_run() call. */
	public const MAX_LIMIT = 500;

	private const SELECT_COLS = '`id`, `scan_run_id`, `check_id`, `level`, `event`, `message`, `context`, `created_at`';

	/**
	 * Persists a single log entry.
	 *
	 * Fire-and-forget: the hydrated row is never needed by the caller
	 * (ScanLogger discards it), so we deliberately skip the post-insert SELECT
	 * to keep logging to a single write per entry.
	 *
	 * @param array<string,mixed> $context Already-sanitised, JSON-safe context.
	 */
	public function insert(
		int $scan_run_id,
		?string $check_id,
		string $level,
		string $event,
		string $message,
		array $context = array()
	): void {
		global $wpdb;

		$table        = ScanLog::table();
		$context_json = empty( $context ) ? null : wp_json_encode( $context );

		$columns = array( '`scan_run_id`', '`check_id`', '`level`', '`event`', '`message`', '`context`', '`created_at`' );
		$values  = array( $table );

		// Emit literal NULL for nullable columns; Sql::prepare() coerces a
		// null %s to an empty string, which would store '' rather than SQL NULL.
		$placeholders = array(
			'%d',
			null === $check_id ? 'NULL' : '%s',
			'%s',
			'%s',
			'%s',
			null === $context_json ? 'NULL' : '%s',
			'%s',
		);

		$values[] = $scan_run_id;
		if ( null !== $check_id ) {
			$values[] = $check_id;
		}
		$values[] = $level;
		$values[] = $event;
		$values[] = $message;
		if ( null !== $context_json ) {
			$values[] = $context_json;
		}
		// Write created_at explicitly in UTC to match the rest of the scan stack
		// (scan_runs.started_at, scan_issues.updated_at). Relying on the column's
		// DEFAULT CURRENT_TIMESTAMP would store DB-session-local time instead.
		$values[] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'INSERT INTO %i (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $placeholders ) . ')',
				...$values
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Fetch logs for a single run, ordered ascending by id for stable display.
	 *
	 * Supported $filters keys: level, check_id, event.
	 *
	 *  - With $after_id: returns rows with id > $after_id (incremental polling).
	 *  - Without $after_id: returns the most recent $limit rows, then reorders
	 *    them ascending so the caller can append them in chronological order.
	 *
	 * @param array<string,mixed> $filters
	 * @return ScanLog[]
	 */
	public function find_by_run( int $scan_run_id, array $filters, int $limit, ?int $after_id = null ): array {
		global $wpdb;

		$table = ScanLog::table();
		$limit = max( 1, min( self::MAX_LIMIT, $limit ) );

		$where  = array( '`scan_run_id` = %d' );
		$params = array( $table, $scan_run_id );

		if ( ! empty( $filters['level'] ) ) {
			$where[]  = '`level` = %s';
			$params[] = (string) $filters['level'];
		}

		if ( ! empty( $filters['check_id'] ) ) {
			$where[]  = '`check_id` = %s';
			$params[] = (string) $filters['check_id'];
		}

		if ( ! empty( $filters['event'] ) ) {
			$where[]  = '`event` = %s';
			$params[] = (string) $filters['event'];
		}

		if ( null !== $after_id ) {
			$where[]  = '`id` > %d';
			$params[] = $after_id;
		}

		$where_sql = ' WHERE ' . implode( ' AND ', $where );

		// Incremental polling reads forward (id ASC); the initial fetch reads the
		// newest rows (id DESC) so a busy run shows its latest activity, then we
		// reverse to ascending for chronological display.
		$order        = null === $after_id ? 'DESC' : 'ASC';
		$items_params = array_merge( $params, array( $limit ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql  = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i' . $where_sql . ' ORDER BY `id` ' . $order . ' LIMIT %d',
			...$items_params
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$rows = is_array( $rows ) ? $rows : array();
		if ( 'DESC' === $order ) {
			$rows = array_reverse( $rows );
		}

		return array_map( array( ScanLog::class, 'from_row' ), $rows );
	}

	public function count_by_run( int $scan_run_id ): int {
		global $wpdb;

		$table = ScanLog::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		return (int) $wpdb->get_var(
			Sql::prepare( 'SELECT COUNT(*) FROM %i WHERE `scan_run_id` = %d', $table, $scan_run_id )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Deletes all logs belonging to the given run IDs.
	 *
	 * @param int[] $run_ids
	 */
	public function delete_by_run_ids( array $run_ids ): void {
		if ( empty( $run_ids ) ) {
			return;
		}

		global $wpdb;

		$table        = ScanLog::table();
		$placeholders = implode( ', ', array_fill( 0, count( $run_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `scan_run_id` IN (' . $placeholders . ')',
				array_merge( array( $table ), array_map( 'intval', $run_ids ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Re-attributes a run's newest rows of the given levels to another run (how an aborted
	 * run ended, kept in the retained run's log). Rows keep their ids and times, so they read
	 * after that run's own.
	 *
	 * @param string[] $levels `ScanLog::LEVEL_*` values.
	 */
	public function move_levels( int $from_run_id, int $to_run_id, array $levels, int $limit ): void {
		if ( empty( $levels ) || $limit <= 0 ) {
			return;
		}

		global $wpdb;

		$table        = ScanLog::table();
		$placeholders = implode( ', ', array_fill( 0, count( $levels ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `scan_run_id` = %d WHERE `scan_run_id` = %d AND `level` IN (' . $placeholders . ') ORDER BY `id` DESC LIMIT %d',
				array_merge( array( $table, $to_run_id, $from_run_id ), array_values( $levels ), array( $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Keeps the newest $keep_latest of a run's rows written after its latest $event row and
	 * deletes the older ones among them; that row and everything before it stay. A no-op
	 * when the run has no $event row or no more than $keep_latest rows after it.
	 */
	public function delete_oldest_after_event( int $scan_run_id, string $event, int $keep_latest ): void {
		if ( $keep_latest <= 0 ) {
			return;
		}

		global $wpdb;

		$table = ScanLog::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$anchor = $wpdb->get_var(
			Sql::prepare(
				'SELECT `id` FROM %i WHERE `scan_run_id` = %d AND `event` = %s ORDER BY `id` DESC LIMIT 1',
				$table,
				$scan_run_id,
				$event
			)
		);
		if ( null === $anchor ) {
			return;
		}

		// id of the keep_latest-th newest row after the anchor; older ones after it go.
		$cutoff = $wpdb->get_var(
			Sql::prepare(
				'SELECT `id` FROM %i WHERE `scan_run_id` = %d AND `id` > %d ORDER BY `id` DESC LIMIT 1 OFFSET %d',
				$table,
				$scan_run_id,
				(int) $anchor,
				$keep_latest - 1
			)
		);
		if ( null === $cutoff ) {
			return;
		}

		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `scan_run_id` = %d AND `id` > %d AND `id` < %d',
				$table,
				$scan_run_id,
				(int) $anchor,
				(int) $cutoff
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Enforces the per-run row cap: keeps the newest $keep_latest rows and deletes
	 * older non-summary rows. Summary rows are preserved so the run's headline
	 * markers survive the trim. A no-op when the run holds fewer than $keep_latest
	 * rows (the OFFSET query returns null).
	 */
	public function delete_oldest_for_run( int $scan_run_id, int $keep_latest ): void {
		if ( $keep_latest <= 0 ) {
			return;
		}

		global $wpdb;

		$table = ScanLog::table();

		// id of the keep_latest-th newest row; anything older than it is over the cap.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$cutoff = $wpdb->get_var(
			Sql::prepare(
				'SELECT `id` FROM %i WHERE `scan_run_id` = %d ORDER BY `id` DESC LIMIT 1 OFFSET %d',
				$table,
				$scan_run_id,
				$keep_latest - 1
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $cutoff ) {
			return;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `scan_run_id` = %d AND `id` < %d AND `level` != %s',
				$table,
				$scan_run_id,
				(int) $cutoff,
				ScanLog::LEVEL_SUMMARY
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// If old summary rows alone still keep the run over the cap, enforce the
		// hard ceiling by deleting the oldest remaining rows regardless of level.
		// This preserves summaries where practical, but never allows unbounded
		// growth for a single scan run.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$hard_cutoff = $wpdb->get_var(
			Sql::prepare(
				'SELECT `id` FROM %i WHERE `scan_run_id` = %d ORDER BY `id` DESC LIMIT 1 OFFSET %d',
				$table,
				$scan_run_id,
				$keep_latest - 1
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $hard_cutoff ) {
			return;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `scan_run_id` = %d AND `id` < %d',
				$table,
				$scan_run_id,
				(int) $hard_cutoff
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}
