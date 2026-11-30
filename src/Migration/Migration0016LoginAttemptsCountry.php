<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * `login_attempts.country`: the ISO 3166-1 alpha-2 code the local GeoIP lookup resolved
 * for the attempt's IP address, shown as a flag beside it on Login Security → Activity.
 *
 * `''` is a valid, permanent value rather than a placeholder: rows recorded before this
 * migration, private or unresolved addresses, and an install without GeoIP consent or
 * database all store it. Existing rows are deliberately **not** backfilled — a lookup at
 * upgrade time would depend on the consent and the database present at that moment, and
 * the rows age out within the 30-day retention anyway.
 *
 * Appended rather than placed `AFTER ip`: every statement names its columns, so the
 * position is cosmetic, and an appended column lets MySQL 8.0.12+ and MariaDB 10.3+ add
 * it instantly instead of rebuilding the table. No index — nothing filters or groups by it.
 */
class Migration0016LoginAttemptsCountry implements MigrationInterface {

	private const COLUMN = 'country';

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::LOGIN_ATTEMPTS );

		// Checked first: `ADD COLUMN IF NOT EXISTS` is MariaDB-only.
		if ( ! self::has_column( $table ) ) {
			$wpdb->query( 'ALTER TABLE `' . $table . '` ADD COLUMN `' . self::COLUMN . "` char(2) NOT NULL DEFAULT ''" );
		}

		// Verified, because every insert names the column: advancing `schema_version` over
		// a table without it would fail each sign-in's write, and those failures are
		// suppressed inside the login request.
		if ( ! self::has_column( $table ) ) {
			throw new \RuntimeException(
				esc_html( "Durabl: failed to add `{$table}`.`" . self::COLUMN . "`: {$wpdb->last_error}" )
			);
		}
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::LOGIN_ATTEMPTS );

		// Checked first: `DROP COLUMN IF EXISTS` is MariaDB-only.
		if ( self::has_column( $table ) ) {
			$wpdb->query( 'ALTER TABLE `' . $table . '` DROP COLUMN `' . self::COLUMN . '`' );
		}
	}

	private static function has_column( string $table ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE '" . self::COLUMN . "'" );
	}
}
