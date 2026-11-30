<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\RateLimitHit;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

class RateLimitHitsRepository {

	/**
	 * Atomic upsert: increment the hit counter for (rule, ip, scope, window),
	 * or insert a new row with count=1 if none exists. Refreshes the expiry.
	 */
	public function record_hit( string $rule_hex, string $ip, string $scope_key, int $window, int $expires_in ): void {
		global $wpdb;

		$table    = RateLimitHit::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i; atomic upsert.
		$sql = Sql::prepare(
			'INSERT INTO %i (`rule_id`, `ip`, `scope_key`, `window`, `hits`, `expires_at`)
			 VALUES (UNHEX(%s), %s, %s, %d, 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND))
			 ON DUPLICATE KEY UPDATE `hits` = `hits` + 1, `expires_at` = VALUES(`expires_at`)',
			$table,
			$rule_hex,
			$ip,
			$scope_key,
			$window,
			$expires_in
		);
		$wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Fetch current and previous bucket hit counts for the sliding-window estimate.
	 *
	 * @return array<int, array{window:int, hits:int}>
	 */
	public function find_for_windows( string $rule_hex, string $ip, string $scope_key, int $window, int $prev_window ): array {
		global $wpdb;

		$table    = RateLimitHit::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql  = Sql::prepare(
			'SELECT `window`, `hits` FROM %i WHERE `rule_id` = UNHEX(%s) AND `ip` = %s AND `scope_key` = %s AND `window` IN (%d, %d)',
			$table,
			$rule_hex,
			$ip,
			$scope_key,
			$window,
			$prev_window
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		return array_map(
			static function ( array $r ): array {
				return array(
					'window' => (int) $r['window'],
					'hits'   => (int) $r['hits'],
				);
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	public function purge_expired( int $limit = 500 ): void {
		global $wpdb;

		$table    = RateLimitHit::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- maintenance query; table via %i.
		$sql = Sql::prepare(
			'DELETE FROM %i WHERE `expires_at` < UTC_TIMESTAMP() LIMIT %d',
			$table,
			$limit
		);
		$wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );
	}
}
