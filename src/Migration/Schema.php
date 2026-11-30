<?php

namespace Durabl\Plugin\Migration;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * DDL mechanics shared by the schema migrations: run `dbDelta()`, verify the result,
 * drop, and add an index that may exceed the server's key limit.
 *
 * Exists so the "create, then confirm the table is really there, else throw" pair is
 * written once. It used to be copied into every creating migration, and the copy is
 * what matters: without the verification a rejected `CREATE`/`ALTER` returns quietly
 * and {@see Migrator} advances the stored schema version over a table that does not
 * exist.
 *
 * Table names always arrive from {@see \Durabl\Plugin\Model\Tables}, never built
 * here — one resolver, and it is the one that knows the schema is network-wide.
 */
final class Schema {

	/**
	 * Run a `CREATE TABLE` through `dbDelta()`.
	 *
	 * The include is guarded rather than unconditional: `dbDelta()` is already loaded
	 * on an upgrade request, and the guard is what lets the schema be asserted in unit
	 * tests, where there is no `wp-admin/includes/upgrade.php` to require.
	 *
	 * Blank lines are dropped first. `dbDelta()` reads the definition line by line, and
	 * on WordPress 6.3 a blank one, once the table exists, is taken for an unnamed index:
	 * every later pass over the table (a re-run migration, a catch-up) issued
	 * `ALTER TABLE … ADD `` (``)` and logged a SQL error. Migrations are never edited,
	 * so the definitions that carry blank lines for readability keep them.
	 */
	public static function create( string $sql ): void {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta( self::without_blank_lines( $sql ) );
	}

	/** $sql with every line that holds only whitespace removed. */
	public static function without_blank_lines( string $sql ): string {
		return (string) preg_replace( '/^[ \t]*\r?\n/m', '', $sql );
	}

	/** `CHARACTER SET`/`COLLATE` clause every table is created with. */
	public static function charset(): string {
		global $wpdb;

		return $wpdb->get_charset_collate();
	}

	/**
	 * Throw unless every named table now exists.
	 *
	 * @param string ...$tables Fully-qualified table names.
	 */
	public static function assert_created( string ...$tables ): void {
		global $wpdb;

		foreach ( $tables as $table ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				throw new \RuntimeException(
					esc_html( "Durabl: failed to create table {$table}: {$wpdb->last_error}" )
				);
			}
		}
	}

	/**
	 * Drop tables, most dependent first. `DROP TABLE IF EXISTS` is safe on both MySQL
	 * and MariaDB, unlike the `IF EXISTS` forms of `DROP COLUMN`/`DROP INDEX`.
	 *
	 * @param string ...$tables Fully-qualified table names.
	 */
	public static function drop( string ...$tables ): void {
		global $wpdb;

		foreach ( $tables as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}

	public static function index_exists( string $table, string $name ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( "SHOW INDEX FROM `{$table}` WHERE `Key_name` = '{$name}'" );
	}

	/**
	 * Add an index that may be too wide for the server's key limit, falling back to a
	 * narrower definition.
	 *
	 * The case is `(created_at, blog_id, path)` on `request_logs`: a 2 021-byte key that
	 * needs a DYNAMIC row format with a large index prefix. On an old COMPACT table
	 * (767-byte cap) the server rejects it, and the fallback keeps the range scan while
	 * giving up only the covering property — so the install gets a slower live-traffic
	 * widget instead of a failed migration. Kept out of the `CREATE TABLE` for the same
	 * reason: inside it, the rejection would take the whole table with it.
	 *
	 * @param string $columns  Column list, including the parentheses.
	 * @param string $fallback Narrower column list to try if the first is rejected.
	 */
	public static function add_index( string $table, string $name, string $columns, string $fallback = '' ): void {
		global $wpdb;

		if ( self::index_exists( $table, $name ) ) {
			return;
		}

		$suppress = $wpdb->suppress_errors();

		$wpdb->query( "ALTER TABLE `{$table}` ADD INDEX `{$name}` {$columns}" );

		if ( '' !== $fallback && ! self::index_exists( $table, $name ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD INDEX `{$name}` {$fallback}" );
		}

		$wpdb->suppress_errors( $suppress );

		if ( ! self::index_exists( $table, $name ) ) {
			throw new \RuntimeException(
				esc_html( "Durabl: failed to add index {$name} on {$table}: {$wpdb->last_error}" )
			);
		}
	}
}
