<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Scanner\SignatureDetailsGate;

defined( 'ABSPATH' ) || exit;

class ScanIssuesRepository {

	/**
	 * Sentinel for `update_status()`'s $scan_run_id parameter — tells the
	 * repo to set scan_run_id to the latest scan_runs row in a single SQL
	 * UPDATE (no read-then-write race).
	 */
	public const SCAN_RUN_ID_LATEST = -1;

	private const INSERT_CHUNK_SIZE = 50;

	/** Ids one ignore-rule delete names. */
	private const DELETE_CHUNK_SIZE = 500;

	private const SELECT_COLS = '`id`, `scan_run_id`, `type`, `component`, `component_slug`, `severity`, `status`, `short_message`, `long_message`, `context`, `ignore_hash`, `ignore_file_sha256`, `rel_path_hash`, `created_at`, `updated_at`';

	public function find( int $id ): ?ScanIssue {
		global $wpdb;

		$table = ScanIssue::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = Sql::prepare( 'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `id` = %d', $table, $id );
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? ScanIssue::from_row( $row ) : null;
	}

	/**
	 * One ordered page of `new` issues of the given types for a run, with an id
	 * cursor for resumable iteration. Used by DomainBlocklistConfirmCheck to walk
	 * the run's local-prefix domain-blocklist candidates in batches across scan
	 * steps. Only `new` rows are returned so the confirmation never touches an
	 * `ignored` issue (those carry suppression identity for later runs).
	 *
	 * @param string[] $types
	 * @return ScanIssue[] Ordered by id ascending; at most $limit rows with id > $after_id.
	 */
	public function find_blocklist_candidates( int $run_id, array $types, int $after_id, int $limit ): array {
		global $wpdb;

		if ( empty( $types ) || $limit <= 0 ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql  = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `scan_run_id` = %d AND `status` = %s AND `id` > %d AND `type` IN (' . $placeholders . ') ORDER BY `id` ASC LIMIT %d',
			...array_merge(
				array( ScanIssue::table(), $run_id, ScanIssue::STATUS_NEW, $after_id ),
				$types,
				array( $limit )
			)
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( ScanIssue::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Overwrites a single issue's severity and context (JSON-encoded). Used by
	 * DomainBlocklistConfirmCheck to raise a confirmed candidate to the
	 * platform-returned severity and attach the matched blocklist categories.
	 *
	 * @param array<string,mixed> $context
	 */
	public function update_severity( int $id, string $severity, array $context ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			ScanIssue::table(),
			array(
				'severity'   => $severity,
				'context'    => wp_json_encode( $context ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * One page of a run's issues with the total they are a page of.
	 *
	 * @param array<string, mixed> $filters severity / status / type / component
	 * @return array{data: ScanIssue[], total: int}
	 */
	public function find_by_run( int $run_id, array $filters, int $page, int $per_page ): array {
		global $wpdb;

		list( $where_sql, $params ) = $this->run_where( $run_id, $filters );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count_sql = Sql::prepare( 'SELECT COUNT(*) FROM %i' . $where_sql, ...$params );
		$total     = (int) $wpdb->get_var( $count_sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'data'  => $this->find_slice_by_run( $run_id, $filters, max( 0, ( $page - 1 ) * $per_page ), $per_page ),
			'total' => $total,
		);
	}

	/**
	 * Issues of a run from an offset, in the list's order (severity, newest first).
	 *
	 * @param array<string,mixed> $filters severity / status / type / component
	 * @return ScanIssue[]
	 */
	public function find_slice_by_run( int $run_id, array $filters, int $offset, int $limit ): array {
		global $wpdb;

		list( $where_sql, $params ) = $this->run_where( $run_id, $filters );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . self::SELECT_COLS . ' FROM %i' . $where_sql . " ORDER BY FIELD(`severity`, 'critical', 'high', 'medium', 'low'), `created_at` DESC, `id` DESC LIMIT %d OFFSET %d",
				...array_merge( $params, array( max( 1, $limit ), max( 0, $offset ) ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array_map( array( ScanIssue::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The WHERE clause of a run's issue list and its parameters, the table first.
	 *
	 * @param array<string,mixed> $filters severity / status / type / component
	 * @return array{0:string,1:array<int,mixed>}
	 * @phpstan-return array{0:literal-string,1:array<int,mixed>}
	 */
	private function run_where( int $run_id, array $filters ): array {
		$where  = array( '`scan_run_id` = %d' );
		$params = array( ScanIssue::table(), $run_id );

		foreach ( array( 'severity', 'status', 'type', 'component' ) as $column ) {
			if ( ! empty( $filters[ $column ] ) ) {
				$where[]  = '`' . $column . '` = %s';
				$params[] = $filters[ $column ];
			}
		}

		return array( ' WHERE ' . implode( ' AND ', $where ), $params );
	}

	/**
	 * Every open (`new`) issue of one area in a run, most severe first — the plugin and
	 * theme lists group them under the component they name. Unpaged, since the list
	 * shows every component whole; one run's findings for one area are what it reads.
	 *
	 * @return ScanIssue[]
	 */
	public function find_open_by_component( int $run_id, string $component ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . self::SELECT_COLS . " FROM %i WHERE `scan_run_id` = %d AND `component` = %s AND `status` = %s ORDER BY FIELD(`severity`, 'critical', 'high', 'medium', 'low'), `id` ASC",
				ScanIssue::table(),
				$run_id,
				$component,
				ScanIssue::STATUS_NEW
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( ScanIssue::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The open (`new`) issues of the given types in a run — what
	 * {@see \Durabl\Plugin\Service\ScanUpdateService} walks to close the update
	 * findings an installed update has resolved. With `$after_id` or `$limit`, one page in
	 * id order: the issues past that id, at most that many. With `$severities`, only the
	 * issues at one of them.
	 *
	 * @param string[]  $types      `CheckFinding::TYPE_*` values.
	 * @param ?string[] $severities `ScanIssue::SEVERITY_*` values; null reads every severity.
	 * @return ScanIssue[]
	 */
	public function find_open_by_types( int $run_id, array $types, ?int $after_id = null, ?int $limit = null, ?array $severities = null ): array {
		if ( empty( $types ) || ( null !== $limit && $limit <= 0 ) || array() === $severities ) {
			return array();
		}

		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$sql          = 'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE `scan_run_id` = %d AND `status` = %s AND `type` IN (' . $placeholders . ')';
		$params       = array_merge( array( ScanIssue::table(), $run_id, ScanIssue::STATUS_NEW ), $types );
		if ( null !== $severities ) {
			$sql   .= ' AND `severity` IN (' . implode( ', ', array_fill( 0, count( $severities ), '%s' ) ) . ')';
			$params = array_merge( $params, array_values( array_map( 'strval', $severities ) ) );
		}
		if ( null !== $after_id ) {
			$sql     .= ' AND `id` > %d';
			$params[] = $after_id;
		}
		if ( null !== $after_id || null !== $limit ) {
			$sql .= ' ORDER BY `id`';
		}
		if ( null !== $limit ) {
			$sql     .= ' LIMIT %d';
			$params[] = $limit;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( Sql::prepare( $sql, ...$params ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array_map( array( ScanIssue::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Paginated list of all ignored issues across every scan run, optionally of one severity.
	 *
	 * @return array{data:ScanIssue[], total:int}
	 */
	public function find_ignored_all_runs( int $page, int $per_page, ?string $severity = null ): array {
		global $wpdb;

		$table  = ScanIssue::table();
		$offset = max( 0, ( $page - 1 ) * $per_page );
		$where  = array( '`status` = %s' );
		$params = array(
			$table,
			ScanIssue::STATUS_IGNORED,
		);

		if ( null !== $severity && '' !== $severity ) {
			$where[]  = '`severity` = %s';
			$params[] = $severity;
		}

		$where_sql = ' WHERE ' . implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count_sql = Sql::prepare( 'SELECT COUNT(*) FROM %i' . $where_sql, ...$params );
		$total     = (int) $wpdb->get_var( $count_sql );

		$items_params = array_merge( $params, array( $per_page, $offset ) );
		$items_sql    = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i' . $where_sql . " ORDER BY FIELD(`severity`, 'critical', 'high', 'medium', 'low'), `updated_at` DESC LIMIT %d OFFSET %d",
			...$items_params
		);
		$rows         = $wpdb->get_results( $items_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'data'  => array_map( array( ScanIssue::class, 'from_row' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * Insert findings.
	 *
	 * The table is network-scoped ({@see \Durabl\Plugin\Model\Tables}): one
	 * filesystem, one run, one findings set, and one network-admin reader — so a row has
	 * no owning blog. A finding that came from one blog's own data (a post, a comment, an
	 * option, an administrator) names that site inside its `context`, which is where the
	 * UI reads it. A catalogue signature's finding is stored without its `long_message`
	 * ({@see SignatureDetailsGate::stored_message()}).
	 *
	 * @param array<int, array<string, mixed>> $issues
	 */
	public function insert_batch( array $issues ): void {
		if ( empty( $issues ) ) {
			return;
		}

		global $wpdb;

		$table = ScanIssue::table();
		$now   = current_time( 'mysql', true );

		foreach ( array_chunk( $issues, self::INSERT_CHUNK_SIZE ) as $chunk ) {
			$row_parts = array();
			$values    = array( $table );

			foreach ( $chunk as $data ) {
				$long_message = SignatureDetailsGate::stored_message(
					$data['long_message'] ?? null,
					isset( $data['context'] ) && is_array( $data['context'] ) ? $data['context'] : null
				);
				$context_json = isset( $data['context'] ) ? wp_json_encode( $data['context'] ) : null;
				$ignore_hash  = $data['ignore_hash'] ?? null;

				// Emit literal NULL for nullable columns — `Sql::prepare()`
				// coerces null-for-%s to empty string, which would store ''
				// rather than SQL NULL.
				$row_parts[] = sprintf(
					'(%%d, %%s, %%s, %%s, %%s, %%s, %%s, %s, %s, %s, %%s, %%s, %%s)',
					null === $long_message ? 'NULL' : '%s',
					null === $context_json ? 'NULL' : '%s',
					null === $ignore_hash ? 'NULL' : '%s'
				);

				$type      = (string) $data['type'];
				$context   = isset( $data['context'] ) && is_array( $data['context'] ) ? $data['context'] : null;
				$component = ScanIssue::component_of( $type, $context );

				$values[] = $data['scan_run_id'];
				$values[] = $type;
				$values[] = $component;
				$values[] = ScanIssue::component_slug_of( $type, $component, $context );
				$values[] = $data['severity'];
				$values[] = $data['status'] ?? 'new';
				$values[] = $data['short_message'];
				if ( null !== $long_message ) {
					$values[] = $long_message;
				}
				if ( null !== $context_json ) {
					$values[] = $context_json;
				}
				if ( null !== $ignore_hash ) {
					$values[] = $ignore_hash;
				}
				$values[] = $data['rel_path_hash'] ?? '';
				$values[] = $now;
				$values[] = $now;
			}

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				Sql::prepare(
					'INSERT INTO %i (`scan_run_id`, `type`, `component`, `component_slug`, `severity`, `status`, `short_message`, `long_message`, `context`, `ignore_hash`, `rel_path_hash`, `created_at`, `updated_at`) VALUES ' . implode( ', ', $row_parts ),
					...$values
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Inserts one `ignored` row — an ignore rule — and answers it. A catalogue signature's
	 * finding is stored without its `long_message`, as in {@see self::insert_batch()}.
	 *
	 * @param array<string,mixed> $data scan_run_id, type, severity, short_message, long_message,
	 *                                  context, ignore_hash, ignore_file_sha256, rel_path_hash.
	 */
	public function insert_ignored( array $data ): ?ScanIssue {
		global $wpdb;

		$type      = (string) $data['type'];
		$context   = isset( $data['context'] ) && is_array( $data['context'] ) ? $data['context'] : null;
		$component = ScanIssue::component_of( $type, $context );
		$now       = current_time( 'mysql', true );

		// `$wpdb->insert()` writes a null value as SQL NULL.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			ScanIssue::table(),
			array(
				'scan_run_id'        => (int) $data['scan_run_id'],
				'type'               => $type,
				'component'          => $component,
				'component_slug'     => ScanIssue::component_slug_of( $type, $component, $context ),
				'severity'           => (string) $data['severity'],
				'status'             => ScanIssue::STATUS_IGNORED,
				'short_message'      => (string) $data['short_message'],
				'long_message'       => SignatureDetailsGate::stored_message( $data['long_message'] ?? null, $context ),
				'context'            => null === $context ? null : wp_json_encode( $context ),
				'ignore_hash'        => (string) $data['ignore_hash'],
				'ignore_file_sha256' => $data['ignore_file_sha256'] ?? null,
				'rel_path_hash'      => (string) ( $data['rel_path_hash'] ?? '' ),
				'created_at'         => $now,
				'updated_at'         => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return false === $inserted ? null : $this->find( (int) $wpdb->insert_id );
	}

	/**
	 * Overwrites a single issue's context (JSON-encoded). Used to bring an ignored
	 * row up to date with the scan that re-confirmed it. `updated_at` is left alone:
	 * the Ignored tab orders by it, and a rescan is not a new ignore.
	 *
	 * @param array<string,mixed> $context
	 */
	public function update_context( int $id, array $context ): void {
		global $wpdb;

		// `updated_at` is assigned to itself because the column is ON UPDATE CURRENT_TIMESTAMP.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `context` = %s, `updated_at` = `updated_at` WHERE `id` = %d',
				ScanIssue::table(),
				wp_json_encode( $context ),
				$id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Batch lookup: for each hash in $ignore_hashes, return the id, status,
	 * and ignore_file_sha256 of the matching ignored / ignored_until row.
	 *
	 * @param string[] $ignore_hashes
	 * @return array<string, array{id:int, status:string, ignore_file_sha256:?string}>
	 */
	public function find_ignored_by_hashes( array $ignore_hashes ): array {
		if ( empty( $ignore_hashes ) ) {
			return array();
		}

		global $wpdb;

		$table        = ScanIssue::table();
		$placeholders = implode( ', ', array_fill( 0, count( $ignore_hashes ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `ignore_hash`, `status`, `ignore_file_sha256` FROM %i '
				. 'WHERE `ignore_hash` IN (' . $placeholders . ') '
				. 'AND `status` = %s',
				array_merge(
					array( $table ),
					$ignore_hashes,
					array( ScanIssue::STATUS_IGNORED )
				)
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$map = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$map[ (string) $row['ignore_hash'] ] = array(
				'id'                 => (int) $row['id'],
				'status'             => (string) $row['status'],
				'ignore_file_sha256' => isset( $row['ignore_file_sha256'] ) ? (string) $row['ignore_file_sha256'] : null,
			);
		}

		return $map;
	}

	/**
	 * Up to `$limit` `new` issues of one type on a run whose context carries `$value`
	 * under the top-level key `$key`. One statement on `idx_scan_issues_run_status`, with
	 * no count, sort or offset: the JSON comparison only narrows the run's own rows, and
	 * the caller still confirms the identity it needs, since collation may make the match
	 * broader than byte equality. The extraction sits inside `CASE WHEN JSON_VALID()`,
	 * because MySQL does not guarantee the evaluation order of `AND` operands and
	 * `JSON_EXTRACT()` on invalid JSON fails the whole statement: one damaged `context`
	 * value excludes its own row (the `CASE` yields NULL) instead.
	 *
	 * @param string $key Context key; anything but lowercase letters and underscores
	 *                    answers no rows rather than reaching the JSON path.
	 * @return ScanIssue[]
	 */
	public function find_new_by_context_value( int $run_id, string $type, string $key, string $value, int $limit ): array {
		if ( 1 !== preg_match( '/^[a-z_]+$/', $key ) || $limit <= 0 ) {
			return array();
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . self::SELECT_COLS . ' FROM %i '
				. 'WHERE `scan_run_id` = %d AND `status` = %s AND `type` = %s '
				. 'AND CASE WHEN JSON_VALID(`context`) THEN JSON_UNQUOTE(JSON_EXTRACT(`context`, %s)) END = %s LIMIT %d',
				ScanIssue::table(),
				$run_id,
				ScanIssue::STATUS_NEW,
				$type,
				'$.' . $key,
				$value,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( ScanIssue::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Hard-delete the listed issues by primary key. Used to drop stale
	 * `ignored_until` rows en-masse before re-inserting their replacements.
	 *
	 * @param int[] $ids
	 */
	public function delete_by_ids( array $ids ): void {
		if ( empty( $ids ) ) {
			return;
		}

		global $wpdb;

		$table        = ScanIssue::table();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `id` IN (' . $placeholders . ')',
				array_merge( array( $table ), $ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Re-attributes the listed issues to another run (an aborted run's findings carried onto
	 * the retained one).
	 *
	 * @param int[] $ids
	 */
	public function move_to_run( array $ids, int $run_id ): void {
		global $wpdb;

		$table = ScanIssue::table();
		$now   = current_time( 'mysql', true );

		foreach ( array_chunk( $ids, self::INSERT_CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				Sql::prepare(
					'UPDATE %i SET `scan_run_id` = %d, `updated_at` = %s WHERE `id` IN (' . $placeholders . ')',
					array_merge( array( $table, $run_id, $now ), $chunk )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Hard-delete the listed ignore rules: rows still `ignored`, in chunks. A row whose
	 * ignore was lifted meanwhile is a finding again and is left alone.
	 *
	 * @param int[] $ids
	 * @return int the rows deleted
	 */
	public function delete_ignored_by_ids( array $ids ): int {
		global $wpdb;

		$table   = ScanIssue::table();
		$deleted = 0;
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $ids ) ) ), self::DELETE_CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->query(
				Sql::prepare(
					'DELETE FROM %i WHERE `id` IN (' . $placeholders . ') AND `status` = %s',
					array_merge( array( $table ), $chunk, array( ScanIssue::STATUS_IGNORED ) )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$deleted += false !== $result ? (int) $result : 0;
		}

		return $deleted;
	}

	/**
	 * Deletes issues belonging to the given run IDs — but keeps rows whose
	 * status is `ignored`. Ignored entries carry the identity hash and optional
	 * file fingerprint that subsequent scans need to recognise already-suppressed
	 * findings, so they must survive the per-run cleanup performed by
	 * `ScanRunService::delete_old_finished_runs()`.
	 *
	 * @param int[] $run_ids
	 */
	public function delete_by_run_ids( array $run_ids ): void {
		if ( empty( $run_ids ) ) {
			return;
		}

		global $wpdb;

		$table            = ScanIssue::table();
		$run_placeholders = implode( ', ', array_fill( 0, count( $run_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `scan_run_id` IN (' . $run_placeholders . ') AND `status` != %s',
				array_merge( array( $table ), $run_ids, array( ScanIssue::STATUS_IGNORED ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Returns issue counts per severity for a completed run (every status).
	 *
	 * @param int $run_id
	 * @return array{critical:int,high:int,medium:int,low:int}
	 */
	public function count_by_severity( int $run_id ): array {
		return $this->count_by_severity_where( $run_id, array() );
	}

	/**
	 * Like {@see count_by_severity()} but only counts **outstanding** issues
	 * (status = `new`). Ignored issues — which the user has explicitly
	 * suppressed — are excluded, so a notification built from these counts never
	 * mentions them. Used by the scan-report summary builder.
	 *
	 * @param int $run_id
	 * @return array{critical:int,high:int,medium:int,low:int}
	 */
	public function count_outstanding_by_severity( int $run_id ): array {
		return $this->count_by_severity_where( $run_id, array( 'status' => ScanIssue::STATUS_NEW ) );
	}

	/**
	 * Open (`new`) findings of a run by type and severity, one statement: what every check's
	 * totals in the live scan status are re-derived from after a finding action.
	 *
	 * @return array<string, array<string, int>> Type → severity → count.
	 */
	public function count_outstanding_by_type_and_severity( int $run_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `type`, `severity`, COUNT(*) AS `n` FROM %i WHERE `scan_run_id` = %d AND `status` = %s GROUP BY `type`, `severity`',
				ScanIssue::table(),
				$run_id,
				ScanIssue::STATUS_NEW
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( in_array( $row['severity'], ScanIssue::SEVERITIES, true ) ) {
				$counts[ (string) $row['type'] ][ $row['severity'] ] = (int) $row['n'];
			}
		}

		return $counts;
	}

	/**
	 * Severity and stored context of the open findings whose type names no check (a type
	 * several checks share, such as `config_issue`): a recount reads the check from the
	 * context. Few rows per run, so the context is decoded in PHP.
	 *
	 * @param string[] $mapped_types Types a check is known for, left out.
	 * @return array<int, array{severity:string, context:array<string, mixed>}>
	 */
	public function outstanding_unmapped( int $run_id, array $mapped_types ): array {
		global $wpdb;

		$sql  = 'SELECT `severity`, `context` FROM %i WHERE `scan_run_id` = %d AND `status` = %s';
		$args = array( ScanIssue::table(), $run_id, ScanIssue::STATUS_NEW );
		if ( array() !== $mapped_types ) {
			$sql .= ' AND `type` NOT IN (' . implode( ', ', array_fill( 0, count( $mapped_types ), '%s' ) ) . ')';
			$args = array_merge( $args, array_values( $mapped_types ) );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( Sql::prepare( $sql, $args ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$context = json_decode( (string) $row['context'], true );
			$out[]   = array(
				'severity' => (string) $row['severity'],
				'context'  => is_array( $context ) ? $context : array(),
			);
		}

		return $out;
	}

	/**
	 * One id-ordered page of a run's open findings with what their identity is computed from
	 * (`ScanIgnoreRuleService::identity_hash_of()`): what tells a new finding from one already announced.
	 *
	 * @param string|null $type   Only findings of this type.
	 * @param string|null $except Every type but this one (ignored when `$type` is given).
	 * @return array<int, array{id:int, type:string, severity:string, short_message:string, context:array<string, mixed>}>
	 */
	public function open_identity_rows( int $run_id, ?string $type, int $after_id, int $limit, ?string $except = null ): array {
		global $wpdb;

		$sql  = 'SELECT `id`, `type`, `severity`, `short_message`, `context` FROM %i WHERE `scan_run_id` = %d AND `status` = %s AND `id` > %d';
		$args = array( ScanIssue::table(), $run_id, ScanIssue::STATUS_NEW, $after_id );
		if ( null !== $type ) {
			$sql   .= ' AND `type` = %s';
			$args[] = $type;
		} elseif ( null !== $except ) {
			$sql   .= ' AND `type` <> %s';
			$args[] = $except;
		}
		$sql   .= ' ORDER BY `id` ASC LIMIT %d';
		$args[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( Sql::prepare( $sql, $args ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$context = json_decode( (string) $row['context'], true );
			$out[]   = array(
				'id'            => (int) $row['id'],
				'type'          => (string) $row['type'],
				'severity'      => (string) $row['severity'],
				'short_message' => (string) $row['short_message'],
				'context'       => is_array( $context ) ? $context : array(),
			);
		}

		return $out;
	}

	/**
	 * Open `malware` findings written by the AI analysis, by severity. The row's origin is
	 * only in its stored context (`ai_generated`), which `wp_json_encode()` writes as `true`.
	 *
	 * @return array<string, int> Severity → count.
	 */
	public function count_outstanding_ai_malware( int $run_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `severity`, COUNT(*) AS `n` FROM %i WHERE `scan_run_id` = %d AND `status` = %s AND `type` = %s AND `context` LIKE %s GROUP BY `severity`',
				ScanIssue::table(),
				$run_id,
				ScanIssue::STATUS_NEW,
				'malware',
				'%"ai_generated":true%'
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( in_array( $row['severity'], ScanIssue::SEVERITIES, true ) ) {
				$counts[ $row['severity'] ] = (int) $row['n'];
			}
		}

		return $counts;
	}

	/**
	 * Open (`new`) findings of one type by severity: what a check's totals in the live
	 * scan status are re-derived from. Only what is still open counts, as in the scan
	 * itself (an ignored finding is filtered out before it is stored).
	 *
	 * @return array{critical:int,high:int,medium:int,low:int}
	 */
	public function count_outstanding_by_severity_of_type( int $run_id, string $type ): array {
		return $this->count_by_severity_where(
			$run_id,
			array(
				'type'   => $type,
				'status' => ScanIssue::STATUS_NEW,
			)
		);
	}

	/**
	 * Outstanding (status `new`) issues of a run, counted per type, severity and area —
	 * what the security tasks are counted and worded from.
	 *
	 * @return array<int,array{type:string,severity:string,component:string,count:int}>
	 */
	public function count_open_grouped( int $run_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `type`, `severity`, `component`, COUNT(*) AS `n` FROM %i WHERE `scan_run_id` = %d AND `status` = %s GROUP BY `type`, `severity`, `component`',
				ScanIssue::table(),
				$run_id,
				ScanIssue::STATUS_NEW
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$groups = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$groups[] = array(
				'type'      => (string) $row['type'],
				'severity'  => (string) $row['severity'],
				'component' => (string) $row['component'],
				'count'     => (int) $row['n'],
			);
		}

		return $groups;
	}

	/**
	 * Per-severity COUNT for a run under the filters of {@see find_by_run()}, zero-filled.
	 * Shared by {@see count_by_severity()} (no filter), {@see count_outstanding_by_severity()}
	 * (status = `new`), {@see count_outstanding_by_severity_of_type()} and the Scan Results page cut,
	 * so the severity whitelist and zero-fill live in one place.
	 *
	 * @param array<string,mixed> $filters severity / status / type / component
	 * @return array{critical:int,high:int,medium:int,low:int}
	 */
	public function count_by_severity_where( int $run_id, array $filters ): array {
		global $wpdb;

		list( $where_sql, $params ) = $this->run_where( $run_id, $filters );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			Sql::prepare( 'SELECT `severity`, COUNT(*) AS `n` FROM %i' . $where_sql . ' GROUP BY `severity`', ...$params ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$counts = array_fill_keys( ScanIssue::SEVERITIES, 0 );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( array_key_exists( $row['severity'], $counts ) ) {
				$counts[ $row['severity'] ] = (int) $row['n'];
			}
		}

		return $counts;
	}

	/**
	 * Issue counts per component group and severity for a run, every group present
	 * and zero-filled. Findings about no component are not counted.
	 *
	 * @param int         $run_id
	 * @param string|null $status Only count this status; null = every status.
	 * @return array<string,array{total:int,critical:int,high:int,medium:int,low:int}>
	 */
	public function count_by_component( int $run_id, ?string $status = null ): array {
		global $wpdb;

		$where  = '`scan_run_id` = %d';
		$params = array( ScanIssue::table(), $run_id );
		if ( null !== $status ) {
			$where   .= ' AND `status` = %s';
			$params[] = $status;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `component`, `severity`, COUNT(*) AS `n` FROM %i WHERE ' . $where . ' GROUP BY `component`, `severity`',
				...$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		$counts = ScanIssue::empty_component_counts();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$component = (string) $row['component'];
			$severity  = (string) $row['severity'];
			if ( ! isset( $counts[ $component ] ) || ! array_key_exists( $severity, $counts[ $component ] ) || 'total' === $severity ) {
				continue;
			}
			$counts[ $component ][ $severity ] = (int) $row['n'];
			$counts[ $component ]['total']    += (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * Delete one issue by id.
	 *
	 * @return bool False when the statement failed; a row that was already gone is a success.
	 */
	public function delete( int $id ): bool {
		global $wpdb;

		$table = ScanIssue::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false !== $wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `id` = %d', $table, $id ) );
	}

	/**
	 * Deletes all issues sharing the same rel_path_hash within a scan run.
	 * Used after a repair or delete-file action to dismiss every issue that
	 * referenced the same file. Falls back to deleting by id when rel_path_hash
	 * is empty (legacy issues inserted before Migration0017).
	 */
	public function delete_by_run_and_rel_path_hash( int $run_id, string $rel_path_hash, int $fallback_id ): void {
		global $wpdb;

		$table = ScanIssue::table();

		if ( '' !== $rel_path_hash ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `scan_run_id` = %d AND `rel_path_hash` = %s', $table, $run_id, $rel_path_hash ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `id` = %d', $table, $fallback_id ) );
		}
	}

	/**
	 * Update the status of a single issue and (optionally) overwrite its
	 * ignore_hash and / or scan_run_id.
	 *
	 *   • $ignore_hash — pass `null` to clear the column (un-ignore, fix).
	 *   • $scan_run_id — pass `null` to leave the existing scan_run_id
	 *                    unchanged. Used by the restore flow to re-attach
	 *                    the issue to the latest scan run so it surfaces
	 *                    under the current results.
	 */
	public function update_status(
		int $id,
		string $status,
		?string $ignore_hash = null,
		?string $ignore_file_sha256 = null,
		?int $scan_run_id = null
	): ?ScanIssue {
		global $wpdb;

		$table = ScanIssue::table();

		if ( self::SCAN_RUN_ID_LATEST === $scan_run_id ) {
			$runs_table = ScanRun::table();

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				Sql::prepare(
					'UPDATE %i SET `status` = %s'
					. ', `ignore_hash` = ' . ( null === $ignore_hash ? 'NULL' : '%s' )
					. ', `ignore_file_sha256` = ' . ( null === $ignore_file_sha256 ? 'NULL' : '%s' )
					. ', `scan_run_id` = COALESCE((SELECT `id` FROM %i ORDER BY `created_at` DESC LIMIT 1), `scan_run_id`)'
					. ', `updated_at` = UTC_TIMESTAMP() WHERE `id` = %d',
					...array_merge(
						array( $table, $status ),
						null === $ignore_hash ? array() : array( $ignore_hash ),
						null === $ignore_file_sha256 ? array() : array( $ignore_file_sha256 ),
						array( $runs_table, $id )
					)
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			return $this->find( $id );
		}

		// `$wpdb->update()` correctly emits literal NULL for null values in
		// the $data array (rather than the empty string `Sql::prepare()`
		// would produce for a `%s` placeholder).
		$data    = array(
			'status'             => $status,
			'ignore_hash'        => $ignore_hash,
			'ignore_file_sha256' => $ignore_file_sha256,
			'updated_at'         => gmdate( 'Y-m-d H:i:s' ),
		);
		$formats = array( '%s', '%s', '%s', '%s' );

		if ( null !== $scan_run_id ) {
			$data['scan_run_id'] = $scan_run_id;
			$formats[]           = '%d';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $table, $data, array( 'id' => $id ), $formats, array( '%d' ) );

		return $this->find( $id );
	}

	/**
	 * Clears the stored `long_message` of every finding by a catalogue signature (a context
	 * naming a `signature_id`, the administrator's own patterns excepted), once on the update
	 * that stopped storing signature descriptions. Their text is rebuilt on output
	 * ({@see \Durabl\Plugin\Scanner\SignatureDetailsGate}), so nothing shown changes.
	 *
	 * @return bool Whether the statement ran.
	 */
	public function clear_catalogue_signature_messages(): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$result = $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `long_message` = NULL WHERE `context` LIKE %s AND `context` NOT LIKE %s',
				ScanIssue::table(),
				'%' . $wpdb->esc_like( '"signature_id":' ) . '%',
				'%' . $wpdb->esc_like( '"signature_src":"user"' ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return false !== $result;
	}
}
