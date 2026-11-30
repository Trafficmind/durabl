<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\BlacklistCache;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

/**
 * Cache layer for IpBlacklistFirewall verdicts. The table is purely a
 * memoisation of platform lookups — readers must always filter on
 * `expires_at > UTC_TIMESTAMP()` so a stale row is silently treated as
 * a cache miss instead of pinning an outdated decision.
 */
class BlacklistCacheRepository {

	/**
	 * Cap on rows removed per DELETE statement in delete_all(); chosen to
	 * keep any single statement's lock window short on InnoDB. Matches the
	 * batching pattern used in AccessRulesRepository::delete_by_source().
	 */
	private const DELETE_BATCH_SIZE = 1000;

	/**
	 * Returns the active (non-expired) cache row for `$ip`, or null when
	 * the IP hasn't been looked up yet or the previous lookup has expired.
	 */
	public function find_active( string $ip ): ?BlacklistCache {
		global $wpdb;

		$table    = BlacklistCache::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			'SELECT `ip`, `verdict`, `details`, `checked_at`, `expires_at` FROM %i WHERE `ip` = %s AND `expires_at` > UTC_TIMESTAMP() LIMIT 1',
			$table,
			$ip
		);
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		return is_array( $row ) ? BlacklistCache::from_row( $row ) : null;
	}

	/**
	 * Insert-or-refresh the cache row for `$ip`. Refresh resets `checked_at`
	 * and `expires_at` so a re-verified verdict (clean → blacklisted, or
	 * vice versa) replaces the stale row cleanly, and the TTL is anchored
	 * to the moment of the latest lookup rather than the first one.
	 *
	 * @param array<int,array{source:string,category:string}>|null $details
	 */
	public function upsert( string $ip, string $verdict, ?array $details, int $ttl_seconds ): void {
		global $wpdb;

		$table    = BlacklistCache::table();
		$suppress = $wpdb->suppress_errors();

		// Sql::prepare() flattens PHP null to an empty string for `%s`,
		// which the `details` JSON column rejects as invalid JSON — silently
		// under suppress_errors. So when `$details` is null we bake a NULL
		// literal into the SQL instead of going through a placeholder.
		$details_sql = ( null === $details ) ? 'NULL' : '%s';
		$params      = array( $table, $ip, $verdict );
		if ( null !== $details ) {
			$params[] = wp_json_encode( $details );
		}
		$params[] = $ttl_seconds;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i; {$details_sql} is a hardcoded `NULL` / `%s` switch.
		$sql = Sql::prepare(
			"INSERT INTO %i (`ip`, `verdict`, `details`, `checked_at`, `expires_at`)
			 VALUES (%s, %s, {$details_sql}, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND))
			 ON DUPLICATE KEY UPDATE
			   `verdict`    = VALUES(`verdict`),
			   `details`    = VALUES(`details`),
			   `checked_at` = VALUES(`checked_at`),
			   `expires_at` = VALUES(`expires_at`)",
			...$params
		);
		$wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Drop every cached verdict. Called by BlacklistInstaller after a fresh
	 * snapshot is published — the previously cached decisions are evaluated
	 * against the old binary, so the next request must re-evaluate against
	 * the new one.
	 *
	 * Batched with LIMIT to keep row-level locks short on a busy table — a
	 * single 100k-row DELETE could stall the WAF read path for the duration
	 * of the statement. Mirrors AccessRulesRepository::delete_by_source().
	 *
	 * @return int Number of rows removed.
	 */
	public function delete_all(): int {
		global $wpdb;

		$table    = BlacklistCache::table();
		$suppress = $wpdb->suppress_errors();

		$total = 0;
		do {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i.
			$sql   = Sql::prepare( 'DELETE FROM %i LIMIT %d', $table, self::DELETE_BATCH_SIZE );
			$batch = $wpdb->query( $sql );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

			if ( ! is_int( $batch ) || $batch <= 0 ) {
				break;
			}
			$total += $batch;
		} while ( self::DELETE_BATCH_SIZE === $batch );

		$wpdb->suppress_errors( $suppress );

		return $total;
	}
}
