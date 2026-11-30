<?php

namespace Durabl\Plugin\Tools\Database;

use Durabl\Plugin\Tools\Filesystem\Stream;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

// Exception messages here are plain text for the JSON answer and the log, never HTML output.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * Runs Find and replace, a bounded step at a time (Tools → Database, TM-3009): the
 * preview, the replacement and its Undo.
 *
 * **Rows are walked by key**, `WHERE key > last ORDER BY key LIMIT <Rows per batch>`
 * ({@see TableSource::after()}), never by `OFFSET`. Outside regex mode a `LIKE` on the
 * chosen columns picks the candidate rows in SQL — a superset under any collation, the
 * exact decision being {@see ReplacePattern}'s in PHP; a regular expression has no SQL
 * counterpart, so its tables are read whole. A table with no key to walk by is reported
 * and left alone: a row that cannot be addressed must not be updated by position.
 *
 * **A replacement writes cell by cell, and only over what it read**:
 * `UPDATE … SET col = <new> WHERE <key> AND col = <old>`, the comparison in the column's
 * binary collation, so a cell somebody changed meanwhile — even only in case — is skipped
 * and reported instead of overwritten. Before a batch's updates run, every change it is
 * about to make is appended to the replacement's journal as one gzip frame
 * ({@see ReplaceStore::FRAME_HEAD}); a step that dies after that leaves frames past the
 * checkpoint, which the next step reads back — those cells count as changed and are not
 * replaced a second time, in whichever table of the walk they are — and a frame cut off
 * mid-write is cut away with the updates it never reached. A batch is a key range of Rows
 * per batch rows, found on the key alone before the candidate read, so a large table with
 * few matches is still walked in bounded statements.
 *
 * **Undo replays the journal**, `SET col = <old> WHERE <key> AND col = <new>`: a cell
 * changed again since is left as it is and reported, and rows added since are never
 * named in the journal at all. A step that dies mid-frame repeats it; a cell it already
 * reverted then reads as already back to its old value.
 *
 * The step itself, the lock and the checkpoint are {@see \Durabl\Plugin\Service\DatabaseOperationsService}'s.
 */
final class ReplaceRunner {

	public const MODE_PREVIEW = 'preview';
	public const MODE_APPLY   = 'apply';
	public const MODE_UNDO    = 'undo';

	/** Matches the preview shows before "Show all matches". */
	public const SHOWN = 5;

	/** Skipped cells kept as examples; the rest are counted. */
	public const SAMPLE = 100;

	/** Smallest batch a step that died lowers it to. */
	private const MIN_BATCH = 10;

	/** Longest value, in bytes, each text type takes; `char`/`varchar` count characters instead. */
	private const TYPE_BYTES = array(
		'tinytext'   => 255,
		'text'       => 65535,
		'mediumtext' => 16777215,
	);

	/** Why a cell was left alone, besides {@see ReplacePattern} and {@see SerializedText}'s reasons. */
	public const CHANGED_MEANWHILE = 'changed_meanwhile';
	public const TOO_LONG          = 'too_long';
	public const WRITE_FAILED      = 'write_failed';

	/** @var ReplaceStore */
	private $replaces;

	public function __construct( ReplaceStore $replaces ) {
		$this->replaces = $replaces;
	}

	/**
	 * A fresh preview's state.
	 *
	 * @param array<string,mixed>            $params  {@see ReplacePattern::compile()}'s input.
	 * @param array<string,mixed>            $form    The form as the screen sent it, handed back with the result.
	 * @param array<int,array<string,mixed>> $plan    The tables to walk, {@see \Durabl\Plugin\Service\DatabaseReplaceService}'s plan.
	 * @param string[]                       $keyless Chosen tables left out for having no key.
	 * @return array<string,mixed>
	 */
	public static function start_preview( array $params, array $form, array $plan, array $keyless, int $batch ): array {
		return array_merge(
			self::walk_state( self::MODE_PREVIEW, $params, $plan, $keyless, $batch ),
			array(
				'echo'    => $form,
				'preview' => ReplaceStore::new_preview_id(),
				'size'    => 0,
				'lines'   => 0,
				'first'   => array(),
			)
		);
	}

