<?php

namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

/**
 * WooCommerce's REST API keys on the current blog. WooCommerce keeps them in a table of
 * each blog it runs on, and authenticates them on `determine_current_user`, past every
 * sign-in check — so an account that must not sign in has to lose them.
 */
class WooCommerceApiKeys {

	/** Accounts per statement. */
	private const CHUNK = 500;

	/**
	 * Delete these accounts' keys. A blog without WooCommerce's table has none.
	 *
	 * @param int[] $user_ids
	 * @return array<int, int>|null Keys removed per account, or `null` when a statement failed.
	 */
	public function delete_for_users( array $user_ids ): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$table = $wpdb->prefix . 'woocommerce_api_keys';
		$found = $wpdb->get_var( Sql::prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( '' !== $wpdb->last_error ) {
			return self::failed();
		}
		if ( $found !== $table ) {
			return array();
		}

		$removed = array();
		foreach ( array_chunk( array_map( 'intval', $user_ids ), self::CHUNK ) as $chunk ) {
			$in   = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$rows = $wpdb->get_results(
				Sql::prepare( 'SELECT `user_id`, COUNT(*) AS `keys` FROM %i WHERE `user_id` IN (' . $in . ') GROUP BY `user_id`', $table, ...$chunk ),
				ARRAY_A
			);
			if ( '' !== $wpdb->last_error ) {
				return self::failed();
			}
			if ( ! is_array( $rows ) || array() === $rows ) {
				continue;
			}

			$delete = Sql::prepare( 'DELETE FROM %i WHERE `user_id` IN (' . $in . ')', $table, ...$chunk );
			if ( null === $delete || false === $wpdb->query( $delete ) ) {
				return self::failed();
			}
			foreach ( $rows as $row ) {
				$removed[ (int) $row['user_id'] ] = (int) $row['keys'];
			}
		}

		return $removed;
	}

	/**
	 * Log the failed statement; the caller then has no answer to give.
	 *
	 * @return null
	 */
	private static function failed() {
		global $wpdb;

		Logger::log_error(
			'[quick_actions] WooCommerce API keys could not be removed.',
			array(
				'blog_id' => get_current_blog_id(),
				'error'   => TableMaintenance::redact( (string) $wpdb->last_error ),
			)
		);

		return null;
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
