<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Adds the local content pass's per-file state to `scan_file_entries`:
 *
 * - `content_verdict` — its answer for the row's current SHA-256 (`''` not judged,
 *   `clean`, `flagged`), so a file a pass flagged is read again by every later full scan
 *   instead of dropping out of the results once its content stops changing;
 * - `signature_ruleset` / `domain_ruleset` — the
 *   {@see \Durabl\Plugin\Scanner\ContentRulesets} fingerprints each engine last judged
 *   the row with, so an updated signature catalogue or domain list is applied to files
 *   that did not change.
 *
 * No backfill: an existing row reads `''`, which the content pass treats as not judged,
 * so the first full scan after the update re-reads every eligible file once — the only
 * way to recover an infection an earlier build reported once and then stopped seeing.
 */
class Migration0028ScanFileContentVerdict implements MigrationInterface {

	private const COLUMNS = array(
		'content_verdict'   => "varchar(10) NOT NULL DEFAULT '' AFTER `sha256_prev`",
		'signature_ruleset' => "char(16) NOT NULL DEFAULT '' AFTER `content_verdict`",
		'domain_ruleset'    => "char(16) NOT NULL DEFAULT '' AFTER `signature_ruleset`",
	);

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::SCAN_FILE_ENTRIES );

		// Checked first: `ADD COLUMN IF NOT EXISTS` is MariaDB-only. The missing columns go
		// in one statement — on a server that cannot add them in place, each ALTER
		// rebuilds the scanner's largest table.
		$add = array();
		foreach ( self::COLUMNS as $column => $definition ) {
			if ( ! self::has_column( $table, $column ) ) {
				$add[] = "ADD COLUMN `{$column}` {$definition}";
			}
		}
		if ( ! empty( $add ) && false === $wpdb->query( "ALTER TABLE `{$table}` " . implode( ', ', $add ) ) ) {
			throw new \RuntimeException( 'Durabl: failed to add the file content verdict columns.' );
		}
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::SCAN_FILE_ENTRIES );

		// Checked first: `DROP COLUMN IF EXISTS` is MariaDB-only.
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
