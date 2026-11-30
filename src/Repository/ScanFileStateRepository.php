<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\ScanFileState;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * The delta walk's `(size, mtime)` baseline, one row per monitored file.
 *
 * Generation tokens are random strings compared for equality only: a row
 * "seen by generation X" carries `last_seen_token = X`, and the reconcile's
 * delete repeats `last_seen_token <> X` in its own WHERE clause, so a row a
 * restricted pass re-stamped with X after it was selected is never deleted.
 *
 * Stamping is what makes a write happen at all for a file nothing changed, so
 * `upsert_batch()` takes a **nullable** token: without one it writes `size` and
 * `mtime` and leaves the column alone, and the caller passes only the rows it
 * actually saw change. Only a generation that is going to reconcile needs the
 * mark — see `Service\FileDeltaScanService`.
 */
class ScanFileStateRepository {

	/** Rows per statement. */
	public const CHUNK = 500;

	/**
	 * Stored `(size, mtime)` for a set of paths.
	 *
	 * @param string[] $rel_path_hashes
	 * @return array<string,array{size:int,mtime:int}> Keyed by rel_path_hash.
	 */
	public function stat_by_hashes( array $rel_path_hashes ): array {
		if ( empty( $rel_path_hashes ) ) {
			return array();
		}
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `rel_path_hash`, `size`, `mtime` FROM %i WHERE `rel_path_hash` IN (' . implode( ', ', array_fill( 0, count( $rel_path_hashes ), '%s' ) ) . ')',
				array_merge( array( ScanFileState::table() ), array_values( $rel_path_hashes ) )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['rel_path_hash'] ] = array(
				'size'  => (int) $row['size'],
				'mtime' => (int) $row['mtime'],
			);
		}
		return $out;
	}

	/**
	 * Records what a generation saw: size, mtime and — with a token — its mark.
	 *
	 * @param string|null                                          $token Null leaves `last_seen_token` untouched.
	 * @param array<int,array{rel_path:string,size:int,mtime:int}> $rows
	 * @return bool False when a statement failed.
	 */
	public function upsert_batch( ?string $token, array $rows, int $now ): bool {
		global $wpdb;

		$stamp   = null !== $token;
		$columns = '(`rel_path`, `rel_path_hash`, `size`, `mtime`, ' . ( $stamp ? '`last_seen_token`, ' : '' ) . '`updated_at`)';
		$tuple   = '(%s, %s, %d, %d, ' . ( $stamp ? '%s, ' : '' ) . '%s)';
		$update  = '`size` = VALUES(`size`), `mtime` = VALUES(`mtime`), '
			. ( $stamp ? '`last_seen_token` = VALUES(`last_seen_token`), ' : '' )
			. '`updated_at` = VALUES(`updated_at`)';

		$ok = true;
		$at = gmdate( 'Y-m-d H:i:s', $now );
		foreach ( array_chunk( $rows, self::CHUNK ) as $chunk ) {
			$tuples = array();
			$values = array( ScanFileState::table() );
			foreach ( $chunk as $row ) {
				$tuples[] = $tuple;
				array_push( $values, $row['rel_path'], md5( $row['rel_path'] ), $row['size'], $row['mtime'] );
				if ( $stamp ) {
					$values[] = $token;
				}
				$values[] = $at;
			}
			$sql = 'INSERT INTO %i ' . $columns . ' VALUES ' . implode( ', ', $tuples ) . ' ON DUPLICATE KEY UPDATE ' . $update;
			if ( false === $wpdb->query( Sql::prepare( $sql, $values ) ) ) {
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * Rows not seen by generation $token, after an id, in id order.
	 *
	 * @return array<int,string> id => rel_path
	 */
	public function unseen_after( int $after_id, string $token, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `rel_path` FROM %i WHERE `id` > %d AND `last_seen_token` <> %s ORDER BY `id` LIMIT %d',
				ScanFileState::table(),
				$after_id,
				$token,
				max( 1, $limit )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['rel_path'];
		}
		return $out;
	}

	/**
	 * Deletes the listed rows that are still unseen by $token and answers which
	 * ones actually went — a row re-stamped with $token in between stays.
	 *
	 * @param int[] $ids
	 * @return int[]|null Removed ids; null when the delete failed.
	 */
	public function delete_unseen( array $ids, string $token ): ?array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		global $wpdb;

		$table = ScanFileState::table();
		$list  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		if ( false === $wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `id` IN (' . $list . ') AND `last_seen_token` <> %s', array_merge( array( $table ), $ids, array( $token ) ) ) ) ) {
			return null;
		}
		$left = array_map( 'intval', (array) $wpdb->get_col( Sql::prepare( 'SELECT `id` FROM %i WHERE `id` IN (' . $list . ')', array_merge( array( $table ), $ids ) ) ) );
		return array_values( array_diff( $ids, $left ) );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
