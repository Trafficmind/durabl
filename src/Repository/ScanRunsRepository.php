<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

class ScanRunsRepository {

	private const SELECT_COLS = '`id`, `status`, `started_at`, `finished_at`, `duration`, `issue_count`, `count_critical`, `count_high`, `count_medium`, `count_low`, `error`, `created_at`, `updated_at`';

	public function has_active_run(): bool {
		global $wpdb;

		$table = ScanRun::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$count = (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(*) FROM %i WHERE `status` IN (%s, %s)',
				$table,
				ScanRun::STATUS_PENDING,
				ScanRun::STATUS_RUNNING
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count > 0;
	}

	public function find( int $id ): ?ScanRun {
		global $wpdb;

		$table = ScanRun::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = Sql::prepare( 'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `id` = %d', $table, $id );
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? ScanRun::from_row( $row ) : null;
	}

	/**
	 * The most recent run that ran to a natural end (complete or timed-out),
	 * ordered by finish time. Only one finished run is ever retained
	 * ({@see \Durabl\Plugin\Service\ScanRunService::delete_old_finished_runs()}),
	 * so this is the run a digest notification reports on. Returns null when no
	 * such run exists.
	 */
	public function latest_finished(): ?ScanRun {
		global $wpdb;

		$table = ScanRun::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `status` IN (%s, %s) AND `finished_at` IS NOT NULL ORDER BY `finished_at` DESC LIMIT 1',
			$table,
			ScanRun::STATUS_COMPLETE,
			ScanRun::STATUS_TIMED_OUT
		);
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? ScanRun::from_row( $row ) : null;
	}

