<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Makes `custom_rules_logs` one counter row per rule per 30-minute bucket.
 *
 * `context_hash` was part of the unique key and nothing reads it, so a blocked or
 * challenged request with a new context added a row instead of a count. The rows of
 * each (rule, bucket) pair are merged into one, the key moves to
 * `uq_rule_bucket (rule_id, bucket_started_at)`, and the column goes. `idx_rule_id` goes
 * too: the new key leads with `rule_id`.
 *
 * Each step is guarded by its own state, so a retried `up()` resumes where it stopped.
 */
class Migration0035DropCustomRuleLogContextHash implements MigrationInterface {

	private const COLUMN     = 'context_hash';
	private const BUCKET_KEY = 'uq_rule_bucket';
	private const HASH_KEY   = 'uq_rule_hash_bucket';
	private const RULE_KEY   = 'idx_rule_id';

	public static function up(): void {
		$table = Tables::name( Tables::CUSTOM_RULES_LOGS );

		if ( self::has_column( $table ) ) {
			self::merge_and_clear_hashes( $table );
		}

		self::add_key( $table, self::BUCKET_KEY, 'UNIQUE KEY `' . self::BUCKET_KEY . '` (`rule_id`, `bucket_started_at`)' );
		self::drop_key( $table, self::HASH_KEY );
		self::drop_key( $table, self::RULE_KEY );
		self::drop_column( $table );
	}

