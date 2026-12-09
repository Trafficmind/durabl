<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\ScanHistoryEntry;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

class ScanHistoryRepository {

	/**
	 * Stores what a run scanned; a second write for the same run replaces the first.
	 *
	 * @param string $finished_at UTC, `Y-m-d H:i:s`.
	 */
	public function record( int $run_id, string $finished_at, int $scanned_files ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$wpdb->query(
			Sql::prepare(
				'INSERT INTO %i (`run_id`, `finished_at`, `scanned_files`) VALUES (%d, %s, %d) ON DUPLICATE KEY UPDATE `finished_at` = VALUES(`finished_at`), `scanned_files` = VALUES(`scanned_files`)',
				ScanHistoryEntry::table(),
				$run_id,
				$finished_at,
				max( 0, $scanned_files )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * The entries finished since a moment, oldest first.
	 *
	 * @param string $since UTC, `Y-m-d H:i:s`.
	 * @return ScanHistoryEntry[]
	 */
	public function since( string $since, int $limit ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `run_id`, `finished_at`, `scanned_files` FROM ( SELECT `id`, `run_id`, `finished_at`, `scanned_files` FROM %i WHERE `finished_at` >= %s ORDER BY `finished_at` DESC, `id` DESC LIMIT %d ) AS `newest` ORDER BY `finished_at` ASC, `id` ASC',
				ScanHistoryEntry::table(),
				$since,
				max( 1, $limit )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map(
			static function ( array $row ): ScanHistoryEntry {
				return ScanHistoryEntry::from_row( $row );
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Deletes the entries finished before a moment.
	 *
	 * @param string $before UTC, `Y-m-d H:i:s`.
	 */
	public function delete_before( string $before ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `finished_at` < %s', ScanHistoryEntry::table(), $before ) );
	}

	/**
	 * Keeps the newest entries and deletes the rest.
	 */
	public function keep_newest( int $keep ): void {
		global $wpdb;

		$table = ScanHistoryEntry::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$cut = $wpdb->get_row(
			Sql::prepare(
				'SELECT `finished_at`, `id` FROM %i ORDER BY `finished_at` DESC, `id` DESC LIMIT 1 OFFSET %d',
				$table,
				max( 1, $keep ) - 1
			),
			ARRAY_A
		);
		if ( ! is_array( $cut ) ) {
			return;
		}

		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `finished_at` < %s OR ( `finished_at` = %s AND `id` < %d )',
				$table,
				$cut['finished_at'],
				$cut['finished_at'],
				(int) $cut['id']
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}
