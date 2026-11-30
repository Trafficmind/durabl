<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Adds `cdn_retired_objects.attempts` and `next_attempt_at`: the push's failed deletes of a
 * retired object and the moment it may try again ({@see \Durabl\Plugin\Service\CdnSyncService}).
 *
 * Without them an object the storage refuses to delete stayed due, and every auto-sync tick
 * armed a full run for it. Existing rows get `0` and `NULL`: never refused, due once their
 * grace period is over, as before.
 */
class Migration0042AddCdnRetiredObjectAttempts implements MigrationInterface {

	/** Column => its definition, in table order. */
	private const COLUMNS = array(
		'attempts'        => 'int unsigned NOT NULL DEFAULT 0 AFTER `retired_at`',
		'next_attempt_at' => 'datetime DEFAULT NULL AFTER `attempts`',
	);

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::CDN_RETIRED_OBJECTS );

		foreach ( self::COLUMNS as $column => $definition ) {
			// Checked first: `ADD COLUMN IF NOT EXISTS` is MariaDB-only.
			if ( null === $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'" )
				&& false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}" ) ) {
				throw new \RuntimeException( 'Durabl: failed to add the CDN retired object purge attempt columns.' );
			}
		}
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::CDN_RETIRED_OBJECTS );

		// Checked first: `DROP COLUMN IF EXISTS` is MariaDB-only.
		foreach ( array_reverse( array_keys( self::COLUMNS ) ) as $column ) {
			if ( null !== $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'" ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" );
			}
		}
	}
}
