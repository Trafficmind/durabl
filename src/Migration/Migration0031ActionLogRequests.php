<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Turns an `action_logs` row into the record of one request: what was requested, who
 * made it and with which (masked) parameters. The events that request caused go to the
 * new `action_log_events` table, one row each, so the row's own `action`, `status` and
 * `report` are dropped: an action is now one of those events.
 */
class Migration0031ActionLogRequests implements MigrationInterface {

	private const COLUMNS = array(
		'method'         => "varchar(10) NOT NULL DEFAULT '' AFTER `ip`",
		'host'           => "varchar(255) NOT NULL DEFAULT '' AFTER `method`",
		'path'           => "varchar(500) NOT NULL DEFAULT '' AFTER `host`",
		'request_action' => "varchar(100) NOT NULL DEFAULT '' AFTER `path`",
		'content_type'   => "varchar(100) NOT NULL DEFAULT '' AFTER `request_action`",
		'referer'        => "varchar(500) NOT NULL DEFAULT '' AFTER `content_type`",
		'http_status'    => 'smallint unsigned NOT NULL DEFAULT 0 AFTER `referer`',
		'role'           => "varchar(64) NOT NULL DEFAULT '' AFTER `http_status`",
		'login_method'   => "varchar(32) NOT NULL DEFAULT '' AFTER `role`",
		'country'        => "char(2) NOT NULL DEFAULT '' AFTER `login_method`",
		'user_agent'     => "varchar(500) NOT NULL DEFAULT '' AFTER `country`",
		'params'         => 'text DEFAULT NULL AFTER `user_agent`',
	);

	/** Dropped here; the definitions are what `down()` adds back. */
	private const DROPPED = array(
		'action' => "varchar(32) NOT NULL DEFAULT '' AFTER `network_id`",
		'status' => "enum('success','partial','failed') NOT NULL DEFAULT 'success' AFTER `ip`",
		'report' => 'text DEFAULT NULL AFTER `status`',
	);

	/**
	 * The listing's period filter, and core's personal-data tools, which look a record up
	 * by the account or by the address stored on it.
	 */
	private const INDEXES = array(
		'idx_network_created' => '(`network_id`, `created_at`)',
		'idx_user_id'         => '(`user_id`, `id`)',
		'idx_email'           => '(`email`, `id`)',
	);

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::ACTION_LOGS );

		// Checked first: `ADD COLUMN IF NOT EXISTS` is MariaDB-only.
		foreach ( self::COLUMNS as $column => $definition ) {
			if ( ! self::has_column( $table, $column ) && false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}" ) ) {
				throw new \RuntimeException( 'Durabl: failed to add an action log request column.' );
			}
		}

		foreach ( array_keys( self::DROPPED ) as $column ) {
			if ( self::has_column( $table, $column ) && false === $wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" ) ) {
				throw new \RuntimeException( 'Durabl: failed to drop an action log column.' );
			}
		}

		foreach ( self::INDEXES as $name => $columns ) {
			Schema::add_index( $table, $name, $columns );
		}

		$c      = Schema::charset();
		$events = Tables::name( Tables::ACTION_LOG_EVENTS );

		Schema::create(
			"CREATE TABLE `{$events}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `log_id` bigint unsigned NOT NULL,
			  `category` varchar(32) NOT NULL,
			  `type` varchar(64) NOT NULL,
			  `subject` varchar(255) NOT NULL DEFAULT '',
			  `data` text NOT NULL,
			  PRIMARY KEY  (`id`),
			  KEY `idx_log_id` (`log_id`),
			  KEY `idx_category` (`category`, `log_id`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $events );
	}

	public static function down(): void {
		global $wpdb;

		Schema::drop( Tables::name( Tables::ACTION_LOG_EVENTS ) );

		$table = Tables::name( Tables::ACTION_LOGS );

		// Checked first: `DROP INDEX IF EXISTS` and `DROP COLUMN IF EXISTS` are MariaDB-only.
		foreach ( array_keys( self::INDEXES ) as $name ) {
			if ( Schema::index_exists( $table, $name ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$name}`" );
			}
		}
		foreach ( array_reverse( array_keys( self::COLUMNS ) ) as $column ) {
			if ( self::has_column( $table, $column ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `{$column}`" );
			}
		}
		foreach ( self::DROPPED as $column => $definition ) {
			if ( ! self::has_column( $table, $column ) ) {
				$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}" );
			}
		}
	}

	private static function has_column( string $table, string $column ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'" );
	}
}