	/**
	 * A fresh replacement's state.
	 *
	 * @param array<string,mixed>            $params
	 * @param array<int,array<string,mixed>> $plan
	 * @param string[]                       $keyless
	 * @return array<string,mixed>
	 */
	public static function start_apply( string $entry, array $params, array $plan, array $keyless, int $batch ): array {
		return array_merge(
			self::walk_state( self::MODE_APPLY, $params, $plan, $keyless, $batch ),
			array(
				'entry'     => $entry,
				'journal'   => 0,
				'recovered' => array(),
			)
		);
	}

	/**
	 * A fresh Undo's state.
	 *
	 * @param array<string,mixed> $entry The Change history entry.
	 * @return array<string,mixed>
	 */
	public static function start_undo( array $entry, int $journal_bytes ): array {
		return array(
			'mode'      => self::MODE_UNDO,
			'entry'     => (string) $entry['id'],
			'layouts'   => (array) ( $entry['layouts'] ?? array() ),
			'offset'    => 0,
			'line'      => 0,
			'bytes'     => $journal_bytes,
			'reverted'  => 0,
			'unchanged' => 0,
			'skipped'   => self::no_skips(),
		);
	}

	/**
	 * Lower the batch after a step that died without saving: its rows did not fit.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function shrink( array &$state ): void {
		if ( isset( $state['batch'] ) ) {
			$state['batch'] = max( self::MIN_BATCH, intdiv( (int) $state['batch'], 4 ) );
		}
	}

	/**
	 * How far the work is, 0–1.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function progress( array $state ): float {
		if ( self::MODE_UNDO === $state['mode'] ) {
			return (int) $state['bytes'] > 0 ? min( 1.0, (int) $state['offset'] / (int) $state['bytes'] ) : 0.0;
		}

		$total = 0;
		$done  = 0;
		foreach ( $state['plan'] as $i => $entry ) {
			$rows   = max( 1, (int) $entry['rows'] );
			$total += $rows;
			if ( $i < $state['index'] ) {
				$done += $rows;
			} elseif ( $i === $state['index'] ) {
				$done += min( $rows, (int) $state['scanned'] );
			}
		}

		return $total > 0 ? min( 1.0, $done / $total ) : 1.0;
	}

	/**
	 * Work until `$deadline`.
	 *
	 * @param array<string,mixed> $state
	 * @return bool Whether the work is finished.
	 * @throws OperationFailure When a table cannot be read or a file cannot be written.
	 */
	public function advance( array &$state, float $deadline ): bool {
		if ( self::MODE_UNDO === $state['mode'] ) {
			return $this->undo( $state, $deadline );
		}

		try {
			$pattern = ReplacePattern::compile( $state['params'] );
		} catch ( \InvalidArgumentException $e ) {
			throw new OperationFailure( $e->getMessage() );
		}

		$files = self::MODE_PREVIEW === $state['mode'] ? $this->open_preview( $state ) : $this->open_journal( $state );
		try {
			$tables = count( $state['plan'] );
			while ( $state['index'] < $tables && microtime( true ) < $deadline ) {
				$this->batch( $state, $pattern, $files );
			}
		} finally {
			foreach ( $files as $handle ) {
				fclose( $handle );
			}
		}

		return $state['index'] >= count( $state['plan'] );
	}

	/**
	 * Drop what a preview that will not finish wrote.
	 *
	 * @param array<string,mixed> $state
	 */
	public function abandon( array $state ): void {
		if ( self::MODE_PREVIEW === $state['mode'] ) {
			$this->replaces->drop_preview_files( (string) $state['preview'] );
		}
	}

	/**
	 * A finished preview as the screen and the replacement read it.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	public static function preview_summary( array $state ): array {
		$tables = array();
		foreach ( $state['totals'] as $name => $total ) {
			if ( $total['cells'] > 0 ) {
				$tables[] = array(
					'name'    => (string) $name,
					'matches' => (int) $total['cells'],
				);
			}
		}
		usort(
			$tables,
			static function ( array $a, array $b ): int {
				return 0 !== ( $b['matches'] <=> $a['matches'] ) ? $b['matches'] <=> $a['matches'] : strcmp( $a['name'], $b['name'] );
			}
		);

		$names = array_column( $tables, 'name' );
		/** @var list<array<string,mixed>> $plan The walk's plan (walk_state()). */
		$plan = $state['plan'];

