<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Model\ScanFileEntry;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Scanner\ContentRulesets;

defined( 'ABSPATH' ) || exit;

class ScanFileEntriesRepository {

	/** Rows to accumulate per upsert_batch() call. */
	private const UPSERT_CHUNK_SIZE = 500;

	/** Batch size for mark_*_batch() UPDATE queries. */
	private const UPDATE_CHUNK_SIZE = 100;

	/**
	 * Run id of the last fully completed file-index walk.
	 *
	 * Network-scoped like the rest of the run's state: the driver that finishes the walk
	 * and the one that reads the marker are not the same blog. Deliberately outside
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}, like the
	 * other per-run keys — nothing on the request path reads it.
	 */
	public const OPTION_COMPLETE_RUN = DURABL_PREFIX . 'scan_file_index_run';

	/**
	 * In-memory digest map loaded lazily on the first get_md5()/get_sha256() call.
	 * Keyed by rel_path => MD5 followed by SHA-256 in one string (`''` when the file
	 * was not hashed): one string per row keeps the map the size of a large index.
	 *
	 * @var array<string,string>
	 */
	private $digest_map = array();

	/** @var bool */
	private $digest_map_loaded = false;

	/** Columns a content-pass row is hydrated from. */
	private const CONTENT_ROW_COLUMNS = '`id`, `rel_path`, `abs_path`, `md5`, `sha256`, `sha256_prev`, `content_verdict`, `signature_ruleset`, `domain_ruleset`, `content_scannable`, `component_type`, `component_slug`, `component_name`, `component_version`, `file_status`, `last_run_id`, `created_at`';