	/**
	 * The newest run that completed on its own — the one a stopped, timed-out or failed
	 * run must not take the place of. Optionally leaves one run out (the aborted run
	 * itself, which is not complete anyway; the argument keeps a caller from needing that
	 * to be true).
	 */
	public function latest_complete( int $except_id = 0 ): ?ScanRun {
		global $wpdb;

		$table = ScanRun::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `status` = %s AND `finished_at` IS NOT NULL AND `id` != %d ORDER BY `finished_at` DESC, `id` DESC LIMIT 1',
			$table,
			ScanRun::STATUS_COMPLETE,
			$except_id
		);
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? ScanRun::from_row( $row ) : null;
	}

	/**
	 * The newest *closed* run — the one retention actually keeps. Unlike
	 * {@see self::latest_finished()} this also accepts `stopped` and `failed`,
	 * because {@see self::get_old_finished_ids()} counts those as finished too
	 * (`delete_old_finished_runs()` prunes by that list): where no complete run exists a
	 * stopped or failed run is the one retained, so scoping to complete/timed-out only would
	 * report on nothing at all. While a complete run exists an aborted run is discarded
	 * ({@see \Durabl\Plugin\Service\ScanRunService::conclude_aborted_run()}) and this is it.
	 *
	 * A failed run is closed like the others (`ScanRunService::fail_run()`), so this
	 * is the run the scan page shows after a failure too. `finished_at IS NOT NULL`
	 * keeps out the `failed` rows earlier builds stamped without closing the run,
	 * which carry no finish time and no final counts. Ties on
	 * `finished_at` (same-second stop of a run that just completed) fall back to
	 * the higher id so the result is deterministic.
	 */
	public function latest_closed(): ?ScanRun {
		global $wpdb;

		$table = ScanRun::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `status` IN (%s, %s, %s, %s) AND `finished_at` IS NOT NULL ORDER BY `finished_at` DESC, `id` DESC LIMIT 1',
			$table,
			ScanRun::STATUS_COMPLETE,
			ScanRun::STATUS_TIMED_OUT,
			ScanRun::STATUS_STOPPED,
			ScanRun::STATUS_FAILED
		);
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? ScanRun::from_row( $row ) : null;
	}

	/**
	 * One page of the scan runs with the total they are a page of.
	 *
	 * @param array<string, mixed> $filters Optional status.
	 * @return array{data: ScanRun[], total: int}
	 */
	public function find_all( array $filters, int $page, int $per_page ): array {
		global $wpdb;

		$table  = ScanRun::table();
		$offset = max( 0, ( $page - 1 ) * $per_page );
		$where  = array();
		$params = array( $table );

		if ( ! empty( $filters['status'] ) ) {
			$where[]  = '`status` = %s';
			$params[] = $filters['status'];
		}

		$where_sql = array() !== $where ? ' WHERE ' . implode( ' AND ', $where ) : '';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count_sql = Sql::prepare( 'SELECT COUNT(*) FROM %i' . $where_sql, ...$params );
		$total     = (int) $wpdb->get_var( $count_sql );

		$items_params = array_merge( $params, array( $per_page, $offset ) );
		$items_sql    = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i' . $where_sql . ' ORDER BY `created_at` DESC LIMIT %d OFFSET %d',
			...$items_params
		);
		$rows         = $wpdb->get_results( $items_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'data'  => array_map( array( ScanRun::class, 'from_row' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * True when at least one scan run exists (any status). Used by the
	 * un-ignore flow to refuse restoring an issue when there's no run for
	 * it to surface under.
	 */
	public function has_any_run(): bool {
		global $wpdb;

		$table = ScanRun::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$count = (int) $wpdb->get_var(
			Sql::prepare( 'SELECT COUNT(*) FROM %i', $table )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count > 0;
	}

	public function create(): ?ScanRun {
		global $wpdb;

		$table = ScanRun::table();
		$now   = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$wpdb->query( Sql::prepare( 'INSERT INTO %i (`status`, `created_at`, `updated_at`) VALUES (%s, %s, %s)', $table, 'pending', $now, $now ) );

		$insert_id = (int) $wpdb->insert_id;
		return $insert_id > 0 ? $this->find( $insert_id ) : null;
	}

	public function mark_started_if_pending( int $id ): ?ScanRun {
		global $wpdb;

		$table = ScanRun::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `status` = %s, `started_at` = %s WHERE `id` = %d AND `status` = %s',
				$table,
				ScanRun::STATUS_RUNNING,
				gmdate( 'Y-m-d H:i:s' ),
				$id,
				ScanRun::STATUS_PENDING
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return 1 === (int) $wpdb->rows_affected ? $this->find( $id ) : null;
	}

	public function mark_stopped_if_active( int $id ): bool {
		global $wpdb;

		$table = ScanRun::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `status` = %s WHERE `id` = %d AND `status` IN (%s, %s)',
				$table,
				ScanRun::STATUS_STOPPED,
				$id,
				ScanRun::STATUS_PENDING,
				ScanRun::STATUS_RUNNING
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Returns IDs of all closed runs except the given one.
	 *
	 * @return int[]
	 */
	public function get_old_finished_ids( int $keep_id ): array {
		global $wpdb;

		$table = ScanRun::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$rows = $wpdb->get_col(
			Sql::prepare(
				'SELECT `id` FROM %i WHERE `status` IN (%s, %s, %s, %s) AND `id` != %d',
				$table,
				ScanRun::STATUS_COMPLETE,
				ScanRun::STATUS_FAILED,
				ScanRun::STATUS_TIMED_OUT,
				ScanRun::STATUS_STOPPED,
				$keep_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'intval', is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Deletes runs by their IDs.
	 *
	 * @param int[] $ids
	 */
	public function delete_by_ids( array $ids ): void {
		if ( empty( $ids ) ) {
			return;
		}

		global $wpdb;

		$table        = ScanRun::table();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `id` IN (' . $placeholders . ')',
				array_merge( array( $table ), $ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Update the whitelisted columns of one run and return it as stored.
	 *
	 * @param array<string, mixed> $fields Column => value; columns outside {@see ScanRun::column_formats()} are ignored.
	 */
	public function update( int $id, array $fields ): ?ScanRun {
		global $wpdb;

		$table   = ScanRun::table();
		$formats = ScanRun::column_formats();
		$allowed = array_intersect_key( $fields, $formats );

		if ( empty( $allowed ) ) {
			return $this->find( $id );
		}

		$allowed['updated_at'] = current_time( 'mysql', true );

		$set_clauses = array();
		$params      = array( $table );

		foreach ( $allowed as $col => $val ) {
			$set_clauses[] = '%i = ' . $formats[ $col ];
			$params[]      = $col;
			$params[]      = $val;
		}

		$params[] = $id;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql = Sql::prepare( 'UPDATE %i SET ' . implode( ', ', $set_clauses ) . ' WHERE `id` = %d', ...$params );
		$wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $this->find( $id );
	}
}