		return array(
			'id'         => (string) $state['preview'],
			'params'     => $state['echo'],
			'internal'   => $state['params'],
			'created_at' => gmdate( 'Y-m-d H:i:s' ),
			'total'      => (int) $state['lines'],
			'tables'     => $tables,
			'matches'    => $state['first'],
			'skipped'    => $state['skipped'],
			'keyless'    => $state['keyless'],
			'batch'      => (int) $state['batch'],
			// Only the tables holding a match are walked again, and backed up first.
			'plan'       => array_values(
				array_filter(
					$plan,
					static function ( array $entry ) use ( $names ): bool {
						return in_array( $entry['table'], $names, true );
					}
				)
			),
		);
	}

	/**
	 * The state both walks share.
	 *
	 * @param array<string,mixed>            $params
	 * @param array<int,array<string,mixed>> $plan
	 * @param string[]                       $keyless
	 * @return array<string,mixed>
	 */
	private static function walk_state( string $mode, array $params, array $plan, array $keyless, int $batch ): array {
		$totals = array();
		foreach ( $plan as $entry ) {
			$totals[ (string) $entry['table'] ] = array(
				'scanned' => 0,
				'cells'   => 0,
				'rows'    => 0,
			);
		}

		return array(
			'mode'    => $mode,
			'params'  => $params,
			'plan'    => array_values( $plan ),
			'keyless' => array_values( $keyless ),
			'batch'   => max( 1, $batch ),
			'index'   => 0,
			'cursor'  => null,
			'scanned' => 0,
			'totals'  => $totals,
			'skipped' => self::no_skips(),
		);
	}

	/**
	 * One batch of the current table: read, decide, and record the matches or write the
	 * changes; the next table once this one ends.
	 *
	 * @param array<string,mixed>     $state
	 * @param array<string,resource> $files
	 * @throws OperationFailure
	 */
	private function batch( array &$state, ReplacePattern $pattern, array $files ): void {
		$entry = $state['plan'][ $state['index'] ];
		$table = (string) $entry['table'];
		$keys  = count( $entry['key'] );
		$limit = max( 1, (int) $state['batch'] );

		$range = self::range( $entry, $state['cursor'], $limit );
		$rows  = null !== $range ? self::select( $entry, $state['cursor'], $range['end'], $state['params'] ) : null;
		if ( null === $rows ) {
			throw new OperationFailure(
				/* translators: %s: database table name. */
				sprintf( __( 'Table %s could not be read', 'durabl' ), $table ),
				(string) $GLOBALS['wpdb']->last_error
			);
		}

		$changes = array();
		$changed = array();
		foreach ( $rows as $row ) {
			$key   = array_map( 'strval', array_slice( $row, 0, $keys ) );
			$label = implode( ' · ', $key );
			foreach ( $entry['columns'] as $i => $column ) {
				$value = $row[ $keys + $i ];
				if ( null === $value ) {
					continue;
				}
				$value = (string) $value;
				$name  = (string) $column['name'];

				// Changed by a step that died after writing its frame: counted, not replaced again.
				$identity = self::identity( $table, $key, $name );
				if ( self::MODE_APPLY === $state['mode'] && isset( $state['recovered'][ $identity ] ) && md5( $value ) === $state['recovered'][ $identity ] ) {
					++$state['totals'][ $table ]['cells'];
					$changed[ $label ] = true;
					continue;
				}

				$result = $pattern->apply( $value );
				if ( ! is_array( $result ) ) {
					self::skip( $state, $table, $label, $name, $result );
					continue;
				}
				// A match that rewrites to the same bytes changes nothing (a case-only change of
				// text already in that case).
				if ( 0 === $result['count'] || $result['value'] === $value ) {
					continue;
				}

				if ( self::MODE_PREVIEW === $state['mode'] ) {
					$this->record_match( $state, $files, $table, $name, $label, $value, $result );
					$changed[ $label ] = true;
					continue;
				}

				if ( self::too_long( $result['value'], $column ) ) {
					self::skip( $state, $table, $label, $name, self::TOO_LONG );
					continue;
				}
				$changes[] = array(
					't' => $table,
					'k' => $key,
					'c' => $name,
					'l' => $label,
					'o' => $value,
					'n' => $result['value'],
				);
			}
		}

		if ( array() !== $changes ) {
			$this->write_frame( $state, $files['journal'], $changes );
			foreach ( $changes as $change ) {
				$outcome = self::update( $entry, $change['k'], $change['c'], $change['n'], $change['o'] );
				if ( 1 === $outcome ) {
					++$state['totals'][ $table ]['cells'];
					$changed[ $change['l'] ] = true;
				} else {
					self::skip( $state, $table, $change['l'], $change['c'], 0 === $outcome ? self::CHANGED_MEANWHILE : self::WRITE_FAILED );
				}
			}
		}

		$state['totals'][ $table ]['scanned'] += $range['rows'];
		$state['totals'][ $table ]['rows']    += count( $changed );
		$state['scanned']                     += $range['rows'];

		if ( null === $range['end'] ) {
			++$state['index'];
			$state['cursor']  = null;
			$state['scanned'] = 0;
			return;
		}
		// A cursor that does not move would read the same rows for ever.
		if ( $range['end'] === $state['cursor'] ) {
			throw new OperationFailure(
				/* translators: %s: database table name. */
				sprintf( __( 'Table %s could not be read in key order', 'durabl' ), $table )
			);
		}
		$state['cursor'] = $range['end'];
	}

	/**
	 * Where the batch after `$cursor` ends: the key of its `$limit`-th row, found on the key
	 * alone, so the candidate read below is bounded by rows walked rather than rows matched —
	 * a `LIMIT` on matches would scan a large table with few of them in one statement no
	 * step budget can interrupt.
	 *
	 * @param array<string,mixed> $entry
	 * @param string[]|null       $cursor
	 * @return array{end:string[]|null,rows:int}|null The last key of the batch (null when the
	 *         table ends inside it) and how many rows it holds; null on a failed read.
	 */
	private static function range( array $entry, ?array $cursor, int $limit ): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$select = array();
		foreach ( $entry['key'] as $i => $column ) {
			$quoted   = SqlDumpFormat::identifier( $column );
			$select[] = ( SqlDumpFormat::KIND_HEX === $entry['key_kinds'][ $i ] ? 'HEX(' . $quoted . ')' : $quoted ) . ' AS `k' . $i . '`';
		}
		$from  = ' FROM ' . SqlDumpFormat::identifier( (string) $entry['table'] )
			. ( null !== $cursor ? ' WHERE ' . TableSource::after( $entry['key'], $entry['key_kinds'], $cursor ) : '' );
		$order = ' ORDER BY ' . implode( ',', array_map( array( SqlDumpFormat::class, 'identifier' ), $entry['key'] ) );

		$wpdb->last_error = '';
		$end              = $wpdb->get_row( 'SELECT ' . implode( ',', $select ) . $from . $order . $wpdb->prepare( ' LIMIT 1 OFFSET %d', max( 1, $limit ) - 1 ), ARRAY_N );
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		if ( is_array( $end ) ) {
			return array(
				'end'  => array_map( 'strval', $end ),
				'rows' => max( 1, $limit ),
			);
		}

		$rows = $wpdb->get_var( 'SELECT COUNT(*)' . $from );
		if ( null === $rows || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		return array(
			'end'  => null,
			'rows' => (int) $rows,
		);
	}

	/**
	 * The candidate rows of one batch, after `$cursor` up to and including `$end`: the key,
	 * then the chosen columns.
	 *
	 * @param array<string,mixed>  $entry
	 * @param string[]|null        $cursor
	 * @param string[]|null        $end    The batch's last key; null for the rest of the table.
	 * @param array<string,mixed>  $params
	 * @return array<int,array<int,string|null>>|null Null on a failed read.
	 */
	private static function select( array $entry, ?array $cursor, ?array $end, array $params ): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$select = array();
		foreach ( $entry['key'] as $i => $column ) {
			$quoted   = SqlDumpFormat::identifier( $column );
			$select[] = ( SqlDumpFormat::KIND_HEX === $entry['key_kinds'][ $i ] ? 'HEX(' . $quoted . ')' : $quoted ) . ' AS `k' . $i . '`';
		}
		foreach ( $entry['columns'] as $i => $column ) {
			$select[] = SqlDumpFormat::identifier( (string) $column['name'] ) . ' AS `c' . $i . '`';
		}

		$where = array();
		if ( null !== $cursor ) {
			$where[] = TableSource::after( $entry['key'], $entry['key_kinds'], $cursor );
		}
		if ( null !== $end ) {
			$where[] = 'NOT ' . TableSource::after( $entry['key'], $entry['key_kinds'], $end );
		}
		if ( ! empty( $entry['filter']['own'] ) ) {
			$where[] = SqlDumpFormat::identifier( (string) $entry['filter']['column'] ) . ' NOT LIKE ' . $wpdb->prepare( '%s', $wpdb->esc_like( DURABL_PREFIX ) . '%' );
		}
		if ( is_array( $entry['filter'] ?? null ) && array() !== $entry['filter']['values'] ) {
			$values  = array_map(
				static function ( string $value ) use ( $wpdb ): string {
					return (string) $wpdb->prepare( '%s', $value );
				},
				array_map( 'strval', $entry['filter']['values'] )
			);
			$where[] = SqlDumpFormat::identifier( (string) $entry['filter']['column'] ) . ( 'in' === $entry['filter']['op'] ? ' IN (' : ' NOT IN (' ) . implode( ',', $values ) . ')';
		}

		$terms = ReplacePattern::like_terms( $params );
		if ( array() !== $terms ) {
			$fold = empty( $params['match_case'] );
			$any  = array();
			foreach ( $entry['columns'] as $column ) {
				$quoted = SqlDumpFormat::identifier( (string) $column['name'] );
				foreach ( $terms as $term ) {
					$like  = (string) $wpdb->prepare( '%s', '%' . $wpdb->esc_like( $term ) . '%' );
					$any[] = $fold ? 'LOWER(' . $quoted . ') LIKE LOWER(' . $like . ')' : $quoted . ' LIKE ' . $like;
				}
			}
			$where[] = '(' . implode( ' OR ', $any ) . ')';
		}

		$sql = 'SELECT ' . implode( ',', $select ) . ' FROM ' . SqlDumpFormat::identifier( (string) $entry['table'] )
			. ( array() !== $where ? ' WHERE ' . implode( ' AND ', $where ) : '' )
			. ' ORDER BY ' . implode( ',', array_map( array( SqlDumpFormat::class, 'identifier' ), $entry['key'] ) );

		$wpdb->last_error = '';
		$rows             = $wpdb->get_results( $sql, ARRAY_N );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		return $rows;
	}

	/**
	 * Write one cell over the value it was read with.
	 *
	 * @param array<string,mixed> $layout {key, key_kinds, columns}
	 * @param string[]            $key
	 * @return int|null 1 when written, 0 when the cell no longer holds `$expected`, null on an error.
	 */
	private static function update( array $layout, array $key, string $column, string $value, string $expected ): ?int {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$quoted = SqlDumpFormat::identifier( $column );
		$sql    = 'UPDATE ' . SqlDumpFormat::identifier( (string) $layout['table'] )
			. ' SET ' . $quoted . ' = ' . $wpdb->prepare( '%s', $value )
			. ' WHERE ' . self::key_where( $layout, $key )
			. ' AND ' . self::binary( $layout, $column ) . ' = ' . $wpdb->prepare( '%s', $expected );

		$wpdb->last_error = '';
		$result           = $wpdb->query( $sql );
		if ( false === $result || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		return (int) $result > 0 ? 1 : 0;
	}

	/**
	 * Whether a cell holds `$value` now, compared byte for byte.
	 *
	 * @param array<string,mixed> $layout
	 * @param string[]            $key
	 */
	private static function holds( array $layout, array $key, string $column, string $value ): bool {
		global $wpdb;

		$sql = 'SELECT COUNT(*) FROM ' . SqlDumpFormat::identifier( (string) $layout['table'] )
			. ' WHERE ' . self::key_where( $layout, $key )
			. ' AND ' . self::binary( $layout, $column ) . ' = ' . $wpdb->prepare( '%s', $value );

		return (int) $wpdb->get_var( $sql ) > 0;
	}

	/**
	 * `key = …` for one row.
	 *
	 * @param array<string,mixed> $layout
	 * @param string[]            $key
	 */
	private static function key_where( array $layout, array $key ): string {
		$terms = array();
		foreach ( $layout['key'] as $i => $column ) {
			$terms[] = SqlDumpFormat::identifier( (string) $column ) . ' = ' . TableSource::literal( (string) ( $key[ $i ] ?? '' ), (string) $layout['key_kinds'][ $i ] );
		}

		return implode( ' AND ', $terms );
	}

	/**
	 * A column under its character set's binary collation: equal means the same bytes,
	 * not the same letters in another case.
	 *
	 * @param array<string,mixed> $layout
	 */
	private static function binary( array $layout, string $column ): string {
		$quoted  = SqlDumpFormat::identifier( $column );
		$charset = '';
		foreach ( (array) $layout['columns'] as $info ) {
			if ( $column === $info['name'] ) {
				$charset = (string) $info['charset'];
			}
		}

		return 1 === preg_match( '/^[a-z0-9_]{1,32}$/', $charset ) ? $quoted . ' COLLATE `' . $charset . '_bin`' : 'BINARY ' . $quoted;
	}

	/**
	 * Whether a new value is longer than its column takes: written anyway, a server not in
	 * strict mode — WordPress turns strict mode off — would cut it short in silence.
	 *
	 * @param array<string,mixed> $column
	 */
	private static function too_long( string $value, array $column ): bool {
		$type = (string) $column['type'];
		if ( 'char' === $type || 'varchar' === $type ) {
			$max = (int) ( $column['max'] ?? 0 );

			return $max > 0 && mb_strlen( $value, 'UTF-8' ) > $max;
		}

		return isset( self::TYPE_BYTES[ $type ] ) && strlen( $value ) > self::TYPE_BYTES[ $type ];
	}

	/**
	 * Add a preview match: a line of the match list, an index entry every
	 * {@see ReplaceStore::PAGE_SIZE} lines, and one of the first matches shown.
	 *
	 * @param array<string,mixed>     $state
	 * @param array<string,resource> $files
	 * @param array<string,mixed>     $result
	 * @throws OperationFailure When the match list cannot be written.
	 */
	private function record_match( array &$state, array $files, string $table, string $column, string $label, string $old, array $result ): void {
		$fragment = ReplaceFragment::of( $old, $result['value'], $result['first'] );
		$match    = array(
			'table'   => $table,
			'column'  => $column,
			'row'     => $label,
			'matches' => (int) $result['count'],
			'before'  => $fragment['before'],
			'after'   => $fragment['after'],
		);
		$line     = wp_json_encode( $match );
		if ( false === $line ) {
			self::skip( $state, $table, $label, $column, ReplacePattern::INVALID_TEXT );
			return;
		}

		if ( 0 === $state['lines'] % ReplaceStore::PAGE_SIZE ) {
			self::write( $files['index'], str_pad( (string) $state['size'], ReplaceStore::INDEX_ENTRY - 1, '0', STR_PAD_LEFT ) . "\n" );
		}
		self::write( $files['preview'], $line . "\n" );
		$state['size'] += strlen( $line ) + 1;
		++$state['lines'];
		++$state['totals'][ $table ]['cells'];
		if ( count( $state['first'] ) < self::SHOWN ) {
			$state['first'][] = $match;
		}
	}

	/**
	 * The preview's files, cut back to the checkpoint: what a step that died wrote after it
	 * is gone.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,resource>
	 * @throws OperationFailure
	 */
	private function open_preview( array $state ): array {
		if ( null === $this->replaces->dir() ) {
			throw new OperationFailure( __( 'The backup folder could not be created. Check that wp-content is writable.', 'durabl' ) );
		}

		$preview = self::open_at( $this->replaces->preview_path( (string) $state['preview'] ), (int) $state['size'] );
		$entries = intdiv( (int) $state['lines'] + ReplaceStore::PAGE_SIZE - 1, ReplaceStore::PAGE_SIZE );
		$index   = self::open_at( $this->replaces->index_path( (string) $state['preview'] ), $entries * ReplaceStore::INDEX_ENTRY );

		return array(
			'preview' => $preview,
			'index'   => $index,
		);
	}

	/**
	 * The journal, with the frames a step that died wrote past the checkpoint read back:
	 * their cells may be changed already. A frame cut off mid-write is cut away — its
	 * updates never ran.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,resource>
	 * @throws OperationFailure
	 */
	private function open_journal( array &$state ): array {
		$handle = self::open_at( $this->replaces->journal_path( (string) $state['entry'] ), null );
		$stat   = fstat( $handle );
		if ( false === $stat ) {
			throw new OperationFailure( __( 'The replacement journal could not be read', 'durabl' ) );
		}
		$size = (int) $stat['size'];
		$at   = (int) $state['journal'];
		while ( $at < $size ) {
			$lines = self::read_frame( $handle, $at );
			if ( null === $lines ) {
				break;
			}
			foreach ( $lines as $change ) {
				// A hash: the checkpoint is JSON, which would not carry a cell's raw bytes as they are.
				$state['recovered'][ self::identity( (string) $change['t'], (array) $change['k'], (string) $change['c'] ) ] = md5( (string) $change['n'] );
			}
			$at = (int) ftell( $handle );
		}
		// The checkpoint offset is an ftell() result, never negative; the bound says so.
		ftruncate( $handle, max( 0, $at ) );
		fseek( $handle, $at );
		$state['journal'] = $at;

		return array( 'journal' => $handle );
	}

	/**
	 * Append a batch's changes to the journal, before they are written.
	 *
	 * @param array<string,mixed>            $state
	 * @param resource                       $handle
	 * @param array<int,array<string,mixed>> $changes
	 * @throws OperationFailure
	 */
	private function write_frame( array &$state, $handle, array $changes ): void {
		$lines = '';
		foreach ( $changes as $change ) {
			// wp_json_encode() repairs invalid UTF-8 instead of failing, which would journal
			// altered bytes; a cell that is not valid UTF-8 travels as base64 instead.
			if ( Utf8::valid( $change['o'] ) && Utf8::valid( $change['n'] ) ) {
				$line = wp_json_encode(
					array(
						't' => $change['t'],
						'k' => $change['k'],
						'c' => $change['c'],
						'o' => $change['o'],
						'n' => $change['n'],
					)
				);
			} else {
				$line = wp_json_encode(
					array(
						't'  => $change['t'],
						'k'  => $change['k'],
						'c'  => $change['c'],
						'ob' => base64_encode( $change['o'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- raw cell bytes carried in JSON
						'nb' => base64_encode( $change['n'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- raw cell bytes carried in JSON
					)
				);
			}
			$lines .= $line . "\n";
		}

		$frame = gzencode( $lines, 6 );
		if ( false === $frame ) {
			throw new OperationFailure( __( 'The replacement journal could not be written', 'durabl' ) );
		}
		self::write( $handle, pack( 'N', strlen( $frame ) ) . $frame );
		fflush( $handle );
		$state['journal'] = (int) ftell( $handle );
	}

	/**
	 * One frame of the journal at `$at`, the handle left after it.
	 *
	 * @param resource $handle
	 * @return array<int,array<string,mixed>>|null Null when the frame is cut off or unreadable.
	 */
	private static function read_frame( $handle, int $at ): ?array {
		fseek( $handle, $at );
		$head = Stream::read( $handle, ReplaceStore::FRAME_HEAD );
		if ( ! is_string( $head ) || ReplaceStore::FRAME_HEAD !== strlen( $head ) ) {
			return null;
		}
		$header = unpack( 'N', $head );
		if ( false === $header ) {
			return null;
		}
		$length = (int) $header[1];
		$frame  = $length > 0 ? Stream::read( $handle, $length ) : '';
		if ( ! is_string( $frame ) || strlen( $frame ) !== $length ) {
			return null;
		}
		$text = @gzdecode( $frame );
		if ( ! is_string( $text ) ) {
			return null;
		}

		$lines = array();
		foreach ( explode( "\n", $text ) as $line ) {
			$change = json_decode( $line, true );
			if ( ! is_array( $change ) ) {
				continue;
			}
			if ( isset( $change['ob'] ) ) {
				$change['o'] = (string) base64_decode( (string) $change['ob'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- raw cell bytes carried in JSON
				$change['n'] = (string) base64_decode( (string) $change['nb'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- raw cell bytes carried in JSON
			}
			$lines[] = $change;
		}

		return $lines;
	}

	/**
	 * Undo until `$deadline`: replay the journal frame by frame.
	 *
	 * @param array<string,mixed> $state
	 * @throws OperationFailure When the journal cannot be read.
	 */
	private function undo( array &$state, float $deadline ): bool {
		$path = $this->replaces->journal_path( (string) $state['entry'] );
		if ( ! is_file( $path ) ) {
			return true;
		}
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			throw new OperationFailure( __( 'The replacement journal could not be read', 'durabl' ) );
		}

		try {
			$stat = fstat( $handle );
			if ( false === $stat ) {
				throw new OperationFailure( __( 'The replacement journal could not be read', 'durabl' ) );
			}
			$size = (int) $stat['size'];
			while ( (int) $state['offset'] < $size && microtime( true ) < $deadline ) {
				$lines = self::read_frame( $handle, (int) $state['offset'] );
				// A frame cut off: its replacement died writing it, before any of its updates.
				if ( null === $lines ) {
					$state['offset'] = $size;
					break;
				}
				$next  = (int) ftell( $handle );
				$count = count( $lines );
				for ( $i = (int) $state['line']; $i < $count; $i++ ) {
					if ( microtime( true ) >= $deadline ) {
						$state['line'] = $i;
						return false;
					}
					$this->revert( $state, $lines[ $i ] );
				}
				$state['offset'] = $next;
				$state['line']   = 0;
			}
		} finally {
			fclose( $handle );
		}

		return (int) $state['offset'] >= $size;
	}

	/**
	 * Put one journaled cell back.
	 *
	 * @param array<string,mixed> $state
	 * @param array<string,mixed> $change
	 */
	private function revert( array &$state, array $change ): void {
		$table  = (string) $change['t'];
		$layout = $state['layouts'][ $table ] ?? null;
		if ( ! is_array( $layout ) ) {
			return;
		}
		$layout['table'] = $table;
		$key             = array_map( 'strval', (array) $change['k'] );
		$column          = (string) $change['c'];
		$label           = implode( ' · ', $key );

		$outcome = self::update( $layout, $key, $column, (string) $change['o'], (string) $change['n'] );
		if ( 1 === $outcome ) {
			++$state['reverted'];
		} elseif ( self::holds( $layout, $key, $column, (string) $change['o'] ) ) {
			// Already back: reverted by a step that died, or never written at all.
			++$state['unchanged'];
		} else {
			self::skip( $state, $table, $label, $column, null === $outcome ? self::WRITE_FAILED : self::CHANGED_MEANWHILE );
		}
	}

	/**
	 * Record a cell left alone: counted, and kept as an example while there are few.
	 *
	 * @param array<string,mixed> $state
	 */
	private static function skip( array &$state, string $table, string $row, string $column, string $reason ): void {
		++$state['skipped']['count'];
		if ( count( $state['skipped']['sample'] ) < self::SAMPLE ) {
			$state['skipped']['sample'][] = array(
				'table'  => $table,
				'row'    => $row,
				'column' => $column,
				'reason' => $reason,
			);
		}
	}

	/**
	 * No cell skipped yet.
	 *
	 * @return array{count:int,sample:array<int,array<string,string>>}
	 */
	private static function no_skips(): array {
		return array(
			'count'  => 0,
			'sample' => array(),
		);
	}

	/**
	 * A cell's identity across steps.
	 *
	 * @param string[] $key
	 */
	private static function identity( string $table, array $key, string $column ): string {
		return $table . "\x00" . implode( "\x00", $key ) . "\x00" . $column;
	}

	/**
	 * A file opened for writing at `$at` — cut back to it — or at its end for null.
	 *
	 * @return resource
	 * @throws OperationFailure
	 */
	private static function open_at( string $path, ?int $at ) {
		$handle = @fopen( $path, 'c+b' );
		if ( false === $handle ) {
			throw new OperationFailure( __( 'A Find and replace file could not be written. Check that wp-content is writable.', 'durabl' ) );
		}
		if ( null !== $at ) {
			// Callers pass sizes and offsets this runner wrote, never negative; the bound says so.
			ftruncate( $handle, max( 0, $at ) );
			fseek( $handle, $at );
		}

		return $handle;
	}

	/**
	 * Write all of `$bytes`.
	 *
	 * @param resource $handle
	 * @throws OperationFailure When the disk refuses the bytes.
	 */
	private static function write( $handle, string $bytes ): void {
		if ( fwrite( $handle, $bytes ) !== strlen( $bytes ) ) {
			throw new OperationFailure( __( 'A Find and replace file could not be written. The disk may be full.', 'durabl' ) );
		}
	}
}
