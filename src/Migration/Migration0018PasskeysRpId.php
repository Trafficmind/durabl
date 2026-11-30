<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * `passkeys.rp_id`: the relying-party ID the registration ceremony ran under.
 *
 * The browser offers a credential only to the relying party it was registered with, and
 * that relying party is the serving blog's own host unless an override names a parent
 * domain ({@see \Durabl\Plugin\LoginSecurity\PasskeyPolicy::rp_id()}), so on a
 * subdomain or mapped-domain network a credential registered on one blog is unusable on
 * another. The column records which blog's that was. It is a record, not a gate:
 * "passkeys only" counts every credential on every blog
 * ({@see \Durabl\Plugin\LoginSecurity\PasswordAuthGate}), because a subdomain
 * network's one cookie domain carries a password sign-in on any blog to all of them.
 *
 * `''` means "registered before this column existed". No backfill: the RP ID a past
 * ceremony ran under is recorded nowhere else.
 *
 * `varchar(253)`, the longest DNS name, in the table's own character set: a relying-party
 * ID is compared with a value bound through `%s`, and a narrower column charset would make
 * that comparison a collation question for no gain. Appended, so MySQL 8.0.12+ and
 * MariaDB 10.3+ add it instantly. No index — the one read that filters on it is already
 * narrowed to one account by `idx_passkeys_user_id`.
 */
class Migration0018PasskeysRpId implements MigrationInterface {

	private const COLUMN = 'rp_id';

	public static function up(): void {
		global $wpdb;

		$table = Tables::name( Tables::PASSKEYS );

		// Checked first: `ADD COLUMN IF NOT EXISTS` is MariaDB-only.
		if ( ! self::has_column( $table ) ) {
			$wpdb->query( 'ALTER TABLE `' . $table . '` ADD COLUMN `' . self::COLUMN . "` varchar(253) NOT NULL DEFAULT ''" );
		}

		// Verified, because every registration names the column: advancing
		// `schema_version` over a table without it would fail each one.
		if ( ! self::has_column( $table ) ) {
			throw new \RuntimeException(
				esc_html( "Durabl: failed to add `{$table}`.`" . self::COLUMN . "`: {$wpdb->last_error}" )
			);
		}
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::PASSKEYS );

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
