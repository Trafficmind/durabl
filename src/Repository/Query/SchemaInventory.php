<?php

namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Which of the plugin's tables exist, for the diagnostics report, and the database
 * server's version, limits and the account's privileges, for Tools → Site Information.
 */
class SchemaInventory {

	/**
	 * The database server's version, its largest packet and this session's SQL mode.
	 *
	 * @return array{version: string, max_packet: int|null, sql_mode: string}
	 */
	public function server(): array {
		global $wpdb;

		$version = (string) $wpdb->get_var( 'SELECT VERSION()' );
		$limits  = $wpdb->get_row( 'SELECT @@max_allowed_packet AS `max_packet`, @@SESSION.sql_mode AS `sql_mode`', ARRAY_A );

		return array(
			'version'    => $version,
			'max_packet' => isset( $limits['max_packet'] ) ? (int) $limits['max_packet'] : null,
			'sql_mode'   => (string) ( $limits['sql_mode'] ?? '' ),
		);
	}

	/**
	 * The privileges the database account holds on this database, read off `SHOW GRANTS`.
	 * `roles` is true when a role is granted too: `SHOW GRANTS` does not list a role's
	 * privileges. The grant lines can carry a password hash, so they are never returned.
	 *
	 * @return array{privileges: string[], roles: bool}|null Null when the grants could not be read.
	 */
	public function privileges(): ?array {
		global $wpdb;

		$grants = $wpdb->get_col( 'SHOW GRANTS FOR CURRENT_USER()' );
		if ( '' !== $wpdb->last_error || array() === $grants ) {
			return null;
		}
		$database = (string) $wpdb->get_var( 'SELECT DATABASE()' );
		if ( '' === $database ) {
			return null;
		}

		$privileges = array();
		$roles      = false;
		foreach ( $grants as $grant ) {
			$grant = (string) $grant;
			if ( 1 !== preg_match( '/^GRANT (.+?) ON (\S+)\.\* TO /', $grant, $match ) ) {
				// A role reads `GRANT `role`@`%` TO …`, with no ON.
				$roles = $roles || false === strpos( $grant, ' ON ' );
				continue;
			}
			if ( ! self::matches_database( trim( $match[2], '`' ), $database ) ) {
				continue;
			}
			foreach ( explode( ',', $match[1] ) as $privilege ) {
				$privileges[] = strtoupper( trim( $privilege ) );
			}
		}

		return array(
			'privileges' => array_values( array_unique( $privileges ) ),
			'roles'      => $roles,
		);
	}

	/**
	 * Whether a grant's database name covers `$database`: `*`, or a name where `%` and `_`
	 * are wildcards and `\_` is a literal underscore.
	 */
	private static function matches_database( string $pattern, string $database ): bool {
		if ( '*' === $pattern ) {
			return true;
		}

		$regex = '';
		foreach ( (array) preg_split( '/(\\\\.|%|_)/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $part ) {
			$part = (string) $part;
			if ( '%' === $part ) {
				$regex .= '.*';
			} elseif ( '_' === $part ) {
				$regex .= '.';
			} elseif ( 2 === strlen( $part ) && '\\' === $part[0] ) {
				$regex .= preg_quote( $part[1], '/' );
			} else {
				$regex .= preg_quote( $part, '/' );
			}
		}

		return 1 === preg_match( '/^' . $regex . '$/s', $database );
	}

	/**
	 * Tables the plugin expects but the database does not have. `null` when the
	 * database could not be asked.
	 *
	 * @return string[]|null Table suffixes.
	 */
	public function missing_tables(): ?array {
		global $wpdb;

		$wpdb->last_error = '';
		$found            = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix . DURABL_PREFIX ) . '%' ) );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$missing = array();
		foreach ( Tables::all() as $suffix ) {
			if ( ! in_array( Tables::name( $suffix ), $found, true ) ) {
				$missing[] = $suffix;
			}
		}

		return $missing;
	}

	/**
	 * Size of each of the plugin's tables, from `information_schema`: data plus indexes in
	 * bytes, and InnoDB's row estimate (it is not a count). `null` when it could not be read.
	 *
	 * @return array<string, array{rows: int, bytes: int}>|null Keyed by table suffix.
	 */
	public function sizes(): ?array {
		global $wpdb;

		$names = array();
		foreach ( Tables::all() as $suffix ) {
			$names[ Tables::name( $suffix ) ] = $suffix;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the placeholders are built for the list right here.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT `TABLE_NAME` AS `name`, `TABLE_ROWS` AS `row_count`, `DATA_LENGTH` + `INDEX_LENGTH` AS `bytes` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN (' . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')',
				array_keys( $names )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		$sizes = array();
		foreach ( $rows as $row ) {
			$suffix = $names[ $row['name'] ] ?? null;
			if ( null !== $suffix ) {
				$sizes[ $suffix ] = array(
					'rows'  => (int) $row['row_count'],
					'bytes' => (int) $row['bytes'],
				);
			}
		}
		ksort( $sizes );

		return $sizes;
	}
}
