<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Marks only eligible password failures as credential evidence. Existing rows default
 * to false and an empty reason; no historical failure is reclassified.
 */
class Migration0041LoginAttemptCredentialFailure implements MigrationInterface {

	private const CREDENTIAL_FAILURE = 'credential_failure';
	private const REASON             = 'reason';

	public static function up(): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();
		try {
			$table = Tables::name( Tables::LOGIN_ATTEMPTS );
			$add   = array();
			if ( ! self::has_column( $table, self::CREDENTIAL_FAILURE ) ) {
				$add[] = 'ADD COLUMN `credential_failure` tinyint(1) unsigned NOT NULL DEFAULT 0';
			}
			if ( ! self::has_column( $table, self::REASON ) ) {
				$add[] = "ADD COLUMN `reason` varchar(64) NOT NULL DEFAULT ''";
			}
			if ( array() !== $add && false === $wpdb->query( 'ALTER TABLE `' . $table . '` ' . implode( ', ', $add ) ) ) {
				throw new \RuntimeException( 'Durabl: failed to add credential evidence columns to login attempts.' );
			}
			if ( ! self::has_column( $table, self::CREDENTIAL_FAILURE ) || ! self::has_column( $table, self::REASON ) ) {
				throw new \RuntimeException( 'Durabl: could not verify credential evidence columns on login attempts.' );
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
			$drop  = array();
			if ( self::has_column( $table, self::REASON ) ) {
				$drop[] = 'DROP COLUMN `reason`';
			}
			if ( self::has_column( $table, self::CREDENTIAL_FAILURE ) ) {
				$drop[] = 'DROP COLUMN `credential_failure`';
			}
			if ( array() !== $drop ) {
				$wpdb->query( 'ALTER TABLE `' . $table . '` ' . implode( ', ', $drop ) );
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
	}

	private static function has_column( string $table, string $column ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'" );
	}
}
