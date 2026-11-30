<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

// Exception messages here are plain text for the JSON answer and the log, never HTML output.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * Writes one database backup, a bounded step at a time (TM-3009). Rows are read by a
 * query loop over `$wpdb`'s connection ({@see TableSource}) that resumes from a key
 * cursor. No external dump client is started: wordpress.org forbids `proc_open()`.
 *
 * **A step can die anywhere and the file stays whole.** Each step opens the unfinished
 * file (`<id>.sql[.gz].part`), first cutting it back to the size the last checkpoint
 * recorded — so whatever a killed step half-wrote is gone — then appends, closes every
 * `INSERT` it opened and closes the file before its checkpoint records the new size. A
 * compressed file gets one gzip member per step; consecutive members are one valid
 * `.gz`. Only the finished file is renamed to its final name.
 *
 * **Batches shrink when a step dies.** A batch is read whole into memory, so it starts at
 * what fits in about 1 MB by the table's average row length (at most 10,000 rows, and
 * 1,000 for a table whose statistics give no average yet); every step that died without
 * recording progress lowers the ceiling (1,000, 100, 10, 1) below the batch of the
 * table its checkpoint was on, for the rest of the backup, and a single row larger than
 * any budget is still written, so the backup always moves.
 *
 * **No snapshot.** One transaction cannot span steps, and no backup tool of this kind
 * takes one. Each table's rows are counted when its copy starts and again when it ends;
 * a count that disagrees with the rows written is reported in the backup's log as a
 * table that changed while it was copied.
 */
final class DumpRunner {

	/** Ceilings of one batch, lowered by each step that died without progress. */
	private const BATCH_STEPS = array( 10000, 1000, 100, 10, 1 );

	/** The zone every value is read and written in. */
	private const TIME_ZONE = '+00:00';

	/** About how many bytes one batch may read. */
	private const BATCH_BYTES = 1048576;

	/** The tables written first: what a partial restore most needs. */
	private const FIRST_TABLES = array( 'options', 'sitemeta', 'users', 'usermeta' );

	/** @var BackupStore */
	private $store;

	public function __construct( BackupStore $store ) {
		$this->store = $store;
	}

	/**
	 * A fresh backup's state.
	 *
	 * @param array<int,array{name:string,rows:int,data:int,index:int}> $tables     What to back up, with their sizes.
	 * @param string[]                                                 $skip_data  Tables written as structure only.
	 * @return array<string,mixed>
	 */
	public static function start( string $id, array $tables, bool $compress, array $skip_data ): array {
		global $wpdb;

		$skip  = array_flip( $skip_data );
		$first = array();
		foreach ( self::FIRST_TABLES as $suffix ) {
			$first[ $wpdb->base_prefix . $suffix ] = count( $first );
		}
		usort(
			$tables,
			static function ( array $a, array $b ) use ( $first ): int {
				$ra = $first[ $a['name'] ] ?? PHP_INT_MAX;
				$rb = $first[ $b['name'] ] ?? PHP_INT_MAX;

				return 0 !== ( $ra <=> $rb ) ? $ra <=> $rb : strcmp( $a['name'], $b['name'] );
			}
		);

		$list = array();
		foreach ( $tables as $table ) {
			$rows   = max( 0, (int) $table['rows'] );
			$data   = max( 0, (int) $table['data'] );
			$list[] = array(
				'name'     => (string) $table['name'],
				'skip'     => isset( $skip[ $table['name'] ] ),
				'estimate' => max( 1, $data + (int) $table['index'] ),
				'expected' => $rows,
				'avg'      => $rows > 0 ? (int) ceil( $data / $rows ) : 0,
			);
		}

		return array(
			'id'        => $id,
			'file'      => $id . ( $compress ? '.sql.gz' : '.sql' ),
			'compress'  => $compress,
			'tables'    => $list,
			'index'     => 0,
			'table'     => null,
			'size'      => 0,
			'raw'       => 0,
			'header'    => false,
			'written'   => false,
			'members'   => array(),
			'batch_cap' => self::BATCH_STEPS[0],
			'done'      => array(),
			'warnings'  => array(),
			'result'    => null,
		);
	}

