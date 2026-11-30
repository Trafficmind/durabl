<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\CdnRetiredObject;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// Repositories run direct, uncached, dynamically-built queries by design.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * The CDN objects waiting out their grace period before the push deletes them
 * ({@see CdnRetiredObject}). Written by the push alone, under its network lock.
 */
class CdnRetiredObjectsRepository {

	/** Entries per INSERT / DELETE statement. */
	private const CHUNK_SIZE = 200;

	/**
	 * Record objects as retired at `$retired_at` (UTC `Y-m-d H:i:s`).
	 *
	 * @param array<int,array{rel_path_hash:string,remote_key:string}> $objects
	 */
	public function retire( array $objects, string $retired_at ): void {
		global $wpdb;

		$objects = array_values(
			array_filter(
				$objects,
				static function ( array $retired ): bool {
					return '' !== $retired['remote_key'];
				}
			)
		);

		foreach ( array_chunk( $objects, self::CHUNK_SIZE ) as $chunk ) {
			$values = array( CdnRetiredObject::table() );
			foreach ( $chunk as $object ) {
				$values[] = $object['rel_path_hash'];
				$values[] = $object['remote_key'];
				$values[] = $retired_at;
			}

			$result = $wpdb->query(
				Sql::prepare(
					'INSERT INTO %i (`rel_path_hash`, `remote_key`, `retired_at`) VALUES '
					. implode( ', ', array_fill( 0, count( $chunk ), '(%s, %s, %s)' ) ),
					$values
				)
			);

			// A lost entry is an object nothing would ever delete: the push stops here and
			// its step is retried rather than reporting the file handled.
			if ( false === $result ) {
				throw new \RuntimeException( 'Could not record retired CDN objects.' );
			}
		}
	}

	/**
	 * Take objects off the list because a file points at them again — a file reverted to
	 * an earlier version goes up under the key that version had.
	 *
	 * @param array<int,array{rel_path_hash:string,remote_key:string}> $objects
	 */
	public function reinstate( array $objects ): void {
		global $wpdb;

		foreach ( array_chunk( $objects, self::CHUNK_SIZE ) as $chunk ) {
			$clauses = array();
			$args    = array( CdnRetiredObject::table() );
			foreach ( $chunk as $object ) {
				$clauses[] = '( `rel_path_hash` = %s AND `remote_key` = %s )';
				$args[]    = $object['rel_path_hash'];
				$args[]    = $object['remote_key'];
			}

			$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE ' . implode( ' OR ', $clauses ), $args ) );
		}
	}

	/**
	 * One page of objects retired before `$before` (UTC `Y-m-d H:i:s`), ids strictly
	 * greater than `$after_id`, ordered by id. An object whose delete failed is left out
	 * until its `next_attempt_at` ({@see self::postpone()}).
	 *
	 * @return CdnRetiredObject[]
	 */
	public function page_expired( string $before, int $after_id, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `rel_path_hash`, `remote_key`, `retired_at`, `attempts` FROM %i WHERE `retired_at` < %s AND `id` > %d'
				. ' AND ( `next_attempt_at` IS NULL OR `next_attempt_at` <= %s ) ORDER BY `id` LIMIT %d',
				CdnRetiredObject::table(),
				$before,
				max( 0, $after_id ),
				gmdate( 'Y-m-d H:i:s' ),
				max( 1, $limit )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_map( array( CdnRetiredObject::class, 'from_row' ), $rows ) : array();
	}

	/**
	 * Drop entries by id, once their objects are gone from the storage.
	 *
	 * @param int[] $ids
	 */
	public function delete_ids( array $ids ): void {
		global $wpdb;

		foreach ( array_chunk( array_map( 'intval', $ids ), self::CHUNK_SIZE ) as $chunk ) {
			$wpdb->query(
				Sql::prepare(
					'DELETE FROM %i WHERE `id` IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
					array_merge( array( CdnRetiredObject::table() ), $chunk )
				)
			);
		}
	}

	/**
	 * Count one more failed delete for each entry and keep it out of the purge until
	 * `$next_attempt_at` (UTC `Y-m-d H:i:s`).
	 *
	 * @param int[] $ids
	 */
	public function postpone( array $ids, string $next_attempt_at ): void {
		global $wpdb;

		foreach ( array_chunk( array_map( 'intval', $ids ), self::CHUNK_SIZE ) as $chunk ) {
			$wpdb->query(
				Sql::prepare(
					'UPDATE %i SET `attempts` = `attempts` + 1, `next_attempt_at` = %s WHERE `id` IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
					array_merge( array( CdnRetiredObject::table(), $next_attempt_at ), $chunk )
				)
			);
		}
	}

	/**
	 * The keys retired for one file.
	 *
	 * @return string[]
	 */
	public function keys_for_hash( string $rel_path_hash ): array {
		global $wpdb;

		$keys = $wpdb->get_col(
			Sql::prepare( 'SELECT `remote_key` FROM %i WHERE `rel_path_hash` = %s', CdnRetiredObject::table(), $rel_path_hash )
		);

		return is_array( $keys ) ? array_map( 'strval', $keys ) : array();
	}

	/** Drop every entry of one file, once its keys are queued for server-side deletion. */
	public function delete_for_hash( string $rel_path_hash ): void {
		global $wpdb;

		$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `rel_path_hash` = %s', CdnRetiredObject::table(), $rel_path_hash ) );
	}

	/** Forget every entry: the storage they were on is gone. */
	public function clear(): void {
		global $wpdb;

		$wpdb->query( Sql::prepare( 'DELETE FROM %i', CdnRetiredObject::table() ) );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
