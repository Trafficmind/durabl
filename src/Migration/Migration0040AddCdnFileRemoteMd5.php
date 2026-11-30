<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Adds `cdn_files.remote_md5` — the MD5 of the bytes the last upload put on the storage — and a
 * key on `remote_key`, so the changes feed ({@see \Durabl\Plugin\Service\CdnRemoteChangesService})
 * can match the storage's paths to rows.
 *
 * The hash is of what was uploaded, not of the local file: a stylesheet goes up rewritten, so
 * its `content_hash` differs from the object's MD5. `NULL` means no upload recorded it (rows
 * uploaded before this migration, never uploaded rows); such a row is never judged by hash.
 * Existing rows are not backfilled: their next upload fills it.
 */
class Migration0040AddCdnFileRemoteMd5 implements MigrationInterface {

	private const COLUMN     = 'remote_md5';
	private const INDEX_NAME = 'remote_key';

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::CDN_FILES );

		// Checked first: `ADD COLUMN IF NOT EXISTS` is MariaDB-only.
		if ( null === $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '" . self::COLUMN . "'" )
			&& false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `" . self::COLUMN . '` char(32) DEFAULT NULL AFTER `remote_key`' ) ) {
			throw new \RuntimeException( 'Durabl: failed to add the CDN file remote MD5 column.' );
		}

		// A prefix: a 1024-character key exceeds the index length limit.
		Schema::add_index( $table, self::INDEX_NAME, '(`remote_key`(191))' );
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::CDN_FILES );

		// Checked first: `DROP INDEX IF EXISTS` and `DROP COLUMN IF EXISTS` are MariaDB-only.
		if ( Schema::index_exists( $table, self::INDEX_NAME ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `" . self::INDEX_NAME . '`' );
		}
		if ( null !== $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '" . self::COLUMN . "'" ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `" . self::COLUMN . '`' );
		}
	}
}
