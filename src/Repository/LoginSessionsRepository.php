<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\LoginSecurity\SessionActivity;
use Durabl\Plugin\LoginSecurity\SessionStore;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

/**
 * The stored WordPress sessions of the installation: the `session_tokens` user-meta rows
 * of core's session manager ({@see SessionStore}), read in pages by row id so that only
 * accounts holding a session are read, never every account; and the plugin's activity
 * entries of those accounts ({@see SessionActivity}). One table per installation, so on
 * a network these are every blog's sessions.
 */
class LoginSessionsRepository {

	/** Accounts one activity statement reads. */
	private const ACTIVITY_CHUNK = 500;

	/**
	 * Up to `$limit` rows of `$meta_key` — the sessions by default, or the activity
	 * entries ({@see SessionActivity::META_KEY}) — after the row id `$after`, in id order.
	 * `null` when the query failed.
	 *
	 * @return array<int, array{id: int, user_id: int, value: string}>|null
	 */
	public function rows_after( int $after, int $limit, string $meta_key = SessionStore::META_KEY ): ?array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- table name via %i; the meta key is indexed.
		$sql  = Sql::prepare(
			'SELECT `umeta_id`, `user_id`, `meta_value` FROM %i WHERE `meta_key` = %s AND `umeta_id` > %d ORDER BY `umeta_id` ASC LIMIT %d',
			$wpdb->usermeta,
			$meta_key,
			max( 0, $after ),
			max( 1, $limit )
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key

		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			Logger::log_error( '[login_sessions] Session listing query failed.' );
			return null;
		}

		$records = array();
		foreach ( $rows as $row ) {
			$records[] = array(
				'id'      => (int) ( $row['umeta_id'] ?? 0 ),
				'user_id' => (int) ( $row['user_id'] ?? 0 ),
				'value'   => (string) ( $row['meta_value'] ?? '' ),
			);
		}

		return $records;
	}

	/**
	 * The stored session activity ({@see SessionActivity::META_KEY}) of the given accounts,
	 * by user id, the first row of each account. An account without one is absent. `null`
	 * when a query failed.
	 *
	 * @param int[] $user_ids
	 * @return array<int, string>|null
	 */
	public function activity_of( array $user_ids ): ?array {
		return $this->first_values( SessionActivity::META_KEY, $user_ids );
	}

	/**
	 * The stored sessions ({@see SessionStore::META_KEY}) of the given accounts, by user
	 * id, the first row of each account. An account without one is absent. `null` when a
	 * query failed.
	 *
	 * @param int[] $user_ids
	 * @return array<int, string>|null
	 */
	public function sessions_of( array $user_ids ): ?array {
		return $this->first_values( SessionStore::META_KEY, $user_ids );
	}

	/**
	 * The first `$meta_key` value of each of the given accounts, by user id.
	 *
	 * @param int[] $user_ids
	 * @return array<int, string>|null
	 */
	private function first_values( string $meta_key, array $user_ids ): ?array {
		global $wpdb;

		$user_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $user_ids ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
		$activity = array();
		foreach ( array_chunk( $user_ids, self::ACTIVITY_CHUNK ) as $chunk ) {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- table name via %i, one %d per id; the meta key is indexed.
			$sql  = Sql::prepare(
				'SELECT `user_id`, `meta_value` FROM %i WHERE `meta_key` = %s AND `user_id` IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY `umeta_id` ASC',
				...array_merge( array( $wpdb->usermeta, $meta_key ), $chunk )
			);
			$rows = $wpdb->get_results( $sql, ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key

			if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
				Logger::log_error( '[login_sessions] Session meta query failed.' );
				return null;
			}

			foreach ( $rows as $row ) {
				$user_id = (int) ( $row['user_id'] ?? 0 );
				// Core reads the first row of a key; a duplicate is never used.
				if ( ! isset( $activity[ $user_id ] ) ) {
					$activity[ $user_id ] = (string) ( $row['meta_value'] ?? '' );
				}
			}
		}

		return $activity;
	}
}
