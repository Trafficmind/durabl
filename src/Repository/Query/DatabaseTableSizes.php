<?php
namespace Durabl\Plugin\Repository\Query;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * The size of every table of this installation, read from `information_schema` in one
 * statement — the figures behind Tools → Database's Database storage (TM-3009).
 *
 * Bounded to `$wpdb->base_prefix`: a shared database can hold other installations'
 * tables, which are not this site's storage. The bound is a prefix match, so another
 * installation whose prefix merely starts with this one (`wp_` and `wp_staging_`) is
 * counted with it — the schema says nothing that would tell the two apart. Views are left out (`BASE TABLE` only),
 * since they hold no data of their own. Scoped with `DATABASE()` rather than `DB_NAME`,
 * for the reason {@see TableMaintenance::metadata()} gives.
 *
 * `TABLE_ROWS` is the engine's estimate on InnoDB and the lengths come from MySQL 8's
 * statistics cache unless it is bypassed, which {@see TableMaintenance::with_fresh_statistics()}
 * does for this session.
 */
final class DatabaseTableSizes {

	/** {@see self::exact_rows()} on a server that cannot bound a statement counts only this many rows. */
	public const UNBOUNDED_COUNT_MAX_ROWS = 1000000;

	private const BOUND_NONE    = 'none';
	private const BOUND_MYSQL   = 'mysql';
	private const BOUND_MARIADB = 'mariadb';

	/** @var string|null */
	private static $bound;

	/**
	 * Every base table under the installation's prefix, or `null` when the server would
	 * not say: a refused or failing `information_schema` read, or an answer with none of
	 * the tables WordPress itself just queried.
	 *
	 * @return array<int,array{name:string,engine:string,rows:int,data:int,index:int,collation:string,updated:string}>|null
	 */
	public static function read(): ?array {
		return TableMaintenance::with_fresh_statistics(
			static function (): ?array {
				return self::query();
			}
		);
	}

	/**
	 * The statement itself, run inside {@see TableMaintenance::with_fresh_statistics()}.
	 *
	 * @return array<int,array{name:string,engine:string,rows:int,data:int,index:int,collation:string,updated:string}>|null
	 */
	private static function query(): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$query = Sql::prepare(
			'SELECT `TABLE_NAME` AS `name`, `ENGINE` AS `engine`, `TABLE_ROWS` AS `table_rows`,'
			. ' `DATA_LENGTH` AS `data_length`, `INDEX_LENGTH` AS `index_length`,'
			// UPDATE_TIME is in the session's time zone; UNIX_TIMESTAMP() reads it right.
			. ' `TABLE_COLLATION` AS `collation`, UNIX_TIMESTAMP(`UPDATE_TIME`) AS `updated`'
			. ' FROM `information_schema`.`TABLES`'
			. " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = 'BASE TABLE' AND `TABLE_NAME` LIKE %s",
			$wpdb->esc_like( (string) $wpdb->base_prefix ) . '%'
		);

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare() above.
		$rows = $wpdb->get_results( $query, ARRAY_A );

		// An empty answer is a refusal too: the options table this request read exists.
		if ( ! is_array( $rows ) || array() === $rows || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		$tables = array();
		foreach ( $rows as $row ) {
			$name = isset( $row['name'] ) ? (string) $row['name'] : '';
			if ( '' === $name ) {
				continue;
			}

			$tables[] = array(
				'name'      => $name,
				'engine'    => isset( $row['engine'] ) ? trim( (string) $row['engine'] ) : '',
				'rows'      => self::to_count( $row['table_rows'] ?? null ),
				'data'      => self::to_count( $row['data_length'] ?? null ),
				'index'     => self::to_count( $row['index_length'] ?? null ),
				'collation' => isset( $row['collation'] ) ? (string) $row['collation'] : '',
				'updated'   => ! empty( $row['updated'] ) ? gmdate( 'Y-m-d H:i:s', (int) $row['updated'] ) : '',
			);
		}

		return array() === $tables ? null : $tables;
	}

	/**
	 * The exact number of rows in `$table`, or `null` when it is not counted: the count ran
	 * past `$seconds`, failed, or was not started at all.
	 *
	 * `COUNT(*)` walks a whole index on InnoDB and one statement cannot be stopped from
	 * PHP, so the server bounds it: MySQL 5.7.8+ by the `MAX_EXECUTION_TIME` hint, MariaDB
	 * 10.1.1+ by `max_statement_time`. A server with neither runs the count unbounded, so
	 * there a table whose estimate is above {@see self::UNBOUNDED_COUNT_MAX_ROWS} is not
	 * counted.
	 *
	 * @param string $table    Full table name, as {@see self::read()} returned it.
	 * @param float  $seconds  The longest the statement may run.
	 * @param int    $estimate The table's `TABLE_ROWS`.
	 */
	public static function exact_rows( string $table, float $seconds, int $estimate ): ?int {
		global $wpdb;

		$bound = self::statement_bound();
		if ( self::BOUND_NONE === $bound && $estimate > self::UNBOUNDED_COUNT_MAX_ROWS ) {
			return null;
		}

		$milliseconds = max( 1, (int) floor( $seconds * 1000 ) );
		if ( self::BOUND_MYSQL === $bound ) {
			$query = Sql::prepare( 'SELECT /*+ MAX_EXECUTION_TIME(%d) */ COUNT(*) FROM %i', $milliseconds, $table );
		} elseif ( self::BOUND_MARIADB === $bound ) {
			// The limit in seconds, as MariaDB reads it: 2500 ms is `2.500000`. A bare `%F`, never
			// `%.3F`: WordPress 4.7.6 and 4.8.2 escape every `%` not directly followed by `d`, `s`
			// or `F`, so a precision would reach the server as text.
			$query = Sql::prepare( 'SET STATEMENT max_statement_time=%F FOR SELECT COUNT(*) FROM %i', $milliseconds / 1000, $table );
		} else {
			$query = Sql::prepare( 'SELECT COUNT(*) FROM %i', $table );
		}
		if ( null === $query ) {
			return null;
		}

		// A count the server stopped is an expected outcome, not an error to print.
		list( $count, $failed ) = TableMaintenance::suppressed(
			static function () use ( $wpdb, $query ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared by Sql::prepare() above.
				return $wpdb->get_var( $query );
			}
		);

		return ! $failed && is_numeric( $count ) ? max( 0, (int) $count ) : null;
	}

	/** How this server bounds one statement's run time, read once per request. */
	private static function statement_bound(): string {
		global $wpdb;

		if ( null !== self::$bound ) {
			return self::$bound;
		}

		$version = (string) $wpdb->get_var( 'SELECT VERSION()' );
		$number  = 1 === preg_match( '/^(\d+\.\d+\.\d+)/', $version, $match ) ? $match[1] : '0.0.0';

		if ( false !== stripos( $version, 'mariadb' ) ) {
			self::$bound = version_compare( $number, '10.1.1', '>=' ) ? self::BOUND_MARIADB : self::BOUND_NONE;
		} else {
			self::$bound = version_compare( $number, '5.7.8', '>=' ) ? self::BOUND_MYSQL : self::BOUND_NONE;
		}

		return self::$bound;
	}

	/**
	 * A length or row estimate: a string from the driver, `NULL` for a table the server
	 * has no statistics for (read as zero, since the table is still listed).
	 *
	 * @param mixed $value
	 */
	private static function to_count( $value ): int {
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}
}
