<?php
namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Repository\RequestLogsRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * SQL mechanics of physically maintaining `request_logs` — reading the table's
 * storage metadata and running `OPTIMIZE TABLE`. Stateless: every gate, every
 * baseline and the decision to run the DDL at all belong to
 * {@see \Durabl\Plugin\Service\DbMaintenanceService}, so the SQL can be
 * tested against a `$wpdb` double without any of the policy.
 *
 * Why the table needs this at all: retention `DELETE`s free rows across the
 * clustered index faster than inserts refill them, and InnoDB returns those
 * pages to the index's own free list — not to the tablespace — so the `.ibd`
 * file never shrinks while the table is measurably bloated, and `DATA_FREE`
 * under-reports how much is recoverable. `OPTIMIZE TABLE` (an InnoDB
 * `recreate + analyze` in practice) is the only thing that gives the space
 * back, and only with `innodb_file_per_table = 1`.
 *
 * This is **not** a consequence of the key order. The monotonic clustered key
 * (`id` AUTO_INCREMENT, Migration0003) shrank the table (784 → 570 MB per million
 * rows, since sequential inserts fill pages instead of splitting them), but a
 * FIFO cycle measured on both key orders reclaimed pages the same way and left
 * the file the same size. The subsystem is still needed.
 *
 * Expected SQL refusals fail soft as `null`/`ok = false`. A driver `Throwable`
 * after the DDL was submitted is normalized into an attempted failure; one
 * raised before submission reaches `DbMaintenanceService`. Session state is
 * restored in `finally` where readable.
 */
final class TableMaintenance {

	/** Session `lock_wait_timeout` while the final table swap takes its metadata lock. */
	private const LOCK_WAIT_TIMEOUT = 10;

	/** Byte cap on any diagnostic message handed back to the caller. */
	private const MAX_MESSAGE_LENGTH = 200;

	/** The maintained table — prefixed, resolved through the owning repository. */
	public static function table(): string {
		return RequestLogsRepository::table();
	}

	/**
	 * Storage metadata for the table, or `null` when it cannot be trusted:
	 * missing table, denied `information_schema`, or a non-numeric/negative
	 * length. A caller that gets `null` must not run the DDL.
	 *
	 * @return array{engine:string, data_length:int, index_length:int, data_free:int}|null
	 */
	public static function metadata(): ?array {
		return self::with_fresh_statistics(
			static function (): ?array {
				return self::read_metadata();
			}
		);
	}

	/**
	 * Run an `information_schema` read with MySQL 8's table-statistics cache bypassed
	 * for this session, and put the cache back on every exit path. Shared with the
	 * Tools → Database storage overview ({@see DatabaseTableSizes}), whose Refresh must
	 * not answer with figures up to a day old.
	 *
	 * @template T
	 * @param callable(): T $read
	 * @return T
	 */
	public static function with_fresh_statistics( callable $read ) {
		$relaxed = self::relax_stats_cache();

		try {
			return $read();
		} finally {
			// Only when we actually changed it — see restore_stats_cache().
			if ( $relaxed ) {
				self::restore_stats_cache();
			}
		}
	}

	/**
	 * The read itself, run inside {@see self::with_fresh_statistics()}.
	 *
	 * @return array{engine:string, data_length:int, index_length:int, data_free:int}|null
	 */
	private static function read_metadata(): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		// Scoped with DATABASE(), not the DB_NAME constant: the schema that
		// matters is the one this connection actually queries, which a
		// drop-in like HyperDB or an external-DB setup can point elsewhere.
		// It also keeps the helper free of a wp-config constant, so the SQL is
		// testable without one.
		$query = Sql::prepare(
			'SELECT `ENGINE`, `DATA_LENGTH`, `INDEX_LENGTH`, `DATA_FREE`'
			. ' FROM `information_schema`.`TABLES`'
			. ' WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = %s',
			self::table()
		);

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare() above.
		$row = $wpdb->get_row( $query, ARRAY_A );

