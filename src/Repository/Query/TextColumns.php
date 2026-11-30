<?php
namespace Durabl\Plugin\Repository\Query;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * The text columns of this installation's tables, read from `information_schema` in one
 * statement — what Find and replace may search on Tools → Database (TM-3009).
 *
 * Text means `char`, `varchar` and the four `text` types; binary and numeric columns
 * never hold text a replacement could keep valid, and a native `json` column is left out
 * because the server re-serialises what is written into it, so the value read back is not
 * the value compared on the next write. Generated columns are the server's to compute.
 * Bounded to `$wpdb->base_prefix` like {@see DatabaseTableSizes}.
 */
final class TextColumns {

	/** The text types searched. */
	public const TYPES = array( 'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext' );

	/**
	 * Every text column under the prefix, in table and column order; null when the server
	 * would not say.
	 *
	 * @return array<int,array{table:string,name:string,type:string,charset:string,max:int}>|null
	 */
	public static function read(): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$types = implode( ',', array_fill( 0, count( self::TYPES ), '%s' ) );
		$query = Sql::prepare(
			'SELECT `TABLE_NAME` AS `table_name`, `COLUMN_NAME` AS `column_name`, `DATA_TYPE` AS `data_type`,'
			. ' `CHARACTER_SET_NAME` AS `charset`, `CHARACTER_MAXIMUM_LENGTH` AS `max_length`, `EXTRA` AS `extra`'
			. ' FROM `information_schema`.`COLUMNS`'
			. ' WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE %s AND `DATA_TYPE` IN (' . $types . ')'
			. ' ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`',
			$wpdb->esc_like( (string) $wpdb->base_prefix ) . '%',
			...self::TYPES
		);

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare() above.
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		$columns = array();
		foreach ( $rows as $row ) {
			if ( self::generated( (string) ( $row['extra'] ?? '' ) ) ) {
				continue;
			}
			$columns[] = array(
				'table'   => (string) $row['table_name'],
				'name'    => (string) $row['column_name'],
				'type'    => strtolower( (string) $row['data_type'] ),
				'charset' => strtolower( (string) ( $row['charset'] ?? '' ) ),
				'max'     => (int) ( $row['max_length'] ?? 0 ),
			);
		}

		return $columns;
	}

	/**
	 * Whether an `information_schema.COLUMNS.EXTRA` value names a generated column.
	 *
	 * MySQL writes `VIRTUAL GENERATED` or `STORED GENERATED`; MariaDB writes those, or
	 * `PERSISTENT GENERATED`, or `VIRTUAL`/`PERSISTENT` alone on older releases. MySQL 8
	 * also writes `DEFAULT_GENERATED` for an ordinary column with an expression default
	 * (`DEFAULT CURRENT_TIMESTAMP`), which holds stored data and must not match.
	 */
	public static function generated( string $extra ): bool {
		return 1 === preg_match( '/\\b(?:VIRTUAL|STORED|PERSISTENT)\\b/i', $extra );
	}
}
