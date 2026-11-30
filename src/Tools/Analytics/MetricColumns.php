<?php

namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * SQL/PHP fold helpers shared by the aggregate counter vocabularies
 * ({@see TrafficMetrics}, {@see CrawlerMetrics}).
 *
 * Every user stores its counters as additive columns, so folding a tier into a
 * coarser one is a plain `SUM()` and the PHP-side merge is a column-wise add.
 * Writes are assignments (`col = VALUES(col)`), never increments — that is what
 * makes a repeated rollup pass idempotent.
 *
 * VALUES() rather than the MySQL 8.0.20+ alias form: MariaDB has no alias syntax.
 */
trait MetricColumns {

	/**
	 * Column => aggregate expression over `request_logs` rows.
	 *
	 * Public because an `INSERT … SELECT` needs the map rather than the joined list: it has
	 * to name its target columns and select a value for each, and generating both from one
	 * source is what keeps them paired.
	 *
	 * @return array<string,string>
	 * @phpstan-return array<literal-string, literal-string>
	 */
	abstract public static function raw_selects(): array;

	/**
	 * Columns the upsert assigns; override to add non-additive ones.
	 *
	 * @return string[]
	 * @phpstan-return list<literal-string>
	 */
	protected static function assigned_columns(): array {
		return static::COLUMNS;
	}

	/**
	 * `SELECT <expr> AS <alias>, …` for folding raw log rows into a bucket.
	 *
	 * @phpstan-return literal-string
	 */
	public static function raw_select_list(): string {
		$parts = array();
		foreach ( static::raw_selects() as $column => $expr ) {
			$parts[] = $expr . ' AS `' . $column . '`';
		}
		return implode( ', ', $parts );
	}

	/**
	 * Column => `SUM()` expression, for folding one tier into a coarser one. The map form
	 * exists for the same reason {@see self::raw_selects()} is public.
	 *
	 * @return array<string,string>
	 * @phpstan-return array<literal-string, literal-string>
	 */
	public static function sum_selects(): array {
		$selects = array();
		foreach ( static::COLUMNS as $column ) {
			$selects[ $column ] = 'COALESCE(SUM(`' . $column . '`), 0)';
		}
		return $selects;
	}

	/**
	 * `SELECT SUM(`col`) AS `col`, …` for a fold whose rows are read back by name.
	 *
	 * @phpstan-return literal-string
	 */
	public static function sum_select_list(): string {
		$parts = array();
		foreach ( static::sum_selects() as $column => $expr ) {
			$parts[] = $expr . ' AS `' . $column . '`';
		}
		return implode( ', ', $parts );
	}

	/**
	 * Backtick-quoted column list, for the INSERT column clause.
	 *
	 * @phpstan-return literal-string
	 */
	public static function column_list(): string {
		return '`' . implode( '`, `', static::COLUMNS ) . '`';
	}

	/**
	 * `col` = VALUES(`col`) assignments for the upsert.
	 *
	 * @phpstan-return literal-string
	 */
	public static function upsert_assignments(): string {
		$parts = array();
		foreach ( static::assigned_columns() as $column ) {
			$parts[] = '`' . $column . '` = VALUES(`' . $column . '`)';
		}
		return implode( ', ', $parts );
	}

	/** True for a real counter column — the read-side whitelist. */
	public static function is_metric( string $column ): bool {
		return in_array( $column, static::COLUMNS, true );
	}

	/**
	 * Zero-filled counter map — the starting point for PHP-side aggregation.
	 *
	 * @return array<string,int>
	 */
	public static function zeros(): array {
		return array_fill_keys( static::COLUMNS, 0 );
	}

	/**
	 * Coerce a DB row into the counter map, dropping anything that is not one.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,int>
	 */
	public static function from_row( array $row ): array {
		$metrics = array();
		foreach ( static::COLUMNS as $column ) {
			$metrics[ $column ] = (int) ( $row[ $column ] ?? 0 );
		}
		return $metrics;
	}

	/**
	 * Add $b into $a, column by column — used when top-K merges a bucket's tail
	 * into its `__other__` row.
	 *
	 * @param array<string,int> $a
	 * @param array<string,int> $b
	 * @return array<string,int>
	 */
	public static function add( array $a, array $b ): array {
		foreach ( static::COLUMNS as $column ) {
			$a[ $column ] = (int) ( $a[ $column ] ?? 0 ) + (int) ( $b[ $column ] ?? 0 );
		}
		return $a;
	}
}