		if ( ! is_array( $row ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		$engine = isset( $row['ENGINE'] ) ? trim( (string) $row['ENGINE'] ) : '';
		if ( '' === $engine ) {
			return null;
		}

		$data  = self::to_bytes( $row['DATA_LENGTH'] ?? null );
		$index = self::to_bytes( $row['INDEX_LENGTH'] ?? null );
		if ( null === $data || null === $index ) {
			return null;
		}

		return array(
			'engine'       => $engine,
			'data_length'  => $data,
			'index_length' => $index,
			// DATA_FREE is diagnostic only — it reads 0 on a badly bloated
			// InnoDB table, so it must never gate anything.
			'data_free'    => self::to_bytes( $row['DATA_FREE'] ?? null ) ?? 0,
		);
	}

	/**
	 * `@@innodb_file_per_table` as a tri-state: `true`/`false`, or `null` when
	 * the server would not tell us. Without per-table files a rebuild moves
	 * the freed space inside the shared tablespace and gives nothing back to
	 * the filesystem. Callers distinguish `false` (supported but disabled) from
	 * `null` (unavailable, so repeated probes need a backoff).
	 */
	public static function file_per_table_enabled(): ?bool {
		[ $value, $failed ] = self::suppressed(
			static function () {
				global $wpdb;
				return $wpdb->get_var( 'SELECT @@innodb_file_per_table' );
			}
		);

		if ( $failed || null === $value ) {
			return null;
		}

		$normalized = strtolower( trim( (string) $value ) );
		if ( in_array( $normalized, array( '1', 'on', 'yes', 'true' ), true ) ) {
			return true;
		}
		if ( in_array( $normalized, array( '0', 'off', 'no', 'false' ), true ) ) {
			return false;
		}

		return null;
	}

	/**
	 * Exact `COUNT(*)`, or `null` if the query failed. Deliberately exact
	 * rather than `information_schema.TABLE_ROWS`, whose InnoDB estimate can
	 * be off by an order of magnitude — the density gate divides by it. Only
	 * ever called after the cheap engine/size gates have already passed.
	 */
	public static function count_rows(): ?int {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$count = $wpdb->get_var( Sql::prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );

		if ( null === $count || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		$count = (int) $count;

		return $count >= 0 ? $count : null;
	}

	/**
	 * Run `OPTIMIZE TABLE` and normalize the server's diagnostic result set.
	 *
	 * Read with `get_results()`, not `query()`: the server answers with a row
	 * per diagnostic, and InnoDB's is a `Msg_type = note` saying "Table does
	 * not support optimize, doing recreate + analyze instead" — the normal,
	 * successful path, not a failure. Only a `Msg_type = error` row or a
	 * `$wpdb->last_error` means the rebuild did not happen.
	 *
	 * `lock_wait_timeout` is pinned low for this session so the final table swap
	 * cannot sit on a metadata lock indefinitely. It is put back on every path that
	 * read a previous value to put back; when the read itself failed, the pinned
	 * value stands for the rest of the request — see `lock_wait_timeout()`.
	 *
	 * `attempted` is true only after the DDL statement has actually been handed
	 * to the driver. The service uses it to keep `last_attempt_at` honest when a
	 * prerequisite such as the bounded session timeout could not be installed.
	 *
	 * @return array{ok:bool, message:string, attempted:bool}
	 */
	public static function optimize(): array {
		$result = self::with_lock_wait_timeout(
			self::LOCK_WAIT_TIMEOUT,
			static function (): array {
				return self::run_optimize();
			}
		);

		return $result ?? array(
			'ok'        => false,
			'message'   => 'could not set metadata lock timeout',
			'attempted' => false,
		);
	}

	/**
	 * Run `OPTIMIZE TABLE` and read its diagnostic rows; {@see self::optimize()} bounds the wait.
	 *
	 * @return array{ok:bool, message:string, attempted:bool}
	 */
	private static function run_optimize(): array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$attempted = false;

		try {
			$query     = Sql::prepare( 'OPTIMIZE TABLE %i', self::table() );
			$attempted = true;

			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above, before marking the DDL attempted.
			$rows  = $wpdb->get_results( $query, ARRAY_A );
			$error = (string) $wpdb->last_error;

			if ( '' !== $error ) {
				return array(
					'ok'        => false,
					'message'   => self::normalize_message( $error ),
					'attempted' => true,
				);
			}

			if ( ! is_array( $rows ) ) {
				return array(
					'ok'        => false,
					'message'   => 'optimize returned no diagnostic rows',
					'attempted' => true,
				);
			}

			// An empty set and a set that says nothing are the same verdict, and
			// interpret_rows() reaches both — see there.
			$result              = self::interpret_rows( $rows );
			$result['attempted'] = true;

			return $result;
		} catch ( \Throwable $e ) {
			if ( ! $attempted ) {
				throw $e;
			}

			return array(
				'ok'        => false,
				'message'   => self::redact( $e->getMessage() ),
				'attempted' => true,
			);
		}
	}

	/**
	 * Run `$statement` with this session's `lock_wait_timeout` pinned to `$seconds`, and put
	 * the previous value back on every path that could read it.
	 *
	 * A statement that needs the table's exclusive metadata lock (`OPTIMIZE`, `TRUNCATE`)
	 * waits for it, and while it waits every later statement on the table queues behind it —
	 * each request's log insert included. The server default allows that wait for a year on
	 * MySQL and a day on MariaDB. When the bound cannot be set, `$statement` does not run.
	 *
	 * @template T of bool|array
	 * @param callable(): T $statement
	 * @return T|null Null when the bound could not be set and `$statement` did not run.
	 */
	public static function with_lock_wait_timeout( int $seconds, callable $statement ) {
		$previous = self::lock_wait_timeout();
		if ( ! self::set_lock_wait_timeout( $seconds ) ) {
			return null;
		}

		try {
			return $statement();
		} finally {
			if ( null !== $previous ) {
				self::set_lock_wait_timeout( $previous );
			}
		}
	}

	/**
	 * Collapse the `OPTIMIZE` diagnostic rows into a verdict plus one short
	 * message. Table names are dropped on the way out — the caller logs this
	 * and must not leak the schema.
	 *
	 * Success has to be *stated*, never assumed: a set carrying no readable
	 * diagnostic at all — no rows, or rows naming neither a type nor a text —
	 * means the server ran something we cannot vouch for, and that is the same
	 * verdict as an outright error. Reporting it as success would let
	 * `DbMaintenanceService` rebase its density baseline on a rebuild that may
	 * never have happened, turning an already-bloated table into its own
	 * "normal". Hence one check here rather than a second one in the caller that
	 * would have to stay in step with this one.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array{ok:bool, message:string}
	 */
	private static function interpret_rows( array $rows ): array {
		$ok         = true;
		$messages   = array();
		$errors     = array();
		$recognized = 0;

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$type = strtolower( trim( (string) ( $row['Msg_type'] ?? '' ) ) );
			$text = trim( (string) ( $row['Msg_text'] ?? '' ) );

			if ( '' !== $type || '' !== $text ) {
				++$recognized;
			}
			if ( 'error' === $type ) {
				$ok = false;
			}
			if ( '' === $text ) {
				continue;
			}

			$line       = ( '' !== $type ? $type . ': ' : '' ) . $text;
			$messages[] = $line;
			if ( 'error' === $type ) {
				$errors[] = $line;
			}
		}

		if ( 0 === $recognized ) {
			return array(
				'ok'      => false,
				'message' => 'optimize returned no diagnostic rows',
			);
		}

		// On failure keep only the error rows: InnoDB emits its "doing recreate
		// + analyze" note first, and it would otherwise eat the length cap and
		// leave the one line that says what went wrong truncated away.
		return array(
			'ok'      => $ok,
			'message' => self::normalize_message( implode( '; ', $ok ? $messages : $errors ) ),
		);
	}

