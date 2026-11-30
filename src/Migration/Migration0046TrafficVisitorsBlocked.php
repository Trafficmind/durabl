<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Adds the blocked-request counter to `traffic_visitors`, so blocked requests and the
 * addresses that sent them can be counted per country from the aggregates: the flat
 * dimensions table cannot cross `country` with `system_type`.
 *
 * Existing rows keep 0; the rollup does not re-derive history it no longer has the raw
 * rows for, so the per-country blocks start at the upgrade.
 */
class Migration0046TrafficVisitorsBlocked implements MigrationInterface {

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::TRAFFIC_VISITORS );

		if ( ! self::has_column( $table ) && false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `blocked` int unsigned NOT NULL DEFAULT 0" ) ) {
			throw new \RuntimeException( 'Durabl: failed to add the blocked counter to the traffic visitors table.' );
		}
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::TRAFFIC_VISITORS );

		if ( self::has_column( $table ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `blocked`" );
		}
	}

	private static function has_column( string $table ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'blocked'" );
	}
}
