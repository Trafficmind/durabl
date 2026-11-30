<?php

namespace Durabl\Plugin\Tools\Database;

use Durabl\Plugin\Repository\Query\TextColumns;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Reads one table for a backup (TM-3009): its columns, the key its rows are walked by,
 * and one batch of rows after a cursor.
 *
 * **Rows are read by key, never by an unordered `OFFSET`**, which skips and repeats rows
 * as the table changes between batches. The key is the primary key, or else a unique
 * index with no nullable column and no prefix part — the same uniqueness under the
 * same order, which is what lets `WHERE (key) > (last) ORDER BY key` resume exactly. A
 * composite key compares column by column (`a > x OR (a = x AND b > y)`). Cursor values
 * are kept as written: integers as digits, binary columns as hex (bound as `0x…`, so a
 * `binary(16)` UUID key works), anything else as a string bound through `prepare()` and
 * compared under the column's own collation — the order `ORDER BY` uses. A table with no
 * such key is read by `ORDER BY` every column with `LIMIT`/`OFFSET`, and the backup's
 * manifest says so.
 *
 * Generated columns are left out of the column list: the server computes them, and an
 * `INSERT` naming one fails.
 *
 * Batches are read through `$wpdb`, so a whole batch is held in memory; the caller keeps
 * them small.
 */
final class TableSource {

	/** Integer types: written bare. */
	private const INT_TYPES = array( 'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'year' );

	/** Types whose bytes are written as hex. */
	private const HEX_TYPES = array( 'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection', 'geomcollection' );

	/**
	 * The table's layout: the columns written (with how), and the key the walk follows.
	 *
	 * @return array{columns:string[],kinds:string[],select:string[],key:string[],key_kinds:string[]}|null
	 *         Null when the table cannot be read.
	 */
	public static function layout( string $table ): ?array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT `COLUMN_NAME` AS `name`, `DATA_TYPE` AS `type`, `EXTRA` AS `extra`'
				. ' FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = %s'
				. ' ORDER BY `ORDINAL_POSITION`',
				$table
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || array() === $rows ) {
			return null;
		}

		$columns = array();
		$kinds   = array();
		$select  = array();
		$types   = array();
		foreach ( $rows as $row ) {
			$name           = (string) $row['name'];
			$type           = strtolower( (string) $row['type'] );
			$types[ $name ] = $type;
			if ( TextColumns::generated( (string) $row['extra'] ) ) {
				continue;
			}

			$columns[] = $name;
			$kinds[]   = self::kind( $type );
			$select[]  = self::select_expression( $name, $type );
		}
		if ( array() === $columns ) {
			return null;
		}

		$key = self::walk_key( $table );