	/**
	 * MySQL 8 serves `information_schema` table sizes from a statistics cache
	 * up to 24h stale, which would make the density reading meaningless right
	 * after a purge. MariaDB has no such variable and answers ERROR 1193 —
	 * expected, hence the local suppression and the `last_error` reset, so a
	 * later `last_error` check cannot see this attempt.
	 *
	 * @return bool Whether the override was installed, and so needs undoing.
	 */
	private static function relax_stats_cache(): bool {
		[ , $failed ] = self::suppressed(
			static function () {
				global $wpdb;
				return $wpdb->query( 'SET SESSION information_schema_stats_expiry = 0' );
			}
		);

		return ! $failed;
	}

	/**
	 * Put the statistics cache back, so an uncached `information_schema` does not
	 * outlive this read on a connection that survives the request — a persistent
	 * drop-in link, or a pooler that would pin the session over it. `DEFAULT`
	 * restores the global value, which is what the session held before us, and
	 * costs one statement instead of a read plus a write.
	 */
	private static function restore_stats_cache(): void {
		self::suppressed(
			static function () {
				global $wpdb;
				return $wpdb->query( 'SET SESSION information_schema_stats_expiry = DEFAULT' );
			}
		);
	}

	/** Current session `lock_wait_timeout`, or `null` if unreadable (then it is not restored). */
	private static function lock_wait_timeout(): ?int {
		[ $value, $failed ] = self::suppressed(
			static function () {
				global $wpdb;
				return $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
			}
		);

		if ( $failed || null === $value || ! is_numeric( $value ) ) {
			return null;
		}

		$seconds = (int) $value;

		return $seconds > 0 ? $seconds : null;
	}

