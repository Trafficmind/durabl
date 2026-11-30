<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\ScanFileBackup;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// Repositories run direct, uncached, dynamically-built queries by design.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

/**
 * The records of the files the scanner deleted ({@see ScanFileBackup}). Times are UTC
 * `Y-m-d H:i:s`, supplied by the caller.
 */
class ScanFileBackupsRepository {

	/**
	 * Store one record; the new id, or null when the row was not written.
	 *
	 * @param array{token:string,file_path:string,size:int,sha256:string,file_mode:int,finding_type:string,deleted_by:int,expires_at:string,created_at:string} $row
	 */
	public function insert( array $row ): ?int {
		global $wpdb;

		$result = $wpdb->insert(
			ScanFileBackup::table(),
			array(
				'token'        => $row['token'],
				'path_hash'    => md5( $row['file_path'] ),
				'file_path'    => $row['file_path'],
				'size'         => $row['size'],
				'sha256'       => $row['sha256'],
				'file_mode'    => $row['file_mode'],
				'finding_type' => $row['finding_type'],
				'deleted_by'   => $row['deleted_by'],
				'state'        => ScanFileBackup::STATE_STORED,
				'expires_at'   => $row['expires_at'],
				'created_at'   => $row['created_at'],
			),
			array( '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%s', '%s' )
		);

		return false === $result ? null : (int) $wpdb->insert_id;
	}

	public function find( int $id ): ?ScanFileBackup {
		global $wpdb;

		$row = $wpdb->get_row(
			Sql::prepare( 'SELECT * FROM %i WHERE `id` = %d', ScanFileBackup::table(), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? ScanFileBackup::from_row( $row ) : null;
	}

	/**
	 * One page of the copies that can still be restored, newest first.
	 *
	 * @return ScanFileBackup[]
	 */
	public function list_stored( string $now, int $limit, int $offset = 0 ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT * FROM %i WHERE `state` = %s AND `expires_at` > %s ORDER BY `created_at` DESC, `id` DESC LIMIT %d OFFSET %d',
				ScanFileBackup::table(),
				ScanFileBackup::STATE_STORED,
				$now,
				$limit,
				$offset
			),
			ARRAY_A
		);

		return array_map( array( ScanFileBackup::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** How many copies can still be restored, whatever page is shown. */
	public function count_stored( string $now ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(*) FROM %i WHERE `state` = %s AND `expires_at` > %s',
				ScanFileBackup::table(),
				ScanFileBackup::STATE_STORED,
				$now
			)
		);
	}

	/** Bytes held by the copies that are still stored. */
	public function stored_bytes(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COALESCE(SUM(`size`), 0) FROM %i WHERE `state` = %s',
				ScanFileBackup::table(),
				ScanFileBackup::STATE_STORED
			)
		);
	}

	/**
	 * Mark a stored copy restored. False when it was not stored any more — the guard that
	 * lets one of two concurrent restores win.
	 */
	public function mark_restored( int $id, string $now ): bool {
		global $wpdb;

		$result = $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `state` = %s, `restored_at` = %s WHERE `id` = %d AND `state` = %s',
				ScanFileBackup::table(),
				ScanFileBackup::STATE_RESTORED,
				$now,
				$id,
				ScanFileBackup::STATE_STORED
			)
		);

		return 1 === $result;
	}

	/**
	 * Records past their retention period, whatever their state, oldest first.
	 *
	 * @return ScanFileBackup[]
	 */
	public function find_expired( string $now, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT * FROM %i WHERE `expires_at` <= %s ORDER BY `expires_at` ASC, `id` ASC LIMIT %d',
				ScanFileBackup::table(),
				$now,
				$limit
			),
			ARRAY_A
		);

		return array_map( array( ScanFileBackup::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/** Put a copy claimed by a restore that then failed back among the restorable ones. */
	public function reopen( int $id ): void {
		global $wpdb;

		$wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `state` = %s, `restored_at` = NULL WHERE `id` = %d',
				ScanFileBackup::table(),
				ScanFileBackup::STATE_STORED,
				$id
			)
		);
	}

	public function delete( int $id ): void {
		global $wpdb;

		$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `id` = %d', ScanFileBackup::table(), $id ) );
	}
}