		return array(
			'columns'   => $columns,
			'kinds'     => $kinds,
			'select'    => $select,
			'key'       => $key,
			'key_kinds' => array_map(
				static function ( string $column ) use ( $types ): string {
					return self::kind( $types[ $column ] ?? '' );
				},
				$key
			),
		);
	}

	/**
	 * Hand one batch of rows after `$cursor`, in key order, to `$each` — each row the column
	 * values, then the key values.
	 *
	 * @param array{columns:string[],kinds:string[],select:string[],key:string[],key_kinds:string[]} $layout
	 * @param string[]|null                     $cursor The key values of the last row read, as {@see self::cursor_of()} gave them; null to start.
	 * @param int                               $offset Rows already read, for a table walked without a key.
	 * @param callable(array<int,string|null>):void $each
	 * @return array{rows:int,last:array<int,string|null>|null}|null The rows handed on and the last of them; null on a failed read.
	 */
	public static function batch( string $table, array $layout, ?array $cursor, int $offset, int $limit, callable $each ): ?array {
		global $wpdb;

		// Every expression gets an alias of its own: `$wpdb` fetches rows as objects, so two
		// expressions under one name — a key column read again for the cursor — would
		// collapse into one value and leave the cursor empty.
		$select = array();
		foreach ( $layout['select'] as $i => $expression ) {
			$select[] = $expression . ' AS `c' . $i . '`';
		}
		foreach ( $layout['key'] as $i => $column ) {
			$select[] = ( SqlDumpFormat::KIND_HEX === $layout['key_kinds'][ $i ]
				? 'HEX(' . SqlDumpFormat::identifier( $column ) . ')'
				: SqlDumpFormat::identifier( $column ) ) . ' AS `k' . $i . '`';
		}

		$sql = 'SELECT ' . implode( ',', $select ) . ' FROM ' . SqlDumpFormat::identifier( $table );
		if ( array() !== $layout['key'] ) {
			if ( null !== $cursor ) {
				$sql .= ' WHERE ' . self::after( $layout['key'], $layout['key_kinds'], $cursor );
			}
			$sql .= ' ORDER BY ' . implode( ',', array_map( array( SqlDumpFormat::class, 'identifier' ), $layout['key'] ) )
				. $wpdb->prepare( ' LIMIT %d', max( 1, $limit ) );
		} else {
			$sql .= ' ORDER BY ' . implode( ',', array_map( array( SqlDumpFormat::class, 'identifier' ), $layout['columns'] ) )
				. $wpdb->prepare( ' LIMIT %d OFFSET %d', max( 1, $limit ), max( 0, $offset ) );
		}

		return self::stream( $sql, $each );
	}

	/**
	 * Hand a query's rows, as lists of values, to `$each`.
	 *
	 * @param callable(array<int,string|null>):void $each
	 * @return array{rows:int,last:array<int,string|null>|null}|null Null when the query fails.
	 */
	private static function stream( string $sql, callable $each ): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$wpdb->last_error = '';
		$rows             = $wpdb->get_results( $sql, ARRAY_N );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}
		// `$wpdb` keeps the batch as objects until its next query; only `$rows` is needed.
		$wpdb->flush();

		$last = null;
		foreach ( $rows as $row ) {
			$each( $row );
			$last = $row;
		}

		return array(
			'rows' => count( $rows ),
			'last' => $last,
		);
	}

	/**
	 * The cursor a row leaves: its key values, the trailing part of what {@see self::batch()} read.
	 *
	 * @param array<int,mixed> $row
	 * @return string[]
	 */
	public static function cursor_of( array $row, int $columns, int $keys ): array {
		return array_map( 'strval', array_slice( $row, $columns, $keys ) );
	}

	/** The rows the table holds now, or null when the count fails. */
	public static function count( string $table ): ?int {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$wpdb->last_error = '';
		$count            = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . SqlDumpFormat::identifier( $table ) );

		return null === $count || '' !== (string) $wpdb->last_error ? null : (int) $count;
	}

	/** The server's own `CREATE TABLE` text, or null. */
	public static function create_statement( string $table ): ?string {
		global $wpdb;

		$row = $wpdb->get_row( 'SHOW CREATE TABLE ' . SqlDumpFormat::identifier( $table ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- reads the definition, changes nothing

		return is_array( $row ) && isset( $row[1] ) && '' !== (string) $row[1] ? (string) $row[1] : null;
	}

	/**
	 * The `WHERE` that resumes after a cursor: `a > x OR (a = x AND b > y) …`.
	 *
	 * @param string[] $key
	 * @param string[] $kinds
	 * @param string[] $cursor
	 */
	public static function after( array $key, array $kinds, array $cursor ): string {
		$terms = array();
		$equal = array();
		foreach ( $key as $i => $column ) {
			$quoted  = SqlDumpFormat::identifier( $column );
			$literal = self::literal( (string) ( $cursor[ $i ] ?? '' ), $kinds[ $i ] ?? SqlDumpFormat::KIND_TEXT );
			$terms[] = '(' . implode( ' AND ', array_merge( $equal, array( $quoted . ' > ' . $literal ) ) ) . ')';
			$equal[] = $quoted . ' = ' . $literal;
		}

		return '(' . implode( ' OR ', $terms ) . ')';
	}

	/** How a column of `$type` is written. */
	private static function kind( string $type ): string {
		if ( in_array( $type, self::INT_TYPES, true ) || 'bit' === $type ) {
			return SqlDumpFormat::KIND_INT;
		}

		return in_array( $type, self::HEX_TYPES, true ) ? SqlDumpFormat::KIND_HEX : SqlDumpFormat::KIND_TEXT;
	}

	/** What the `SELECT` reads for a column: its bytes as hex, a `bit` as its number. */
	private static function select_expression( string $column, string $type ): string {
		$quoted = SqlDumpFormat::identifier( $column );
		if ( 'bit' === $type ) {
			return 'CAST(' . $quoted . ' AS UNSIGNED)';
		}

		return in_array( $type, self::HEX_TYPES, true ) ? 'HEX(' . $quoted . ')' : $quoted;
	}

	/** A cursor value as SQL for its column's kind. */
	public static function literal( string $value, string $kind ): string {
		global $wpdb;

		if ( SqlDumpFormat::KIND_INT === $kind && 1 === preg_match( '/^-?\d+$/', $value ) ) {
			return $value;
		}
		if ( SqlDumpFormat::KIND_HEX === $kind && 1 === preg_match( '/^(?:[0-9A-Fa-f]{2})*$/', $value ) ) {
			return '' === $value ? "X''" : '0x' . $value;
		}

		// prepare() answers null only for a statement it refuses, which one %s and one value is not.
		return (string) $wpdb->prepare( '%s', $value );
	}

	/**
	 * The key a walk can follow: the primary key, else the first unique index with no
	 * nullable column and no prefix part; empty when there is none.
	 *
	 * @return string[] The key's columns.
	 */
	private static function walk_key( string $table ): array {
		global $wpdb;

		$rows = $wpdb->get_results( 'SHOW INDEX FROM ' . SqlDumpFormat::identifier( $table ), ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$indexes = array();
		foreach ( $rows as $row ) {
			$name = (string) ( $row['Key_name'] ?? '' );
			if ( '0' !== (string) ( $row['Non_unique'] ?? '1' ) ) {
				continue;
			}
			if ( ! isset( $indexes[ $name ] ) ) {
				$indexes[ $name ] = array(
					'usable'  => true,
					'columns' => array(),
				);
			}
			$column = isset( $row['Column_name'] ) ? (string) $row['Column_name'] : '';
			if ( '' === $column || null !== ( $row['Sub_part'] ?? null ) || 'YES' === strtoupper( (string) ( $row['Null'] ?? '' ) ) ) {
				$indexes[ $name ]['usable'] = false;
			}
			$indexes[ $name ]['columns'][ (int) ( $row['Seq_in_index'] ?? 0 ) ] = $column;
		}

		if ( isset( $indexes['PRIMARY'] ) && $indexes['PRIMARY']['usable'] ) {
			ksort( $indexes['PRIMARY']['columns'] );

			return array_values( $indexes['PRIMARY']['columns'] );
		}
		foreach ( $indexes as $index ) {
			if ( $index['usable'] ) {
				ksort( $index['columns'] );

				return array_values( $index['columns'] );
			}
		}

		return array();
	}
}