	/** Set the session `lock_wait_timeout`; false means the DDL must not run. */
	private static function set_lock_wait_timeout( int $seconds ): bool {
		[ $result, $failed ] = self::suppressed(
			static function () use ( $seconds ) {
				global $wpdb;
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
				return $wpdb->query( Sql::prepare( 'SET SESSION lock_wait_timeout = %d', max( 1, $seconds ) ) );
			}
		);

		return ! $failed && false !== $result && null !== $result;
	}

	/**
	 * Run one probe statement with server errors silenced, and put `$wpdb` back
	 * exactly as it was — suppression flag *and* `last_error` — on every path,
	 * including a throw.
	 *
	 * Both halves matter. Leaving suppression on would silence every DB error
	 * for the rest of the request, far outside this class; leaving `last_error`
	 * set would make the next caller's error check see a failure that was
	 * expected here (MariaDB has no `information_schema_stats_expiry` and
	 * answers ERROR 1193 every single time).
	 *
	 * @param callable():mixed $probe
	 * @return array{0:mixed,1:bool} The probe's value, and whether the server reported an error.
	 */
	public static function suppressed( callable $probe ): array {
		global $wpdb;

		$previous       = $wpdb->suppress_errors( true );
		$previous_error = (string) $wpdb->last_error;

		try {
			$wpdb->last_error = '';
			$value            = $probe();

			// Read through a call: `$probe` writes `last_error`, which a read of the property
			// right after the '' written above would not show the analysis.
			$error = self::last_error();

			return array( $value, '' !== $error );
		} finally {
			$wpdb->last_error = $previous_error;
			$wpdb->suppress_errors( $previous );
		}
	}

	/** The error of the last statement `$wpdb` ran, `''` for none. */
	private static function last_error(): string {
		global $wpdb;

		return (string) $wpdb->last_error;
	}

	/**
	 * Metadata lengths arrive as strings, and `NULL` for a table the server
	 * has no statistics for. Anything non-numeric or negative is untrustworthy
	 * rather than zero — the caller must not compute a density from it.
	 *
	 * @param mixed $value
	 */
	private static function to_bytes( $value ): ?int {
		if ( null === $value || ! is_numeric( $value ) ) {
			return null;
		}

		$bytes = (int) $value;

		return $bytes >= 0 ? $bytes : null;
	}

	/**
	 * Driver exceptions can quote a full statement, account and server details.
	 * Callers do not need any of that to act on the failure, so exception text is
	 * deliberately collapsed to one stable machine-safe diagnostic.
	 */
	public static function redact( string $message ): string {
		return '' === trim( $message ) ? '' : 'database operation failed';
	}

	/**
	 * Normalize a server diagnostic or `$wpdb->last_error` before storing it.
	 * A `schema.table` reference collapses to `<table>` with its schema; MySQL's
	 * `database 'x'` and `user 'x'@'host'` forms lose their connection details;
	 * and a quoted filesystem path — InnoDB names the `.ibd` and its temporary
	 * copy when a rebuild fails on rename or on disk space — becomes `<path>`,
	 * since the datadir layout is nothing a caller acts on and this text reaches
	 * both the log file and, with consent, log shipping.
	 */
	private static function normalize_message( string $message ): string {
		$message = (string) preg_replace( '/\s+/', ' ', trim( $message ) );
		if ( '' === $message ) {
			return '';
		}

		$table   = preg_quote( self::table(), '/' );
		$message = (string) preg_replace( '/[A-Za-z0-9_$]+\.' . $table . '/', '<table>', $message );
		$message = str_replace( self::table(), '<table>', $message );
		$message = (string) preg_replace( "/(database\s+)'[^']*'/i", "$1'<db>'", $message );
		$message = (string) preg_replace( "/(user\s+)'[^']*'@'[^']*'/i", "$1'<db-user>'@'<db-host>'", $message );
		// After the two rules above, so neither loses its subject to this one: a
		// database name and a `user@host` never contain a slash.
		$message = (string) preg_replace( "#'[^']*/[^']*'#", "'<path>'", $message );

		return self::truncate_bytes( $message, self::MAX_MESSAGE_LENGTH );
	}

	/**
	 * Byte-cap a string without splitting a multibyte character — a half UTF-8
	 * sequence would be stored in the option and JSON-encoded into the log.
	 * Mirrors `LogSanitizer::truncate_bytes()`, the same trade-off in the same
	 * situation.
	 */
	private static function truncate_bytes( string $value, int $max_bytes ): string {
		if ( strlen( $value ) <= $max_bytes ) {
			return $value;
		}

		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $value, 0, $max_bytes );
		}

		return (string) substr( $value, 0, $max_bytes );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
