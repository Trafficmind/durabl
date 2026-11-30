<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Adds `scan_issues.component` — the area a finding is listed under on the Scan page
 * (`core`, `php`, `plugin`, `theme`) — and `scan_issues.component_slug`, the plugin or
 * theme it names, both written by
 * {@see \Durabl\Plugin\Repository\ScanIssuesRepository::insert_batch()} from
 * {@see \Durabl\Plugin\Model\ScanIssue::component_of()} and
 * {@see \Durabl\Plugin\Model\ScanIssue::component_slug_of()}.
 *
 * Existing rows are not filled in: they keep `''` until the next scan replaces them.
 *
 * The key leads with `scan_run_id` because every reader is bounded to one run, and
 * carries `severity` so the per-group severity counts are read from the index alone.
 */
class Migration0027ScanIssuesComponent implements MigrationInterface {

	private const COLUMNS       = array(
		'component'      => "varchar(10) NOT NULL DEFAULT '' AFTER `type`",
		'component_slug' => "varchar(191) NOT NULL DEFAULT '' AFTER `component`",
	);
	private const INDEX_NAME    = 'idx_scan_issues_run_component';
	private const INDEX_COLUMNS = '(`scan_run_id`, `component`, `severity`)';

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::SCAN_ISSUES );

		// Checked first: `ADD COLUMN IF NOT EXISTS` is MariaDB-only.
		foreach ( self::COLUMNS as $column => $definition ) {
			if ( ! self::has_column( $table, $column ) && false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}" ) ) {
				throw new \RuntimeException( 'Durabl: failed to add a scan issue component column.' );
			}
		}

		Schema::add_index( $table, self::INDEX_NAME, self::INDEX_COLUMNS );
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::SCAN_ISSUES );

		// Checked first: `DROP INDEX IF EXISTS` and `DROP COLUMN IF EXISTS` are MariaDB-only.
		if ( Schema::index_exists( $table, self::INDEX_NAME ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `" . self::INDEX_NAME . '`' );
		}
		foreach ( array_reverse( array_keys( self::COLUMNS ) ) as $column ) {
			if ( self::has_column( $table, $column ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" );
			}
		}
	}

	private static function has_column( string $table, string $column ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'" );
	}
}
