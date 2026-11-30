<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Adds the address of a blocked visitor to `traffic_visitors`, so the addresses blocked
 * most over a report's period can be ranked from the aggregates: the request log keeps
 * only the tail of a period, and the visitor rows hold an `ip_hash`, not the address.
 *
 * The rollup fills it only on a row with blocked requests (`blocked > 0`) and copies the
 * address the request log holds, which is already shortened while "Anonymize IP" is on.
 * Every other row keeps `NULL`. Existing rows keep `NULL` as well: the rollup does not
 * re-derive history it no longer has the raw rows for, so the ranking starts at the upgrade.
 */
class Migration0047TrafficVisitorsBlockedIp implements MigrationInterface {

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::TRAFFIC_VISITORS );

		if ( ! self::has_column( $table ) && false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `ip` varchar(45) NULL DEFAULT NULL" ) ) {
			throw new \RuntimeException( 'Durabl: failed to add the blocked address to the traffic visitors table.' );
		}
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::TRAFFIC_VISITORS );

		if ( self::has_column( $table ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `ip`" );
		}
	}

	private static function has_column( string $table ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'ip'" );
	}
}
