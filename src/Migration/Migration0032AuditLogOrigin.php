<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Adds `origin` to `action_logs` and `login_attempts`: where the request or the sign-in
 * came from, as the Audit Log names it (`wp-admin`, `rest`, `cron`, `cli`, `xmlrpc`,
 * `site`). Rows written before it keep `''`.
 */
class Migration0032AuditLogOrigin implements MigrationInterface {

	/** Table constant => the column `origin` goes after. */
	private const TABLES = array(
		Tables::ACTION_LOGS    => 'params',
		Tables::LOGIN_ATTEMPTS => 'site',
	);

	public static function up(): void {
		global $wpdb;

		foreach ( self::TABLES as $key => $after ) {
			$table = Tables::name( $key );

			if ( ! self::has_origin( $table ) && false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `origin` varchar(16) NOT NULL DEFAULT '' AFTER `{$after}`" ) ) {
				throw new \RuntimeException( 'Durabl: failed to add the origin column to an Audit Log table.' );
			}
		}
	}

	public static function down(): void {
		global $wpdb;

		foreach ( array_keys( self::TABLES ) as $key ) {
			$table = Tables::name( $key );

			if ( self::has_origin( $table ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `origin`" );
			}
		}
	}

	private static function has_origin( string $table ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'origin'" );
	}
}
