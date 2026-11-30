<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Tools\Analytics\TrafficMetrics;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Adds the bytes-per-anomaly-score-band counters to `traffic_totals`, so Overview's Bandwidth
 * chart can split what the site served by WAF risk like the attack analytics split requests.
 *
 * Totals only (`TrafficMetrics::TOTALS_ONLY_COLUMNS`): the dimensions table is the large one
 * and no report reads bytes by risk from it. Existing rows keep 0, so every byte they hold
 * reads as unscored until the buckets age out; the rollup does not re-derive history it no
 * longer has the raw rows for.
 *
 * One statement for every missing column, so the table is rebuilt at most once, and no
 * `AFTER` clause, which keeps the change eligible for an instant add where the server has it.
 */
class Migration0038TrafficTotalsBytesByScore implements MigrationInterface {

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::TRAFFIC_TOTALS );

		$missing = array();
		foreach ( TrafficMetrics::TOTALS_ONLY_COLUMNS as $column ) {
			if ( ! self::has_column( $table, $column ) ) {
				$missing[] = "ADD COLUMN `{$column}` bigint unsigned NOT NULL DEFAULT 0";
			}
		}

		if ( ! empty( $missing ) && false === $wpdb->query( "ALTER TABLE `{$table}` " . implode( ', ', $missing ) ) ) {
			throw new \RuntimeException( 'Durabl: failed to add the byte counters to the traffic totals table.' );
		}
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::TRAFFIC_TOTALS );

		$present = array();
		foreach ( TrafficMetrics::TOTALS_ONLY_COLUMNS as $column ) {
			if ( self::has_column( $table, $column ) ) {
				$present[] = "DROP COLUMN `{$column}`";
			}
		}

		if ( ! empty( $present ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` " . implode( ', ', $present ) );
		}
	}

	private static function has_column( string $table, string $column ): bool {
		global $wpdb;

		// The column is one of TrafficMetrics::TOTALS_ONLY_COLUMNS, a constant, never input.
		return null !== $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'" );
	}
}
