<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Moves the two file-content fingerprints that decide whether a finding stays hidden to
 * SHA-256: `scan_issues.ignore_file_md5` (the "ignore until the file changes" anchor)
 * becomes `ignore_file_sha256`, and `scan_incremental_findings.content_md5` (the version
 * an incremental finding was raised on, compared with that anchor) becomes
 * `content_sha256`. On MD5 a chosen-prefix collision kept a rewritten file hidden.
 *
 * An MD5 anchor cannot be translated, so the ignore rules bound to one are deleted —
 * the treatment a rule gets when its file has changed — and the next scan raises the
 * finding again. Kept with a NULL anchor they would become permanent ignores. An
 * incremental finding keeps `''` until it is confirmed again, which no anchor equals, so
 * it is shown rather than hidden.
 *
 * Each step is guarded by its own state, so a retried `up()` resumes where it stopped.
 */
class Migration0020FileFingerprintSha256 implements MigrationInterface {

	public static function up(): void {
		$issues   = Tables::name( Tables::SCAN_ISSUES );
		$findings = Tables::name( Tables::SCAN_INCREMENTAL_FINDINGS );

		self::add_column( $issues, 'ignore_file_sha256', 'char(64) DEFAULT NULL' );
		if ( self::has_column( $issues, 'ignore_file_md5' ) ) {
			self::delete_bound_rules( $issues, 'ignore_file_md5' );
			self::drop_column( $issues, 'ignore_file_md5' );
		}

		self::add_column( $findings, 'content_sha256', "char(64) NOT NULL DEFAULT ''" );
		self::drop_column( $findings, 'content_md5' );
	}

	public static function down(): void {
		$issues   = Tables::name( Tables::SCAN_ISSUES );
		$findings = Tables::name( Tables::SCAN_INCREMENTAL_FINDINGS );

		self::add_column( $issues, 'ignore_file_md5', 'char(32) DEFAULT NULL' );
		if ( self::has_column( $issues, 'ignore_file_sha256' ) ) {
			// The same reasoning in reverse: a SHA-256 anchor has no MD5 to carry.
			self::delete_bound_rules( $issues, 'ignore_file_sha256' );
			self::drop_column( $issues, 'ignore_file_sha256' );
		}

		self::add_column( $findings, 'content_md5', 'char(32) NOT NULL' );
		self::drop_column( $findings, 'content_sha256' );
	}

	/**
	 * Deletes the ignore rules bound to a file fingerprint held in `$column`.
	 */
	private static function delete_bound_rules( string $table, string $column ): void {
		global $wpdb;

		$deleted = $wpdb->query(
			Sql::prepare( 'DELETE FROM %i WHERE `status` = %s AND %i IS NOT NULL', $table, 'ignored', $column )
		);
		if ( false === $deleted ) {
			throw new \RuntimeException( 'Durabl: failed to expire ignore rules bound to a file fingerprint.' );
		}
	}

	private static function has_column( string $table, string $column ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'" );
	}

	/** Checked first: `ADD COLUMN IF NOT EXISTS` is MariaDB-only. */
	private static function add_column( string $table, string $column, string $definition ): void {
		global $wpdb;

		if ( self::has_column( $table, $column ) ) {
			return;
		}
		if ( false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}" ) ) {
			throw new \RuntimeException( 'Durabl: failed to add a file fingerprint column.' );
		}
	}

	/** Checked first: `DROP COLUMN IF EXISTS` is MariaDB-only. */
	private static function drop_column( string $table, string $column ): void {
		global $wpdb;

		if ( self::has_column( $table, $column ) && false === $wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" ) ) {
			throw new \RuntimeException( 'Durabl: failed to remove a file fingerprint column.' );
		}
	}
}
