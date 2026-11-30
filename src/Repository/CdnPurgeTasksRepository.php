<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// Repositories run direct, uncached, dynamically-built queries by design.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * The server-side deletions of CDN objects waiting for the panel's confirmation
 * ({@see \Durabl\Plugin\Service\CdnPurgeTaskService}). A row exists until the panel reports
 * the deletion done; it is never trimmed by age or count.
 *
 * Each row is an array with `id`, `remote_key`, `job_id`, `state`, `attempts` and
 * `last_error_code`.
 */
class CdnPurgeTasksRepository {

	public const STATE_QUEUED    = 'queued';
	public const STATE_REQUESTED = 'requested';

	/** Entries per statement. */
	private const CHUNK_SIZE = 200;

	/**
	 * Queue objects. A key already in the table goes back to `queued` with a fresh job and
	 * attempt count, so a re-detected object is requested again at once.
	 *
	 * @param array<int,array{rel_path_hash:string,remote_key:string}> $objects
	 */
	public function enqueue( array $objects, string $now ): void {
		global $wpdb;

		foreach ( array_chunk( $objects, self::CHUNK_SIZE ) as $chunk ) {
			$values = array( Tables::name( Tables::CDN_PURGE_TASKS ) );
			foreach ( $chunk as $object ) {
				array_push( $values, md5( $object['remote_key'] ), $object['remote_key'], $object['rel_path_hash'], $now, $now, $now );
			}

			$result = $wpdb->query(
				Sql::prepare(
					'INSERT INTO %i (`key_hash`, `remote_key`, `rel_path_hash`, `next_attempt_at`, `created_at`, `updated_at`) VALUES '
					. implode( ', ', array_fill( 0, count( $chunk ), '(%s, %s, %s, %s, %s, %s)' ) )
					. " ON DUPLICATE KEY UPDATE `state` = 'queued', `job_id` = NULL, `attempts` = 0, `next_attempt_at` = VALUES(`next_attempt_at`), `updated_at` = VALUES(`updated_at`)",
					$values
				)
			);

			// A lost task is an infected object nothing would ever delete: the caller reports it.
			if ( false === $result ) {
				throw new \RuntimeException( 'Could not queue CDN purge tasks.' );
			}
		}
	}

	/** Whether any task is waiting for its confirmation. */
	public function has_open(): bool {
		global $wpdb;

		return null !== $wpdb->get_var( Sql::prepare( 'SELECT `id` FROM %i LIMIT 1', Tables::name( Tables::CDN_PURGE_TASKS ) ) );
	}

	/**
	 * Tasks the panel is yet to be asked about: `queued` and due at `$now` (UTC `Y-m-d H:i:s`).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function due( string $now, int $limit ): array {
		return $this->select( 'WHERE `state` = %s AND `next_attempt_at` <= %s ORDER BY `id` LIMIT %d', array( self::STATE_QUEUED, $now, max( 1, $limit ) ) );
	}

	/**
	 * Tasks whose job the panel accepted and has not confirmed.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function requested( int $limit ): array {
		return $this->select( 'WHERE `state` = %s ORDER BY `id` LIMIT %d', array( self::STATE_REQUESTED, max( 1, $limit ) ) );
	}

	/**
	 * The panel accepted a deletion job for these tasks.
	 *
	 * @param int[] $ids
	 */
	public function mark_requested( array $ids, string $job_id ): void {
		$this->update_ids( $ids, "`state` = 'requested', `job_id` = %s, `updated_at` = UTC_TIMESTAMP()", array( $job_id ) );
	}

	/**
	 * Back to `queued`, due at `$due_at`, one attempt counted. A non-empty `$code` is kept
	 * until the task is deleted: it is what the CDN screen reports as a sync error.
	 *
	 * @param int[] $ids
	 */
	public function requeue( array $ids, string $due_at, string $code = '' ): void {
		$this->update_ids(
			$ids,
			"`state` = 'queued', `job_id` = NULL, `attempts` = `attempts` + 1, `next_attempt_at` = %s, `last_error_code` = IF(%s = '', `last_error_code`, %s), `updated_at` = UTC_TIMESTAMP()",
			array( $due_at, $code, $code )
		);
	}

	/**
	 * Drop confirmed tasks.
	 *
	 * @param int[] $ids
	 */
	public function delete_ids( array $ids ): void {
		global $wpdb;

		foreach ( array_chunk( array_map( 'intval', $ids ), self::CHUNK_SIZE ) as $chunk ) {
			$wpdb->query(
				Sql::prepare(
					'DELETE FROM %i WHERE `id` IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
					array_merge( array( Tables::name( Tables::CDN_PURGE_TASKS ) ), $chunk )
				)
			);
		}
	}

	/** Forget every task: the storage they referred to is gone. */
	public function delete_all(): void {
		global $wpdb;

		$wpdb->query( Sql::prepare( 'DELETE FROM %i', Tables::name( Tables::CDN_PURGE_TASKS ) ) );
	}

	/** Tasks the panel refused or failed, which the CDN screen reports as sync errors. */
	public function count_errors(): int {
		global $wpdb;

		return (int) $wpdb->get_var( Sql::prepare( "SELECT COUNT(*) FROM %i WHERE `last_error_code` <> ''", Tables::name( Tables::CDN_PURGE_TASKS ) ) );
	}

	/**
	 * Tasks matching a `WHERE` / `ORDER BY` tail.
	 *
	 * @param literal-string $tail SQL after the table, with placeholders.
	 * @param array<mixed> $args
	 * @return array<int,array<string,mixed>>
	 */
	private function select( string $tail, array $args ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `remote_key`, `job_id`, `state`, `attempts`, `last_error_code` FROM %i ' . $tail,
				array_merge( array( Tables::name( Tables::CDN_PURGE_TASKS ) ), $args )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Update tasks by id.
	 *
	 * @param int[]        $ids
	 * @param literal-string $set  Assignments with placeholders.
	 * @param array<mixed> $args
	 */
	private function update_ids( array $ids, string $set, array $args ): void {
		global $wpdb;

		foreach ( array_chunk( array_map( 'intval', $ids ), self::CHUNK_SIZE ) as $chunk ) {
			$wpdb->query(
				Sql::prepare(
					'UPDATE %i SET ' . $set . ' WHERE `id` IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
					array_merge( array( Tables::name( Tables::CDN_PURGE_TASKS ) ), $args, $chunk )
				)
			);
		}
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
