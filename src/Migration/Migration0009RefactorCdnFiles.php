<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

// A migration is direct, uncached DDL by definition — the same disable Schema.php carries.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Brings `cdn_files` to the shape the code expects: **no owner column**, plus the two
 * change-tracking columns and the widened lookup index the scan and the push now read.
 *
 * Two halves, both against a table that already exists.
 *
 * **The owner goes.** `blog_id` was added when every blog had its own CDN screen and its
 * own delivery toggle, so a subsite's uploads were only walked, counted and pushed while
 * *that blog* had delivery on — the owner was what made "walked" and "counted" separable.
 * None of that survives: the CDN page is network-admin-only
 * ({@see \Durabl\Plugin\Admin\Admin::pages()} declares it `NETWORK`), delivery and
 * link replacement are single network options, and one scan indexes the whole install into
 * one storage every blog is served from. With one owner for every row the column stored
 * the same fact the path already carries (`uploads/sites/<id>/`) and answered no question
 * anyone asks. `idx_blog_id` goes with it: it existed for one sweep — retiring a deleted
 * blog's uploads rows — and that job now belongs to the scan, which sees the directory
 * gone from disk and reconciles those rows like any other vanished file.
 * `uniq_rel_path_hash` never included `blog_id` ({@see Migration0007CreateCdnFiles}), so
 * nothing that *finds* a row changes shape here.
 *
 * **`mtime`, `remote_key` and the index's fourth column arrive.** All three are declared
 * in 0007's `CREATE TABLE`, which only ever runs on a fresh install — so an installation
 * created before they were declared there holds a table the current writers cannot write:
 * `CdnFilesRepository::upsert_batch()` names `mtime` in its column list and
 * `mark_synced_batch()` names `remote_key`, and the server answers the whole statement
 * with `Unknown column`. The scan then stamps nothing, every row keeps the previous run's
 * `last_scan_token`, and `mark_missing_as_deleted()` — which keys on that token alone —
 * retires the entire table. That is the failure this half exists to prevent, and why it
 * belongs here rather than in a migration of its own: both halves describe the same table,
 * and an install that gets only one of them is broken either way.
 *
 * The end state is what 0007 declares minus `blog_id`, so a fresh install and an upgraded
 * one hold the same schema — the divergence that made the above possible in the first
 * place.
 *
 * `down()` reverses all of it. It restores the column and the key but not the data:
 * ownership is not recoverable from anything left in the table, so every row comes back
 * `0` — network-owned, which is what a re-scan would write for the shared tree and what an
 * uploads row would be corrected to by its next upsert.
 */
class Migration0009RefactorCdnFiles implements MigrationInterface {

	/** The hot lookup index, and the shape that keeps `synced_core_hashes()` index-only. */
	private const LOOKUP_INDEX   = 'idx_source_status_hash';
	private const LOOKUP_COLUMNS = '(`source`, `sync_status`, `rel_path_hash`, `content_hash`)';

	/** What that index looked like before `content_hash` joined it. */
	private const LOOKUP_COLUMNS_LEGACY = '(`source`, `sync_status`, `rel_path_hash`)';

	/**
	 * Columns 0007 declares and an older table lacks, in `column => definition` form.
	 * Both carry a default: the table holds rows, and these describe what the *next* scan
	 * or push records — `0` is "mtime unknown" (never fast-pathed) and `''` is "never
	 * uploaded". `AFTER` mirrors 0007's order, so `SHOW CREATE TABLE` reads the same
	 * whether an install was created before or after them.
	 */
	private const ADDED_COLUMNS = array(
		'remote_key' => "varchar(1024) NOT NULL DEFAULT '' AFTER `rel_path_hash`",
		'mtime'      => 'bigint unsigned NOT NULL DEFAULT 0 AFTER `size`',
	);

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::CDN_FILES );

		// Separate, existence-checked statements throughout: `ADD`/`DROP … IF [NOT] EXISTS`
		// is MariaDB-only, and one object already in its target state must not abort the
		// statement beside it.
		if ( Schema::index_exists( $table, 'idx_blog_id' ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `idx_blog_id`" );
		}

		if ( self::has_column( $table, BlogScope::COLUMN ) ) {
			$wpdb->query( 'ALTER TABLE `' . $table . '` DROP COLUMN `' . BlogScope::COLUMN . '`' );
		}

		foreach ( self::ADDED_COLUMNS as $column => $definition ) {
			if ( ! self::has_column( $table, $column ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}" );
			}
		}

		// Widened rather than left alone: `synced_core_hashes()` runs on every front-end
		// render and is affordable only while the index covers the `content_hash` that read
		// returns. Three columns still answer it, so the divergence is silent — a fresh
		// install would be fast and an upgraded one would pay a clustered lookup per row.
		if ( ! self::index_covers( $table, self::LOOKUP_INDEX, 'content_hash' ) ) {
			self::replace_lookup_index( $table, self::LOOKUP_COLUMNS );
		}
	}

	public static function down(): void {
		global $wpdb;

		$table  = Tables::name( Tables::CDN_FILES );
		$column = BlogScope::COLUMN;

		if ( self::index_covers( $table, self::LOOKUP_INDEX, 'content_hash' ) ) {
			self::replace_lookup_index( $table, self::LOOKUP_COLUMNS_LEGACY );
		}

		foreach ( array_keys( self::ADDED_COLUMNS ) as $added ) {
			if ( self::has_column( $table, $added ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$added}`" );
			}
		}

		if ( ! self::has_column( $table, $column ) ) {
			// Added WITH a default and stripped of it immediately after: the table may
			// hold rows, and `NOT NULL` with no default is rejected for an existing row
			// under `STRICT_TRANS_TABLES`. The end state matches Migration0007 —
			// no default, so a writer that forgets the column fails loudly.
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$column}` bigint unsigned NOT NULL DEFAULT 0 AFTER `id`" );
			$wpdb->query( "ALTER TABLE `{$table}` ALTER COLUMN `{$column}` DROP DEFAULT" );
		}

		Schema::add_index( $table, 'idx_blog_id', "(`{$column}`)" );
	}

	/**
	 * Re-declare the lookup index with a different column list. Dropped first rather than
	 * added beside a renamed twin: two composites over the same leading columns cost every
	 * write twice and leave the planner to choose. The add goes through
	 * {@see Schema::add_index()}, so a server that refuses the wider key raises instead of
	 * leaving the table with no lookup index at all.
	 */
	private static function replace_lookup_index( string $table, string $columns ): void {
		global $wpdb;

		if ( Schema::index_exists( $table, self::LOOKUP_INDEX ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `" . self::LOOKUP_INDEX . '`' );
		}

		Schema::add_index( $table, self::LOOKUP_INDEX, $columns );
	}

	private static function has_column( string $table, string $column ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ) ); // @phpstan-ignore argument.type (a shipped migration is never rewritten; the table name is Tables::name( Tables::CDN_FILES ), passed by up() and down().)
	}

	/**
	 * Whether an index already carries a column. `SHOW INDEX` reports one row per column
	 * of a composite, so the pair is what has to be asked for — the index existing says
	 * nothing about its width. False for an index that is not there at all, which is the
	 * same answer the caller acts on.
	 */
	private static function index_covers( string $table, string $index, string $column ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				// @phpstan-ignore argument.type (a shipped migration is never rewritten; the table name is Tables::name( Tables::CDN_FILES ), passed by up() and down().)
				"SHOW INDEX FROM `{$table}` WHERE Key_name = %s AND Column_name = %s",
				$index,
				$column
			)
		);
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