	/**
	 * Lower the batch ceiling after a step that died without recording progress.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function shrink( array &$state ): void {
		// Below the batch of the checkpoint's table, which its average may already hold
		// under the cap; below the cap when that batch is one row, since the step may have
		// died on a later table.
		$table = $state['tables'][ $state['index'] ] ?? null;
		$sizes = array( (int) $state['batch_cap'] );
		if ( is_array( $table ) ) {
			array_unshift( $sizes, self::batch_limit( $table, $state ) );
		}
		foreach ( $sizes as $size ) {
			foreach ( self::BATCH_STEPS as $ceiling ) {
				if ( $ceiling < $size ) {
					$state['batch_cap'] = $ceiling;
					return;
				}
			}
		}
	}

	/**
	 * How far the backup is, 0–1, by the size of the tables written.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function progress( array $state ): float {
		$total = 0;
		$done  = 0;
		foreach ( $state['tables'] as $i => $table ) {
			$total += $table['estimate'];
			if ( $i < $state['index'] ) {
				$done += $table['estimate'];
			} elseif ( $i === $state['index'] && is_array( $state['table'] ) && $table['expected'] > 0 ) {
				$done += (int) ( $table['estimate'] * min( 1, $state['table']['rows'] / $table['expected'] ) );
			}
		}

		return $total > 0 ? min( 1.0, $done / $total ) : 0.0;
	}

	/**
	 * Write until `$deadline`, then leave the file closed and the state checkpointed.
	 *
	 * @param array<string,mixed> $state
	 * @return bool Whether the backup is finished (`$state['result']` then holds it).
	 * @throws OperationFailure When the file or the database fails.
	 */
	public function advance( array &$state, float $deadline ): bool {
		global $wpdb;

		// The file is whole and checkpointed: naming and hashing it is a step of its own, so
		// a step that dies doing it is simply run again.
		if ( ! empty( $state['written'] ) ) {
			$this->finish( $state );

			return true;
		}

		$session = $this->pin_time_zone();
		try {
			$out = new DumpOutput( $this->store->path( $state['file'] . '.part' ), $state['compress'], (int) $state['size'] );
			// Where this step's gzip member starts: a restore seeks straight to it.
			if ( (bool) $state['compress'] ) {
				$state['members'][] = array( (int) $state['size'], (int) $state['raw'] );
			}
			try {
				if ( ! (bool) $state['header'] ) {
					$out->write( SqlDumpFormat::header( $this->header_meta() ) );
					$state['header'] = true;
				}

				$tables = count( $state['tables'] );
				while ( $state['index'] < $tables ) {
					if ( microtime( true ) >= $deadline ) {
						break;
					}
					$this->write_table( $state, $out, $deadline );
				}

				if ( $state['index'] >= $tables ) {
					$out->write( SqlDumpFormat::footer() );
					$state['written'] = true;
				}
			} finally {
				$state['raw'] += $out->raw();
				$state['size'] = $out->close();
			}
		} finally {
			if ( null !== $session ) {
				$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $session ) );
			}
		}

		return false;
	}

	/**
	 * Drop the unfinished file of a backup that will not be completed.
	 *
	 * @param array<string,mixed> $state
	 */
	public function abandon( array $state ): void {
		$part = $this->store->path( $state['file'] . '.part' );
		if ( is_file( $part ) ) {
			@unlink( $part );
		}
		// Named already but never recorded: a file no manifest lists is nobody's.
		$final = $this->store->path( $state['file'] );
		if ( is_file( $final ) && null === $this->store->find( (string) $state['id'] ) ) {
			@unlink( $final );
		}
	}

	/**
	 * Copy the current table until it ends or the deadline passes.
	 *
	 * @param array<string,mixed> $state
	 */
	private function write_table( array &$state, DumpOutput $out, float $deadline ): void {
		$table = $state['tables'][ $state['index'] ];

		if ( null === $state['table'] ) {
			$layout = TableSource::layout( $table['name'] );
			$create = TableSource::create_statement( $table['name'] );
			if ( null === $layout || null === $create ) {
				throw new OperationFailure(
					/* translators: %s: database table name. */
					sprintf( __( 'Table %s could not be read', 'durabl' ), $table['name'] ),
					(string) $GLOBALS['wpdb']->last_error
				);
			}

			$out->write( SqlDumpFormat::table_head( $table['name'], $create, $table['skip'] ) );
			$state['table'] = array(
				'layout' => $layout,
				'cursor' => null,
				'offset' => 0,
				'rows'   => 0,
				'before' => (bool) $table['skip'] ? null : TableSource::count( $table['name'] ),
			);
		}

		if ( (bool) $table['skip'] ) {
			$this->end_table( $state, null );
			return;
		}

		$head  = SqlDumpFormat::insert_head( $table['name'], $state['table']['layout']['columns'] );
		$open  = 0;
		$ended = $this->copy_by_query( $state, $out, $head, $open, $deadline );
		if ( $open > 0 ) {
			$out->write( ";\n" );
		}

		if ( $ended ) {
			$this->end_table( $state, TableSource::count( $table['name'] ) );
		}
	}

	/**
	 * Copy the current table's rows with the query loop until it ends or the deadline passes.
	 *
	 * @param array<string,mixed> $state
	 * @param int                 $open Bytes of the open `INSERT`, 0 when none.
	 * @return bool Whether the table ended.
	 */
	private function copy_by_query( array &$state, DumpOutput $out, string $head, int &$open, float $deadline ): bool {
		$table   = $state['tables'][ $state['index'] ];
		$current = &$state['table'];
		$layout  = $current['layout'];
		$columns = count( $layout['columns'] );
		$keys    = count( $layout['key'] );
		$limit   = self::batch_limit( $table, $state );

		$kinds = $layout['kinds'];
		$each  = function ( array $row ) use ( $out, $head, $kinds, &$open ): void {
			$this->put_row( $out, $head, SqlDumpFormat::row( $row, $kinds ), $open );
		};
		while ( microtime( true ) < $deadline ) {
			$read = TableSource::batch( $table['name'], $layout, $current['cursor'], $current['offset'], $limit, $each );
			if ( null === $read ) {
				throw new OperationFailure(
					/* translators: %s: database table name. */
					sprintf( __( 'Table %s could not be read', 'durabl' ), $table['name'] ),
					(string) $GLOBALS['wpdb']->last_error
				);
			}

			if ( null !== $read['last'] ) {
				$current['rows']   += $read['rows'];
				$current['offset'] += $read['rows'];
				if ( $keys > 0 ) {
					$cursor = TableSource::cursor_of( $read['last'], $columns, $keys );
					// A cursor that does not move would read the same rows for ever.
					if ( count( $cursor ) !== $keys || $cursor === $current['cursor'] ) {
						throw new OperationFailure(
							/* translators: %s: database table name. */
							sprintf( __( 'Table %s could not be read in key order', 'durabl' ), $table['name'] )
						);
					}
					$current['cursor'] = $cursor;
				}
			}
			if ( $read['rows'] < $limit ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Rows one batch of `$table` reads: what fits in {@see self::BATCH_BYTES} by its
	 * average row length, within the ceiling.
	 *
	 * @param array<string,mixed> $table
	 * @param array<string,mixed> $state
	 */
	private static function batch_limit( array $table, array $state ): int {
		$limit = (int) $table['avg'] > 0 ? (int) floor( self::BATCH_BYTES / (int) $table['avg'] ) : self::BATCH_STEPS[1];

		return max( 1, min( (int) $state['batch_cap'], $limit ) );
	}

	/**
	 * Append one row, opening an `INSERT` when none is open and closing it once it holds
	 * {@see SqlDumpFormat::BYTES_PER_INSERT}.
	 *
	 * @param int $open Bytes of the open `INSERT`, 0 when none.
	 */
	private function put_row( DumpOutput $out, string $head, string $row, int &$open ): void {
		$out->write( 0 === $open ? $head . $row : ",\n" . $row );
		$open += strlen( $row ) + 2;
		if ( $open >= SqlDumpFormat::BYTES_PER_INSERT ) {
			$out->write( ";\n" );
			$open = 0;
		}
	}

	/**
	 * Record a finished table and move to the next.
	 *
	 * @param array<string,mixed> $state
	 */
	private function end_table( array &$state, ?int $after ): void {
		$table   = $state['tables'][ $state['index'] ];
		$current = $state['table'];
		$rows    = (int) $current['rows'];
		$before  = $current['before'];
		$changed = ! (bool) $table['skip'] && ( $before !== $rows || $after !== $rows );

		$state['done'][] = array(
			'name'    => $table['name'],
			'rows'    => $rows,
			'skipped' => $table['skip'],
			'keyless' => array() === $current['layout']['key'],
			'changed' => $changed,
		);
		if ( $changed ) {
			$state['warnings'][] = array(
				'code'  => 'table_changed',
				'table' => $table['name'],
			);
		}

		$state['table'] = null;
		++$state['index'];
	}

	/**
	 * Name the finished file and describe it.
	 *
	 * @param array<string,mixed> $state
	 * @throws OperationFailure When the file cannot be renamed.
	 */
	private function finish( array &$state ): void {
		$part  = $this->store->path( $state['file'] . '.part' );
		$final = $this->store->path( $state['file'] );
		// Renamed already by a step that died hashing it: the rename is the commit.
		if ( ( is_file( $part ) || ! is_file( $final ) ) && ! @rename( $part, $final ) ) {
			throw new OperationFailure( __( 'The backup file could not be saved', 'durabl' ), '', OperationFailure::CODE_WRITE_FAILED );
		}

		clearstatcache( true, $final );
		/** @var list<array{name: string, rows: int, skipped: bool, keyless: bool, changed: bool}> $done The rows end_table() appended. */
		$done            = $state['done'];
		$state['result'] = array(
			'file'     => $state['file'],
			'bytes'    => (int) filesize( $final ),
			'raw'      => (int) $state['raw'],
			'sha256'   => (string) hash_file( 'sha256', $final ),
			'members'  => (bool) $state['compress'] ? $state['members'] : array(),
			'tables'   => array_map(
				static function ( array $table ): array {
					return array(
						'name' => $table['name'],
						'rows' => $table['rows'],
					);
				},
				$done
			),
			'skipped'  => array_values(
				array_map(
					static function ( array $table ): string {
						return $table['name'];
					},
					array_filter(
						$done,
						static function ( array $table ): bool {
							return $table['skipped'];
						}
					)
				)
			),
			'keyless'  => array_values(
				array_map(
					static function ( array $table ): string {
						return $table['name'];
					},
					array_filter(
						$done,
						static function ( array $table ): bool {
							return $table['keyless'] && ! $table['skipped'];
						}
					)
				)
			),
			'warnings' => $state['warnings'],
		);
	}

	/**
	 * Read every step in UTC, as mysqldump does: `TIMESTAMP` values are then written in the
	 * zone the header declares on any server, `SYSTEM` or a named zone meaning nothing on
	 * another one.
	 *
	 * @return string|null The session's own zone, to put back; null when it was UTC already.
	 */
	private function pin_time_zone(): ?string {
		global $wpdb;

		$current = (string) $wpdb->get_var( 'SELECT @@session.time_zone' );
		if ( self::TIME_ZONE === $current ) {
			return null;
		}

		$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', self::TIME_ZONE ) );

		return '' !== $current ? $current : 'SYSTEM';
	}

	/**
	 * What the header records.
	 *
	 * @return array{prefix:string,site:string,home:string,created_at:string,plugin:string,core:string,database:string,sql_mode:string,charset:string,time_zone:string}
	 */
	private function header_meta(): array {
		global $wpdb;

		return array(
			'prefix'     => (string) $wpdb->base_prefix,
			'site'       => is_multisite() ? network_site_url() : site_url(),
			'home'       => is_multisite() ? network_home_url() : home_url(),
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'plugin'     => defined( 'DURABL_PLUGIN_VERSION' ) ? DURABL_PLUGIN_VERSION : '',
			'core'       => (string) get_bloginfo( 'version' ),
			'database'   => (string) $wpdb->get_var( 'SELECT VERSION()' ),
			'sql_mode'   => (string) $wpdb->get_var( 'SELECT @@SESSION.sql_mode' ),
			'charset'    => '' !== $wpdb->charset ? $wpdb->charset : 'utf8mb4',
			'time_zone'  => self::TIME_ZONE,
		);
	}
}
