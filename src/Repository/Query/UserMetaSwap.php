<?php

namespace Durabl\Plugin\Repository\Query;

defined( 'ABSPATH' ) || exit;

// Direct, uncached reads and writes are the point: a compare-and-swap must see and
// change the stored row itself, never a cached copy.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Compare-and-swap on a user meta value, for state that concurrent requests must
 * update exactly once without a lock.
 *
 * Values are the raw stored strings (serialized, as WordPress stores them). With several
 * rows for one key the oldest is read, and a swap updates every row still holding the
 * expected value.
 */
class UserMetaSwap {

	/**
	 * The stored value, read past the object cache, or null when there is no row.
	 */
	public function read( int $user_id, string $key ): ?string {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$value = $wpdb->get_var(
			Sql::prepare(
				'SELECT `meta_value` FROM %i WHERE `user_id` = %d AND `meta_key` = %s ORDER BY `umeta_id` ASC LIMIT 1',
				$wpdb->usermeta,
				$user_id,
				$key
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return null === $value ? null : (string) $value;
	}

	/**
	 * Replaces the value with `$replacement` only if it still is `$expected`, byte for
	 * byte. The two must differ: MySQL counts an unchanged row as not updated.
	 */
	public function swap( int $user_id, string $key, string $expected, string $replacement ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$updated = $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `meta_value` = %s WHERE `user_id` = %d AND `meta_key` = %s AND `meta_value` = BINARY %s',
				$wpdb->usermeta,
				$replacement,
				$user_id,
				$key,
				$expected
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		if ( ! is_int( $updated ) || $updated < 1 ) {
			return false;
		}

		wp_cache_delete( $user_id, 'user_meta' );

		return true;
	}
}
// phpcs:enable