	/**
	 * Best-effort and never throwing: a failed `down()` abandons the rest of
	 * `Migrator::rollback()`. Merged rows are not split again. `uq_rule_bucket` is dropped
	 * only once the old key is back, so the table always keeps a unique key.
	 */
	public static function down(): void {
		global $wpdb;

		$table    = Tables::name( Tables::CUSTOM_RULES_LOGS );
		$suppress = $wpdb->suppress_errors();

		if ( ! self::has_column( $table ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `" . self::COLUMN . "` char(64) NOT NULL DEFAULT '' AFTER `rule_id`" );
		}
		if ( ! Schema::index_exists( $table, self::RULE_KEY ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD INDEX `" . self::RULE_KEY . '` (`rule_id`)' );
		}
		if ( ! Schema::index_exists( $table, self::HASH_KEY ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD UNIQUE KEY `" . self::HASH_KEY . '` (`rule_id`, `' . self::COLUMN . '`, `bucket_started_at`)' );
		}
		if ( Schema::index_exists( $table, self::HASH_KEY ) && Schema::index_exists( $table, self::BUCKET_KEY ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `" . self::BUCKET_KEY . '`' );
		}

		$wpdb->suppress_errors( $suppress );
	}

	/** Whether any (rule, bucket) pair holds more than one row. */
	private static function has_duplicates( string $table ): bool {
		global $wpdb;

		$found = $wpdb->get_var(
			Sql::prepare(
				'SELECT 1 FROM %i GROUP BY `rule_id`, `bucket_started_at` HAVING COUNT(*) > 1 LIMIT 1',
				$table
			)
		);

		if ( null === $found && '' !== $wpdb->last_error ) {
			throw new \RuntimeException( esc_html( "Durabl: failed to read duplicate rule hits in {$table}: {$wpdb->last_error}" ) );
		}

		return null !== $found;
	}

	/**
	 * Leaves one row per (rule, bucket) pair with an empty hash, so a hit recorded before
	 * the new key exists updates that row rather than adding one.
	 *
	 * Where a pair holds several rows, the lowest id is kept with the pair's total count
	 * (capped at the `int unsigned` maximum), earliest `created_at` and latest
	 * `updated_at`, and the other rows are deleted, in one transaction with the hash reset:
	 * a failed statement leaves the rows as they were and the retry does not count a hit
	 * twice. Without duplicates the reset runs alone. A reset that collides with a row a
	 * new hit added under the old key fails and throws; the retry merges that row.
	 */
	private static function merge_and_clear_hashes( string $table ): void {
		global $wpdb;

		// Setting `updated_at` to itself keeps its ON UPDATE clause from firing.
		$clear = Sql::prepare(
			"UPDATE %i SET `context_hash` = '', `updated_at` = `updated_at` WHERE `context_hash` <> ''",
			$table
		);

		if ( ! self::has_duplicates( $table ) ) {
			if ( null === $clear || false === $wpdb->query( $clear ) ) {
				throw new \RuntimeException( esc_html( "Durabl: failed to clear the context hashes in {$table}: {$wpdb->last_error}" ) );
			}

			return;
		}

		$statements = array(
			Sql::prepare(
				'UPDATE %i AS `keep`
				   JOIN ( SELECT MIN(`id`) AS `id`, LEAST( SUM(`count`), 4294967295 ) AS `total`,
				                 MIN(`created_at`) AS `first_at`, MAX(`updated_at`) AS `last_at`
				            FROM %i
				           GROUP BY `rule_id`, `bucket_started_at`
				          HAVING COUNT(*) > 1 ) AS `merged`
				     ON `merged`.`id` = `keep`.`id`
				    SET `keep`.`count` = `merged`.`total`,
				        `keep`.`created_at` = `merged`.`first_at`,
				        `keep`.`updated_at` = `merged`.`last_at`',
				$table,
				$table
			),
			Sql::prepare(
				'DELETE `dup` FROM %i AS `dup`
				   JOIN ( SELECT `rule_id`, `bucket_started_at`, MIN(`id`) AS `keep_id`
				            FROM %i
				           GROUP BY `rule_id`, `bucket_started_at`
				          HAVING COUNT(*) > 1 ) AS `merged`
				     ON `merged`.`rule_id` = `dup`.`rule_id`
				    AND `merged`.`bucket_started_at` = `dup`.`bucket_started_at`
				    AND `dup`.`id` <> `merged`.`keep_id`',
				$table,
				$table
			),
			$clear,
		);

		$wpdb->query( 'START TRANSACTION' );

		foreach ( $statements as $sql ) {
			if ( null === $sql || false === $wpdb->query( $sql ) ) {
				$error = $wpdb->last_error;
				$wpdb->query( 'ROLLBACK' );

				throw new \RuntimeException( esc_html( "Durabl: failed to merge duplicate rule hits in {$table}: {$error}" ) );
			}
		}

		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$error = $wpdb->last_error;
			$wpdb->query( 'ROLLBACK' );

			throw new \RuntimeException( esc_html( "Durabl: failed to commit merged rule hits in {$table}: {$error}" ) );
		}
	}

	/** Checked first: `ADD … IF NOT EXISTS` is MariaDB-only. */
	private static function add_key( string $table, string $name, string $definition ): void {
		global $wpdb;

		if ( Schema::index_exists( $table, $name ) ) {
			return;
		}

		$wpdb->query( "ALTER TABLE `{$table}` ADD {$definition}" );

		if ( ! Schema::index_exists( $table, $name ) ) {
			throw new \RuntimeException( esc_html( "Durabl: failed to add key {$name} on {$table}: {$wpdb->last_error}" ) );
		}
	}

	/** Checked first: `DROP INDEX IF EXISTS` is MariaDB-only. */
	private static function drop_key( string $table, string $name ): void {
		global $wpdb;

		if ( ! Schema::index_exists( $table, $name ) ) {
			return;
		}

		$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$name}`" );

		if ( Schema::index_exists( $table, $name ) ) {
			throw new \RuntimeException( esc_html( "Durabl: failed to drop key {$name} on {$table}: {$wpdb->last_error}" ) );
		}
	}

	/** Checked first: `DROP COLUMN IF EXISTS` is MariaDB-only. */
	private static function drop_column( string $table ): void {
		global $wpdb;

		if ( ! self::has_column( $table ) ) {
			return;
		}

		$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `" . self::COLUMN . '`' );

		if ( self::has_column( $table ) ) {
			throw new \RuntimeException( esc_html( "Durabl: failed to drop column context_hash from {$table}: {$wpdb->last_error}" ) );
		}
	}

	private static function has_column( string $table ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( Sql::prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, self::COLUMN ) );
	}
}