	/**
	 * Upserts a batch of file records.
	 *
	 * For each row:
	 *   - New file: inserted with file_status = 'unchecked', sha256_prev = ''.
	 *   - Existing file, SHA-256 unchanged: last_run_id updated only.
	 *   - Existing file, SHA-256 changed: file_status reset to 'unchecked', sha256_prev = old sha256,
	 *     content_verdict and rule set stamps cleared, last_run_id updated — marks the file for re-verification
	 *     by hash checks and re-scanning by FileContentMalwareCheck.
	 *
	 * @param int                                                                             $run_id
	 * @param array<int,array{rel_path:string,abs_path:string,md5:string,sha256:string,content_scannable:bool,component_type:string,component_slug:string,component_name:string,component_version:string}> $rows
	 */
	public function upsert_batch( int $run_id, array $rows ): void {
		global $wpdb;

		if ( empty( $rows ) ) {
			return;
		}

		$table = ScanFileEntry::table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		foreach ( array_chunk( $rows, self::UPSERT_CHUNK_SIZE ) as $chunk ) {
			$row_ph = implode( ', ', array_fill( 0, count( $chunk ), '(%s, %s, %s, %s, %s, %d, %s, %s, %s, %s, %s, %d, %s)' ) );
			$values = array( $table );

			foreach ( $chunk as $row ) {
				$rel_path = (string) $row['rel_path'];
				$values[] = $rel_path;
				$values[] = md5( $rel_path );
				$values[] = (string) $row['abs_path'];
				$values[] = (string) $row['md5'];
				$values[] = (string) ( $row['sha256'] ?? '' );
				$values[] = empty( $row['content_scannable'] ) ? 0 : 1;
				$values[] = (string) $row['component_type'];
				$values[] = (string) $row['component_slug'];
				$values[] = (string) $row['component_name'];
				$values[] = (string) $row['component_version'];
				$values[] = ''; // sha256_prev placeholder for new rows
				$values[] = $run_id;
				$values[] = $now;
			}

			// Status and verdict reset values for ON DUPLICATE KEY UPDATE when SHA-256 changes.
			$values[] = ScanFileEntry::STATUS_UNCHECKED;
			$values[] = ScanFileEntry::VERDICT_NONE;
			$values[] = '';
			$values[] = '';

			// VALUES(col) in ON DUPLICATE KEY UPDATE is used here for MariaDB compatibility.
			//   file_status is reset to 'unchecked' when SHA-256 changes (file must be re-verified).
			//   content_verdict and both rule set stamps are cleared when SHA-256 changes (they
			//   described other bytes; a kept stamp would let an engine skip the new ones).
			//   sha256_prev saves the old sha256 when it changes (change detection for content scan).
			//   sha256 is updated AFTER sha256_prev so the IF() expressions see the old value.
			//   created_at is intentionally omitted (keeps original insertion time).
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				Sql::prepare(
					'INSERT INTO %i (`rel_path`, `rel_path_hash`, `abs_path`, `md5`, `sha256`, `content_scannable`, `component_type`, `component_slug`, `component_name`, `component_version`, `sha256_prev`, `last_run_id`, `created_at`) VALUES '
					. $row_ph
					. ' ON DUPLICATE KEY UPDATE'
					. ' `rel_path` = VALUES(`rel_path`),'
					. ' `abs_path` = VALUES(`abs_path`),'
					. ' `content_scannable` = VALUES(`content_scannable`),'
					. ' `component_type` = VALUES(`component_type`),'
					. ' `component_slug` = VALUES(`component_slug`),'
					. ' `component_name` = VALUES(`component_name`),'
					. ' `component_version` = VALUES(`component_version`),'
					. ' `file_status` = IF(`sha256` != VALUES(`sha256`), %s, `file_status`),'
					. ' `content_verdict` = IF(`sha256` != VALUES(`sha256`), %s, `content_verdict`),'
					. ' `signature_ruleset` = IF(`sha256` != VALUES(`sha256`), %s, `signature_ruleset`),'
					. ' `domain_ruleset` = IF(`sha256` != VALUES(`sha256`), %s, `domain_ruleset`),'
					. ' `sha256_prev` = IF(`sha256` != VALUES(`sha256`), `sha256`, `sha256_prev`),'
					. ' `sha256` = VALUES(`sha256`),'
					. ' `md5` = VALUES(`md5`),'
					. ' `last_run_id` = VALUES(`last_run_id`)',
					$values
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Returns the stored MD5 for a file by its ABSPATH-relative path, or null
	 * if the file was not indexed. An empty string means the file was found but
	 * not hashed (oversized or unreadable).
	 *
	 * Loads all rows into memory on the first call to avoid per-file round-trips
	 * when iterating large checksum arrays.
	 */
	public function get_md5( string $rel_path ): ?string {
		if ( ! $this->digest_map_loaded ) {
			$this->load_digest_map();
		}
		$digests = $this->digest_map[ $rel_path ] ?? null;
		return null === $digests ? null : (string) substr( $digests, 0, 32 );
	}

	/**
	 * Returns the stored SHA-256 for a file by its ABSPATH-relative path, from the
	 * same in-memory map as {@see self::get_md5()}. Null if the file was not indexed;
	 * an empty string when it was not hashed.
	 */
	public function get_sha256( string $rel_path ): ?string {
		if ( ! $this->digest_map_loaded ) {
			$this->load_digest_map();
		}
		$digests = $this->digest_map[ $rel_path ] ?? null;
		return null === $digests ? null : (string) substr( $digests, 32 );
	}

	/**
	 * The stored digests of every file under one ABSPATH-relative directory, read with one
	 * query over the `rel_path` index instead of the whole table. A file that was not
	 * hashed (oversized or unreadable) maps to two empty strings, as get_md5() and
	 * get_sha256() answer for it.
	 *
	 * @return array<string, array{md5: string, sha256: string}> rel_path => digests.
	 */
	public function get_digests_in_dir( string $rel_dir ): array {
		global $wpdb;

		$prefix = $wpdb->esc_like( trailingslashit( $rel_dir ) ) . '%';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$rows = $wpdb->get_results(
			Sql::prepare( 'SELECT `rel_path`, `md5`, `sha256` FROM %i WHERE `rel_path` LIKE %s', ScanFileEntry::table(), $prefix ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$digests = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$md5    = (string) $row['md5'];
				$hashed = 32 === strlen( $md5 );

				$digests[ (string) $row['rel_path'] ] = array(
					'md5'    => $hashed ? $md5 : '',
					'sha256' => $hashed ? (string) $row['sha256'] : '',
				);
			}
		}

		return $digests;
	}

	/**
	 * Sets file_status = 'known' for the given ABSPATH-relative paths.
	 *
	 * Called by hash checks after a file matches an official checksum — on SHA-256
	 * wherever the source publishes one — so both file-malware engines skip it.
	 *
	 * @param string[] $rel_paths
	 */
	public function mark_known_batch( array $rel_paths ): void {
		$this->mark_status_batch( ScanFileEntry::STATUS_KNOWN, $rel_paths );
	}

	/**
	 * Sets file_status = 'vendor' for files matching a third party's map of a vendor's
	 * release. Claims them for phase 1 so phase 2 does not report them as added, while
	 * the malware engines, which skip only `known`, still read them.
	 *
	 * @param string[] $rel_paths
	 */
	public function mark_vendor_batch( array $rel_paths ): void {
		$this->mark_status_batch( ScanFileEntry::STATUS_VENDOR, $rel_paths );
	}

	/**
	 * Sets file_status = 'modified' for files whose hash differs from the official release.
	 *
	 * @param string[] $rel_paths
	 */
	public function mark_modified_batch( array $rel_paths ): void {
		$this->mark_status_batch( ScanFileEntry::STATUS_MODIFIED, $rel_paths );
	}

	/**
	 * Sets file_status = 'oversized' for files too large to hash-verify.
	 *
	 * @param string[] $rel_paths
	 */
	public function mark_oversized_batch( array $rel_paths ): void {
		$this->mark_status_batch( ScanFileEntry::STATUS_OVERSIZED, $rel_paths );
	}

	/**
	 * Sets file_status = 'unverified' for files whose official entry is decided on a
	 * SHA-256 the index does not hold — rows hashed before SHA-256 existed. Claims them
	 * for phase 1 so phase 2 does not report them as added; the next walk that hashes
	 * them resets the status to 'unchecked'.
	 *
	 * @param string[] $rel_paths
	 */
	public function mark_unverified_batch( array $rel_paths ): void {
		$this->mark_status_batch( ScanFileEntry::STATUS_UNVERIFIED, $rel_paths );
	}

	/**
	 * Sets file_status = 'added' for files on disk that are not in any official checksums.
	 *
	 * @param string[] $rel_paths
	 */
	public function mark_added_batch( array $rel_paths ): void {
		$this->mark_status_batch( ScanFileEntry::STATUS_ADDED, $rel_paths );
	}

	/**
	 * Returns true when the index contains at least one row.
	 */
	public function is_populated(): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$val = $wpdb->get_var(
			Sql::prepare( 'SELECT 1 FROM %i LIMIT 1', ScanFileEntry::table() )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return null !== $val;
	}

	/**
	 * Records that FileIndexCheck completed a full walk for the given run.
	 * Called once per run, immediately before returning complete().
	 */
	public function mark_walk_complete( int $run_id ): void {
		NetworkOptions::update( self::OPTION_COMPLETE_RUN, $run_id, false );
	}

	/**
	 * Returns true only when FileIndexCheck finished a full walk for this run.
	 * A partial walk (interrupted by timer) does NOT satisfy this check.
	 */
	public function is_complete_for_run( int $run_id ): bool {
		return (int) NetworkOptions::get( self::OPTION_COMPLETE_RUN, 0 ) === $run_id;
	}

	/**
	 * Returns a page of content-scannable files eligible for regex signature scan.
	 *
	 * Criteria: content_scannable = 1, sha256 != '' (readable), content pending (see
	 * pending_filter()), and file_status not in the excluded set.
	 *
	 * `known` files (verified against official checksums) are always excluded.
	 * `modified` files are excluded too by default: they are normally handed to
	 * RemoteMalwareAnalysisCheck for deeper analysis. The caller passes
	 * $include_modified = true only when remote analysis is disabled, so the local
	 * regex pass covers them as a fallback — see
	 * FileContentMalwareCheck::scan_modified_files().
	 *
	 * Ordered by id with a cursor so record_content_verdicts() calls mid-scan
	 * do not shift OFFSET-based pagination.
	 *
	 * @param ContentRulesets|null $rulesets The run's frozen rule sets; null selects content changes alone.
	 * @return ScanFileEntry[]
	 */
	public function get_signature_scan_files( int $last_id, int $limit, bool $include_modified = false, ?ContentRulesets $rulesets = null ): array {
		global $wpdb;

		$excluded_statuses = array( ScanFileEntry::STATUS_KNOWN );
		if ( ! $include_modified ) {
			$excluded_statuses[] = ScanFileEntry::STATUS_MODIFIED;
		}
		$status_placeholders                = implode( ', ', array_fill( 0, count( $excluded_statuses ), '%s' ) );
		list( $pending_sql, $pending_args ) = $this->pending_filter( $rulesets );

		$args = array_merge(
			array( ScanFileEntry::table() ),
			$excluded_statuses,
			array( '' ),
			$pending_args,
			array( $last_id, $limit )
		);

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . self::CONTENT_ROW_COLUMNS
				. ' FROM %i'
				. ' WHERE `content_scannable` = 1 AND `file_status` NOT IN (' . $status_placeholders . ') AND `sha256` != %s' . $pending_sql . ' AND `id` > %d'
				. ' ORDER BY `id` LIMIT %d',
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( array( ScanFileEntry::class, 'from_row' ), $rows );
	}

	/**
	 * Content-scannable files the walk could not hash — larger than
	 * FileIndexCheck::MAX_FILE_SIZE or unreadable — which the content pass therefore
	 * never reads. Ordered by id, at most $limit, leaving out $exclude_extensions in
	 * the statement so a media library of large files cannot use up the limit.
	 *
	 * @param string[] $exclude_extensions Lowercase extensions to leave out.
	 * @return ScanFileEntry[]
	 */
	public function get_unhashed_content_files( int $limit, array $exclude_extensions = array() ): array {
		global $wpdb;

		$sql  = 'SELECT ' . self::CONTENT_ROW_COLUMNS . ' FROM %i WHERE `content_scannable` = 1 AND `sha256` = %s';
		$args = array( ScanFileEntry::table(), '' );
		if ( ! empty( $exclude_extensions ) ) {
			$sql .= " AND LOWER(SUBSTRING_INDEX(`rel_path`, '.', -1)) NOT IN (" . implode( ', ', array_fill( 0, count( $exclude_extensions ), '%s' ) ) . ')';
			$args = array_merge( $args, array_values( $exclude_extensions ) );
		}
		$sql   .= ' ORDER BY `id` LIMIT %d';
		$args[] = max( 1, $limit );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared by Sql::prepare().
		$rows = $wpdb->get_results( Sql::prepare( $sql, $args ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_array( $rows ) ? array_map( array( ScanFileEntry::class, 'from_row' ), $rows ) : array();
	}

	/**
	 * Which rows the local content pass still owes a read, as a SQL fragment
	 * (` AND (…)`, or `''` on a full pass) and its arguments.
	 *
	 * A row is pending when its content changed since the last pass, the pass never
	 * judged it at this SHA-256 or flagged it — a flagged file is read on every scan, so
	 * an unchanged infection is reported again instead of leaving the results with the
	 * run that found it — or when an engine that runs this time judged it with an older
	 * rule set. Without rule sets only the first three apply.
	 *
	 * @return array{0:string,1:array<int,string>}
	 * @phpstan-return array{0:literal-string,1:array<int,string>}
	 */
	private function pending_filter( ?ContentRulesets $rulesets ): array {
		if ( null !== $rulesets && $rulesets->full_pass ) {
			return array( '', array() );
		}

		$sql  = '`sha256` != `sha256_prev` OR `content_verdict` != %s';
		$args = array( ScanFileEntry::VERDICT_CLEAN );
		if ( null !== $rulesets && null !== $rulesets->signature ) {
			$sql   .= ' OR `signature_ruleset` != %s';
			$args[] = $rulesets->signature;
		}
		if ( null !== $rulesets && null !== $rulesets->domain ) {
			$sql   .= ' OR `domain_ruleset` != %s';
			$args[] = $rulesets->domain;
		}

		return array( ' AND (' . $sql . ')', $args );
	}

	/**
	 * Records the local content pass's verdicts and advances sha256_prev to the
	 * SHA-256 they describe. A rule set is stamped only where it is given: an engine
	 * that did not run leaves the row's previous stamp, so the row is read once it does.
	 *
	 * @param array<int,array{rel_path:string,verdict:string,signature_ruleset:?string,domain_ruleset:?string}> $verdicts
	 */
	public function record_content_verdicts( array $verdicts ): void {
		global $wpdb;

		$groups = array();
		foreach ( $verdicts as $verdict ) {
			// A verdict is a fixed word and a rule set hex, so '|' and '-' cannot collide.
			$key                       = $verdict['verdict'] . '|' . ( $verdict['signature_ruleset'] ?? '-' ) . '|' . ( $verdict['domain_ruleset'] ?? '-' );
			$groups[ $key ]['verdict'] = $verdict;
			$groups[ $key ]['paths'][] = $verdict['rel_path'];
		}

		$table = ScanFileEntry::table();

		foreach ( $groups as $group ) {
			$set  = '`sha256_prev` = `sha256`, `content_verdict` = %s';
			$args = array( $group['verdict']['verdict'] );
			foreach ( array( 'signature_ruleset', 'domain_ruleset' ) as $column ) {
				if ( null !== $group['verdict'][ $column ] ) {
					$set   .= ', `' . $column . '` = %s';
					$args[] = $group['verdict'][ $column ];
				}
			}

			foreach ( array_chunk( $group['paths'], self::UPDATE_CHUNK_SIZE ) as $chunk ) {
				$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query(
					Sql::prepare(
						'UPDATE %i SET ' . $set . ' WHERE `rel_path` IN (' . $placeholders . ')',
						array_merge( array( $table ), $args, $chunk )
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			}
		}
	}

	/**
	 * Returns absolute paths of unverified files inside $abs_dir.
	 *
	 * Includes 'unchecked' (new/changed) and 'added' (previously flagged as outside
	 * official checksums but MD5 unchanged since) so that unknown files are reported
	 * on every scan run, not only the first time they are encountered.
	 *
	 * @return string[]
	 */
	public function get_unknown_in_dir( string $abs_dir ): array {
		global $wpdb;

		$prefix = $wpdb->esc_like( trailingslashit( $abs_dir ) ) . '%';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `abs_path` FROM %i WHERE `file_status` IN (%s, %s) AND `abs_path` LIKE %s',
				ScanFileEntry::table(),
				ScanFileEntry::STATUS_UNCHECKED,
				ScanFileEntry::STATUS_ADDED,
				$prefix
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? array_column( $rows, 'abs_path' ) : array();
	}

	/**
	 * Whether the index holds any file under the ABSPATH-relative $rel_dir.
	 *
	 * Safety net for the hash checks: after a complete walk, a component directory
	 * under ABSPATH with zero rows was never walked (an exotic relocated/registered
	 * root the walker's top-level derivation did not cover), so its checksum paths
	 * would all resolve to a null md5 and be misreported "missing from disk". A
	 * "deleted" verdict is only trustworthy when the directory was actually indexed.
	 *
	 * Answered from the same in-memory map {@see self::get_md5()} reads, not by a
	 * separate query: the predicate must be "would get_md5() return null for every
	 * file here", and sharing the source makes the two incapable of disagreeing.
	 * Prefix-scans with an early exit — the map is keyed by path, so there is no
	 * cheaper lookup, and the caller consults it once per component.
	 */
	public function has_indexed_files_in_dir( string $rel_dir ): bool {
		if ( ! $this->digest_map_loaded ) {
			$this->load_digest_map();
		}

		$prefix = trailingslashit( $rel_dir );
		foreach ( $this->digest_map as $rel_path => $unused_digests ) {
			if ( Str::starts_with( (string) $rel_path, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns absolute paths of all .suspected files in the index.
	 *
	 * @return string[]
	 */
	public function get_suspected_files(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `abs_path` FROM %i WHERE `rel_path` LIKE %s',
				ScanFileEntry::table(),
				'%' . $wpdb->esc_like( '.suspected' )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? array_column( $rows, 'abs_path' ) : array();
	}

	/**
	 * Removes rows for files not seen during the current scan run.
	 *
	 * Called by FileIndexCheck only on successful walk completion (not on timeout)
	 * so interrupted scans do not delete files not yet reached by the walker.
	 */
	public function delete_not_seen_in_run( int $run_id ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `last_run_id` != %d',
				ScanFileEntry::table(),
				$run_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Sets file_status to the given value for the specified ABSPATH-relative paths.
	 *
	 * @param string   $status    One of the ScanFileEntry::STATUS_* constants.
	 * @param string[] $rel_paths
	 */
	private function mark_status_batch( string $status, array $rel_paths ): void {
		global $wpdb;

		if ( empty( $rel_paths ) ) {
			return;
		}

		$table = ScanFileEntry::table();

		foreach ( array_chunk( $rel_paths, self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query(
				Sql::prepare(
					'UPDATE %i SET `file_status` = %s WHERE `rel_path` IN (' . $placeholders . ')',
					array_merge( array( $table, $status ), $chunk )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}

	/**
	 * Returns the current SHA-256 for each absolute path in the given list.
	 * Paths absent from the index are omitted from the result; `''` is a file
	 * too large to hash.
	 *
	 * Used by ScanIgnoreRuleService::filter_already_ignored() to compare file
	 * content against stored ignore_file_sha256 without reading from disk.
	 *
	 * @param string[] $abs_paths
	 * @return array<string, string>  abs_path → sha256
	 */
	public function find_sha256_by_abs_paths( array $abs_paths ): array {
		if ( empty( $abs_paths ) ) {
			return array();
		}

		global $wpdb;

		$table        = ScanFileEntry::table();
		$placeholders = implode( ', ', array_fill( 0, count( $abs_paths ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `abs_path`, `sha256` FROM %i WHERE `abs_path` IN (' . $placeholders . ')',
				array_merge( array( $table ), $abs_paths )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$map = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$map[ (string) $row['abs_path'] ] = (string) $row['sha256'];
		}

		return $map;
	}

	/**
	 * Counts rows the local file-content malware pass will process this run —
	 * the malware-progress plan denominator for the local phase.
	 *
	 * Mirrors get_signature_scan_files(): content_scannable, readable
	 * (sha256 != ''), content pending (changed, never judged or flagged),
	 * never `known`, and `modified` only when the local pass owns modified
	 * files ($include_modified). The per-file class options the check applies
	 * in PHP (should_scan_entry()) are mirrored via the extension filter:
	 * $non_code_extensions rows count only under $include_non_code, everything
	 * else only under $include_code. Modified rows bypass those class gates only
	 * for a requested-but-unavailable remote pass ($force_modified_fallback);
	 * ordinary local scans continue to respect their code/non-code options.
	 *
	 * All criteria arrive pre-computed (policy + runtime engine availability);
	 * this method owns only the SQL.
	 *
	 * @param bool     $include_code        Count code-class rows (an engine covers them this run).
	 * @param bool     $include_non_code    Count non-code-class rows (scan_non_code_files coverage).
	 * @param bool     $include_modified    Local pass owns `modified` rows (remote analysis won't run).
	 * @param bool     $force_modified_fallback Include all modified rows because requested remote analysis is unavailable.
	 * @param string[] $non_code_extensions Lowercase extensions classed as non-code (FileIndexCheck::NON_CODE_EXTENSIONS keys).
	 * @param ContentRulesets|null $rulesets The run's frozen rule sets; null counts content changes alone.
	 */
	public function count_local_malware_candidates( bool $include_code, bool $include_non_code, bool $include_modified, bool $force_modified_fallback, array $non_code_extensions, ?ContentRulesets $rulesets = null ): int {
		return $this->count_local_malware_rows( $include_code, $include_non_code, $include_modified, $force_modified_fallback, $non_code_extensions, true, $rulesets );
	}

	/**
	 * Counts the full local malware universe — every row the content pass would
	 * cover if it were pending, INCLUDING files an earlier content scan judged clean
	 * at their current SHA-256 with the current rule sets. Identical criteria to
	 * count_local_malware_candidates() minus the change filter, so
	 * `universe - candidates` is the already-scanned baseline the progress plan
	 * carries as pre-counted work (so a no-change rescan still reports 100%).
	 *
	 * @param bool     $include_code        Count code-class rows (an engine covers them this run).
	 * @param bool     $include_non_code    Count non-code-class rows (scan_non_code_files coverage).
	 * @param bool     $include_modified    Local pass owns `modified` rows (remote analysis won't run).
	 * @param bool     $force_modified_fallback Include all modified rows because requested remote analysis is unavailable.
	 * @param string[] $non_code_extensions Lowercase extensions classed as non-code (FileIndexCheck::NON_CODE_EXTENSIONS keys).
	 */
	public function count_local_malware_universe( bool $include_code, bool $include_non_code, bool $include_modified, bool $force_modified_fallback, array $non_code_extensions ): int {
		return $this->count_local_malware_rows( $include_code, $include_non_code, $include_modified, $force_modified_fallback, $non_code_extensions, false );
	}

	/**
	 * Shared COUNT for the local malware candidate/universe queries. Identical
	 * criteria; `$changed_only` toggles the content-pending filter that separates the
	 * candidates (true) from the full universe (false).
	 *
	 * @param string[] $non_code_extensions Lowercase non-code extensions.
	 */
	private function count_local_malware_rows( bool $include_code, bool $include_non_code, bool $include_modified, bool $force_modified_fallback, array $non_code_extensions, bool $changed_only, ?ContentRulesets $rulesets = null ): int {
		global $wpdb;

		if ( ! $include_code && ! $include_non_code && ! $force_modified_fallback ) {
			return 0;
		}

		$excluded_statuses   = $include_modified
			? array( ScanFileEntry::STATUS_KNOWN )
			: array( ScanFileEntry::STATUS_KNOWN, ScanFileEntry::STATUS_MODIFIED );
		$status_placeholders = implode( ', ', array_fill( 0, count( $excluded_statuses ), '%s' ) );

		list( $pending_sql, $pending_args ) = $changed_only ? $this->pending_filter( $rulesets ) : array( '', array() );

		$sql  = 'SELECT COUNT(*) FROM %i'
			. ' WHERE `content_scannable` = 1 AND `file_status` NOT IN (' . $status_placeholders . ') AND `sha256` != %s'
			. $pending_sql;
		$args = array_merge( array( ScanFileEntry::table() ), $excluded_statuses, array( '' ), $pending_args );

		// One class only — filter by the file extension, matching the PHP-side
		// classification (pathinfo extension against the non-code set).
		if ( ! $include_code && ! $include_non_code ) {
			$sql   .= ' AND `file_status` = %s';
			$args[] = ScanFileEntry::STATUS_MODIFIED;
		} elseif ( $include_code !== $include_non_code && ! empty( $non_code_extensions ) ) {
			$ext_placeholders = implode( ', ', array_fill( 0, count( $non_code_extensions ), '%s' ) );
			$operator         = $include_non_code ? 'IN' : 'NOT IN';
			$class_clause     = "LOWER(SUBSTRING_INDEX(`rel_path`, '.', -1)) {$operator} (" . $ext_placeholders . ')';
			$sql             .= $force_modified_fallback
				? ' AND (`file_status` = %s OR (`file_status` != %s AND ' . $class_clause . '))'
				: ' AND ' . $class_clause;
			if ( $force_modified_fallback ) {
				$args[] = ScanFileEntry::STATUS_MODIFIED;
				$args[] = ScanFileEntry::STATUS_MODIFIED;
			}
			$args = array_merge( $args, array_values( $non_code_extensions ) );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var( Sql::prepare( $sql, $args ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Counts rows RemoteMalwareAnalysisCheck will process this run — the
	 * malware-progress plan denominator for the remote phase. Mirrors
	 * get_modified_for_remote(); disjoint from the local candidate set because
	 * `modified` rows have exactly one owner (the caller only invokes this when
	 * remote analysis actually runs, in which case the local count excludes
	 * `modified`).
	 */
	public function count_remote_malware_candidates(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		return (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(*) FROM %i WHERE `content_scannable` = 1 AND `file_status` = %s AND `sha256` != %s',
				ScanFileEntry::table(),
				ScanFileEntry::STATUS_MODIFIED,
				''
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Marks every remaining remote candidate terminal for a run.
	 *
	 * Used when a remote phase was planned but live consent or credentials were
	 * withdrawn before a resumed step. The worker must stop network processing
	 * immediately while still completing operational progress idempotently.
	 */
	public function mark_remaining_remote_malware_terminal( int $run_id ): int {
		global $wpdb;

		if ( $run_id <= 0 ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$result = $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `malware_processed_run_id` = %d WHERE `content_scannable` = 1 AND `file_status` = %s AND `sha256` != %s AND `malware_processed_run_id` != %d',
				ScanFileEntry::table(),
				$run_id,
				ScanFileEntry::STATUS_MODIFIED,
				'',
				$run_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_int( $result ) ? $result : 0;
	}

	/**
	 * Marks rows as processed by a file-malware check for the given run and
	 * returns how many rows actually changed.
	 *
	 * The `malware_processed_run_id != run_id` guard makes the call idempotent
	 * per run: a watchdog-replayed chunk re-marking the same IDs reports 0
	 * changed rows, so the progress numerator is never double-counted. Rows are
	 * never mass-reset between runs — comparing against the new run_id already
	 * makes stale markers irrelevant.
	 *
	 * @param int   $run_id Current scan run.
	 * @param int[] $ids    scan_file_entries row IDs with a terminal malware outcome.
	 * @return int Number of rows newly marked for this run.
	 */
	public function mark_malware_processed_batch( int $run_id, array $ids ): int {
		global $wpdb;

		$ids = array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static function ( int $id ) {
					return $id > 0;
				}
			)
		);
		if ( empty( $ids ) ) {
			return 0;
		}

		$table   = ScanFileEntry::table();
		$changed = 0;

		foreach ( array_chunk( $ids, self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->query(
				Sql::prepare(
					'UPDATE %i SET `malware_processed_run_id` = %d WHERE `id` IN (' . $placeholders . ') AND `malware_processed_run_id` != %d',
					array_merge( array( $table, $run_id ), $chunk, array( $run_id ) )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( is_int( $result ) ) {
				$changed += $result;
			}
		}

		return $changed;
	}

	/**
	 * Counts rows already marked as malware-processed for the given run.
	 * Used to reconcile the progress counter after a crash between the row
	 * UPDATE and the wp_options progress save (served by the marker index).
	 */
	public function count_malware_processed_for_run( int $run_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		return (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(*) FROM %i WHERE `malware_processed_run_id` = %d',
				ScanFileEntry::table(),
				$run_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * The condition selecting remote-analysis candidates, with its arguments: the
	 * content-scannable files the official checksums do not recognise — every
	 * `modified` row (differs from them), and `added` rows (absent from them)
	 * inside a plugin or theme directory, `wp-admin/` or `wp-includes/`. An
	 * `added` row at the WordPress root is the site's own file
	 * (`wp-config-staging.php`, `local-config.php`) and is never sent.
	 *
	 * @param string $alias Table alias the columns are qualified with, '' for none.
	 * @return array{0:string,1:array<int,string>}
	 * @phpstan-param literal-string $alias
	 * @phpstan-return array{0:literal-string,1:array<int,string>}
	 */
	public static function remote_candidate_condition( string $alias = '' ): array {
		$c = '' === $alias ? '' : '`' . $alias . '`.';
		return array(
			"{$c}`content_scannable` = 1 AND {$c}`sha256` != %s AND ({$c}`file_status` = %s OR ({$c}`file_status` = %s AND ({$c}`component_type` IN (%s, %s) OR ({$c}`component_type` = %s AND ({$c}`rel_path` LIKE %s OR {$c}`rel_path` LIKE %s)))))",
			array( '', ScanFileEntry::STATUS_MODIFIED, ScanFileEntry::STATUS_ADDED, 'plugin', 'theme', 'core', 'wp-admin/%', 'wp-includes/%' ),
		);
	}

	/**
	 * Returns the files sent for remote analysis ({@see self::remote_candidate_condition()}),
	 * with the component metadata needed to build findings. Only `modified` rows
	 * can be owned by the remote check; an `added` row is scanned by the local
	 * signature pass as well.
	 *
	 * @return ScanFileEntry[]
	 */
	public function get_modified_for_remote( int $last_id, int $limit ): array {
		global $wpdb;

		list( $condition, $condition_args ) = self::remote_candidate_condition();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared by Sql::prepare().
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `rel_path`, `abs_path`, `md5`, `sha256`, `sha256_prev`, `content_scannable`, `component_type`, `component_slug`, `component_name`, `component_version`, `file_status`, `last_run_id`, `created_at`'
				. ' FROM %i'
				. ' WHERE ' . $condition . ' AND `id` > %d'
				. ' ORDER BY `id` LIMIT %d',
				array_merge( array( ScanFileEntry::table() ), $condition_args, array( $last_id, $limit ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( array( ScanFileEntry::class, 'from_row' ), $rows );
	}

	/**
	 * The remote-analysis candidates (see get_modified_for_remote()) at the given
	 * absolute paths; paths absent from the index or no longer candidates are
	 * omitted.
	 *
	 * @param string[] $abs_paths
	 * @return ScanFileEntry[]
	 */
	public function find_remote_candidates_by_abs_paths( array $abs_paths ): array {
		$abs_paths = array_values( array_unique( array_map( 'strval', $abs_paths ) ) );
		if ( empty( $abs_paths ) ) {
			return array();
		}

		global $wpdb;

		$placeholders                       = implode( ', ', array_fill( 0, count( $abs_paths ), '%s' ) );
		list( $condition, $condition_args ) = self::remote_candidate_condition();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `rel_path`, `abs_path`, `md5`, `sha256`, `sha256_prev`, `content_scannable`, `component_type`, `component_slug`, `component_name`, `component_version`, `file_status`, `last_run_id`, `created_at`'
				. ' FROM %i'
				. ' WHERE ' . $condition . ' AND `abs_path` IN (' . $placeholders . ')',
				array_merge( array( ScanFileEntry::table() ), $condition_args, $abs_paths )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( array( ScanFileEntry::class, 'from_row' ), $rows );
	}

	/**
	 * Loads all (rel_path => MD5 . SHA-256) pairs into memory. A row whose MD5 is
	 * empty was not hashed and maps to `''`.
	 */
	private function load_digest_map(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$rows = $wpdb->get_results(
			Sql::prepare( 'SELECT `rel_path`, `md5`, `sha256` FROM %i', ScanFileEntry::table() ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$this->digest_map = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$md5 = (string) $row['md5'];

				$this->digest_map[ (string) $row['rel_path'] ] = 32 === strlen( $md5 ) ? $md5 . (string) $row['sha256'] : '';
			}
		}

		$this->digest_map_loaded = true;
	}
}
