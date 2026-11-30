<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * `scan_issues` becomes network-scoped: the `blog_id` column goes, along with the three
 * keys that led with it, and two keys matching what the reads filter on take their place.
 *
 * `blog_id` means "which blog owns and may read this row" ({@see BlogScope}), and the
 * scanner has no such reader — its page and every route are network-scoped, and no read
 * carried the predicate. A finding that came from one blog's data names the site in its
 * `context` instead: display detail, not an access boundary.
 *
 * `(scan_run_id, status)` serves the run listing, the per-severity counts and the
 * blocklist-candidate walk (InnoDB appends the primary key, so the `id > ?` cursor rides
 * along); `(status, id)` serves the ignored-issues list, which spans runs.
 *
 * Idempotent throughout, so a partially-applied run finishes on the next request.
 */
class Migration0011ScanIssuesNetworkScope implements MigrationInterface {

	/**
	 * Keys that led with `blog_id` and cannot survive it, as name => column list. The
	 * column list is what `down()` restores them from.
	 */
	private const OWNER_INDEXES = array(
		'idx_scan_issues_blog_run'      => '(`blog_id`, `scan_run_id`)',
		'idx_scan_issues_blog_status'   => '(`blog_id`, `status`)',
		'idx_scan_issues_blog_severity' => '(`blog_id`, `severity`)',
	);

	/** Their replacements: name => column list, matching what the reads filter on. */
	private const READ_INDEXES = array(
		'idx_scan_issues_run_status' => '(`scan_run_id`, `status`)',
		'idx_scan_issues_status_id'  => '(`status`, `id`)',
	);

	public static function up(): void {
		global $wpdb;

		$issues = Tables::name( Tables::SCAN_ISSUES );

		foreach ( self::READ_INDEXES as $name => $columns ) {
			Schema::add_index( $issues, $name, $columns );
		}

		// After the replacements exist, so a failure between the two statements leaves
		// the table over-indexed rather than unindexed. Not verified afterwards: a key that
		// outlives its migration costs write throughput, nothing more.
		self::drop_indexes( $issues, array_keys( self::OWNER_INDEXES ) );

		if ( self::has_blog_column( $issues ) ) {
			$wpdb->query( 'ALTER TABLE `' . $issues . '` DROP COLUMN `' . BlogScope::COLUMN . '`' );
		}

		// The column drop *is* verified, because it decides whether findings can be stored
		// at all: inserts stopped naming `blog_id`, and it is `NOT NULL` with no default, so
		// a surviving column answers every insert with ER_NO_DEFAULT_FOR_FIELD — the scan
		// would run to completion and record nothing. Throwing leaves `schema_version` where
		// it was, so the chain retries on the next request instead of advancing over a table
		// the writers can no longer use.
		if ( self::has_blog_column( $issues ) ) {
			throw new \RuntimeException(
				esc_html( "Durabl: failed to drop `{$issues}`.`" . BlogScope::COLUMN . "`: {$wpdb->last_error}" )
			);
		}
	}

	/**
	 * Restores the column and its keys.
	 *
	 * The rows' original owner is gone, so the column comes back with `DEFAULT 0` — the
	 * value that means "the network's", which is what a finding produced by an
	 * installation-wide scan actually was. That default is the one deliberate departure
	 * from the no-`DEFAULT` rule for `blog_id` (Migration/CLAUDE.md): without it the
	 * `ALTER` cannot fill the existing rows.
	 */
	public static function down(): void {
		global $wpdb;

		$issues = Tables::name( Tables::SCAN_ISSUES );

		if ( ! self::has_blog_column( $issues ) ) {
			$wpdb->query(
				'ALTER TABLE `' . $issues . '` ADD COLUMN `' . BlogScope::COLUMN . '` bigint unsigned NOT NULL DEFAULT '
					. BlogScope::NETWORK . ' AFTER `id`'
			);
		}

		foreach ( self::OWNER_INDEXES as $name => $columns ) {
			Schema::add_index( $issues, $name, $columns );
		}

		self::drop_indexes( $issues, array_keys( self::READ_INDEXES ) );
	}

	/**
	 * Drop each index that is still there, one statement at a time so a missing one
	 * cannot abort the rest (`DROP INDEX IF EXISTS` is MariaDB-only).
	 *
	 * @param string[] $names
	 */
	private static function drop_indexes( string $table, array $names ): void {
		global $wpdb;

		foreach ( $names as $name ) {
			if ( Schema::index_exists( $table, $name ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$name}`" );
			}
		}
	}

	private static function has_blog_column( string $table ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '" . BlogScope::COLUMN . "'" );
	}
}
