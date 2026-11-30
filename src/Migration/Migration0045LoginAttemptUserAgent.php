<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Records the browser's User-Agent with each sign-in attempt, so the Activity tab can
 * name the device. Existing rows keep an empty value; no backfill.
 */
class Migration0045LoginAttemptUserAgent implements MigrationInterface {

	private const COLUMN = 'user_agent';

	public static function up(): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		try {
			$table = Tables::name( Tables::LOGIN_ATTEMPTS );
			if ( ! self::has_column( $table ) && false === $wpdb->query( 'ALTER TABLE `' . $table . "` ADD COLUMN `user_agent` varchar(500) NOT NULL DEFAULT ''" ) ) {
				throw new \RuntimeException( 'Durabl: failed to add the user agent column to login attempts.' );
			}
			if ( ! self::has_column( $table ) ) {
				throw new \RuntimeException( 'Durabl: could not verify the user agent column on login attempts.' );
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	public static function down(): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		try {
			$table = Tables::name( Tables::LOGIN_ATTEMPTS );
			if ( self::has_column( $table ) ) {
				$wpdb->query( 'ALTER TABLE `' . $table . '` DROP COLUMN `user_agent`' );
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	private static function has_column( string $table ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '" . self::COLUMN . "'" );
	}
}
