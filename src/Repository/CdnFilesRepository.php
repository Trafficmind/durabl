<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\CdnFile;
use Durabl\Plugin\Model\CdnRetiredObject;
use Durabl\Plugin\Model\ScanIncrementalFinding;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// Repositories run direct, uncached, dynamically-built queries by design.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Persists the local state of CDN-tracked static files ({@see CdnFile}).
 *
 * The only writer of `sync_status` transitions. Scan-time upserts move rows
 * through pending → synced → modified / deleted (see {@see self::upsert_batch()});
 * {@see self::mark_synced_batch()} / {@see self::mark_failed_batch()} are the
 * counterparts the CDN push ({@see \Durabl\Plugin\Service\CdnSyncService})
 * calls once a transfer landed or errored.
 */
class CdnFilesRepository {

	/** Rows per INSERT … ON DUPLICATE KEY UPDATE. */
	private const UPSERT_CHUNK_SIZE = 500;

	/**
	 * `FROM … WHERE …` of the open full-scan malware issues, ending in the hash comparison the
	 * caller appends: `new` issues of the latest complete run. Alias `i`.
	 */
	private const ISSUE_OPEN_FROM = "FROM %i i WHERE i.`type` = 'malware' AND i.`status` = 'new' AND i.`scan_run_id` = ( SELECT r.`id` FROM %i r WHERE r.`status` = 'complete' AND r.`finished_at` IS NOT NULL ORDER BY r.`finished_at` DESC, r.`id` DESC LIMIT 1 ) AND i.`rel_path_hash`";

	/**
	 * The same for active incremental findings, less those a permanent ignore rule, or one bound
	 * to the same bytes, hides. Alias `f`.
	 *
	 * WHY this restates a PHP rule: the visibility test must run inside one SQL statement, so it
	 * mirrors {@see \Durabl\Plugin\Service\IncrementalFindingsService::rule_hides()}: a rule
	 * with no byte binding hides always, a bound one only while the bytes match, and one anchored
	 * on {@see \Durabl\Plugin\Service\ScanIgnoreRuleService::ABSENT_FILE_ANCHOR} never hides a
	 * finding on a file's bytes. The anchor is taken from that constant, never typed here; change
	 * the two together (a test pins them to the same outcome).
	 */
	private const FINDING_OPEN_FROM = "FROM %i f WHERE f.`status` = 'active' AND NOT EXISTS ( SELECT 1 FROM %i g WHERE g.`status` = 'ignored' AND g.`ignore_hash` = f.`identity_hash` AND ( g.`ignore_file_sha256` IS NULL OR ( g.`ignore_file_sha256` = f.`content_sha256` AND g.`ignore_file_sha256` <> '" . \Durabl\Plugin\Service\ScanIgnoreRuleService::ABSENT_FILE_ANCHOR . "' ) ) ) AND f.`rel_path_hash`";

	/** Ids/paths per UPDATE/DELETE IN (…) query. */
	private const UPDATE_CHUNK_SIZE = 200;

	/**
	 * Rows each statement of a reconcile batch may touch
	 * ({@see self::mark_missing_batch()}): small enough that one statement finishes in
	 * well under a second on a table that no longer fits the buffer pool.
	 */
	public const RECONCILE_BATCH_SIZE = 5000;

	/**
	 * Consecutive upload failures after which a file drops out of the *automatic*
	 * retry set ({@see self::page_failed()} / {@see self::count_failed()}), so the
	 * re-transfer cycle self-suspends instead of hammering a file the target
	 * permanently rejects. The row stays `failed` (still counted for the UI and
	 * still re-attempted by an explicit full refresh) — only the unattended cycle
	 * gives up. A successful push resets the counter ({@see self::mark_synced_batch()}).
	 */
	public const MAX_SYNC_ATTEMPTS = 5;

	/**
	 * Sortable columns for {@see self::paginate()}, mapped from the API sort key
	 * (the wire field the Control table sends) to the physical column. A caller
	 * value not in this map falls back to `id`; the raw request value never
	 * reaches the SQL string (see the Repository CLAUDE.md whitelisting rule).
	 */
	private const SORT_COLUMNS = array(
		'rel_path'       => 'rel_path',
		'file_size'      => 'size',
		'sync_status'    => 'sync_status',
		'last_synced_at' => 'updated_at',
	);

	/**
	 * The scripts directly in one folder: under its prefix, not under a subfolder of it.
	 * Binds {@see self::folder_scripts_args()}.
	 */
	private const FOLDER_SCRIPTS_SQL = '`rel_path` LIKE %s AND `rel_path` NOT LIKE %s AND ( `rel_path` LIKE %s OR `rel_path` LIKE %s )';

	/**
	 * Status precedence for the default (no explicit sort) view: rows that still
	 * need a CDN action surface first and `synced` sinks to the bottom, so the
	 * outstanding changeset is visible without scrolling. Every status is
	 * enumerated; the values are our own constants, never request input.
	 */
	private const STATUS_ORDER = array(
		CdnFile::STATUS_PENDING,
		CdnFile::STATUS_MODIFIED,
		CdnFile::STATUS_FAILED,
		CdnFile::STATUS_DELETED,
		CdnFile::STATUS_UPLOADED,
		CdnFile::STATUS_ORIGIN,
		CdnFile::STATUS_SYNCED,
	);

	/**
	 * Upserts a batch of on-disk files, stamping each with `$token` (the current
	 * scan's identity) so {@see self::mark_missing_as_deleted()} can later find
	 * rows that were not seen.
	 *
	 * Transitions applied on an existing row, in this order:
	 *   - the content **is** what was last pushed (`synced_hash`) → `synced`, whatever the
	 *     row said. Only a successful upload writes `synced_hash`, so this is not a guess:
	 *     the remote copy is these exact bytes and any other status would schedule an
	 *     upload the CDN does not need. It closes `modified` again after
	 *     {@see self::mark_synced_as_modified_under()} invalidated a subtree the upgrade
	 *     did not change, and covers A → B → A (a file reverted to the pushed version);
	 *   - content changed & was `synced` or `uploaded` → `modified` (needs re-upload; an
	 *     `uploaded` row carries no `synced_hash`, so the branch above never confirms it);
	 *   - content changed & was `origin` → `modified`: the verdict was about the old bytes,
	 *     so the push checks the new ones;
	 *   - content changed & was `deleted` → `pending` (reappeared, changed);
	 *   - content unchanged & was `deleted` → `pending` (has to go up again; the branch
	 *     above already caught the copy the CDN still holds);
	 *   - otherwise the status is left as-is.
	 * A new file is inserted as `pending`.
	 *
	 * `mtime` is stamped alongside `size` on every write, unchanged rows included: they
	 * are the quick check that lets the next scan skip hashing the file
	 * ({@see \Durabl\Plugin\Service\CdnFileInventoryService::build_row()}), so a row
	 * carrying a hash must carry the stamp that hash was taken at.
	 *
	 * @param array<int,array{rel_path:string,content_hash:string,size:int,mtime:int,source:string}> $rows
	 */
	public function upsert_batch( string $token, array $rows ): void {
		global $wpdb;

		if ( empty( $rows ) ) {
			return;
		}

		$table = CdnFile::table();
		$now   = current_time( 'mysql', true );

		foreach ( array_chunk( $rows, self::UPSERT_CHUNK_SIZE ) as $chunk ) {
			$row_ph = implode( ', ', array_fill( 0, count( $chunk ), '(%s, %s, %s, %s, %d, %d, %s, %s, %s, %s, %s)' ) );
			$values = array( $table );

			foreach ( $chunk as $row ) {
				$rel_path = (string) $row['rel_path'];
				$values[] = $rel_path;
				$values[] = md5( $rel_path );
				$values[] = (string) $row['content_hash'];
				$values[] = ''; // synced_hash — only the CDN push sets this.
				$values[] = (int) $row['size'];
				$values[] = (int) ( $row['mtime'] ?? 0 );
				$values[] = CdnFile::STATUS_PENDING;
				$values[] = (string) $row['source'];
				$values[] = $token;
				$values[] = $now;
				$values[] = $now;
			}

			// Status-literal expressions are fixed constants, not user input, so
			// they are inlined. `content_hash` is updated LAST so the IF()s above
			// still see the previous value.
			$wpdb->query(
				Sql::prepare(
					'INSERT INTO %i (`rel_path`, `rel_path_hash`, `content_hash`, `synced_hash`, `size`, `mtime`, `sync_status`, `source`, `last_scan_token`, `created_at`, `updated_at`) VALUES '
					. $row_ph
					. ' ON DUPLICATE KEY UPDATE'
					. ' `rel_path` = VALUES(`rel_path`),'
					. ' `size` = VALUES(`size`),'
					. ' `mtime` = VALUES(`mtime`),'
					. ' `source` = VALUES(`source`),'
					. ' `last_scan_token` = VALUES(`last_scan_token`),'
					// The remote-copy test comes first and outranks every other branch:
					// a non-empty `synced_hash` equal to the content on disk means the
					// CDN already holds these bytes, so no status may schedule an upload
					// of them. See the docblock for the two cases that depend on it.
					. " `sync_status` = IF(`synced_hash` <> '' AND `synced_hash` = VALUES(`content_hash`), 'synced',"
					. ' IF(`content_hash` <> VALUES(`content_hash`),'
					. " IF(`sync_status` IN ('synced', 'uploaded', 'origin'), 'modified', IF(`sync_status` = 'deleted', 'pending', `sync_status`)),"
					. " IF(`sync_status` = 'deleted', 'pending', `sync_status`))),"
					. ' `updated_at` = IF(`content_hash` <> VALUES(`content_hash`), VALUES(`updated_at`), `updated_at`),'
					// A changed file is a new version worth a fresh retry budget, so the
					// auto cycle stops skipping it even if the old version had exhausted
					// its attempts. Evaluated before content_hash is overwritten below.
					. ' `attempts` = IF(`content_hash` <> VALUES(`content_hash`), 0, `attempts`),'
					. ' `content_hash` = VALUES(`content_hash`)',
					$values
				)
			);
		}
	}

	/**
	 * Of the given ABSPATH-relative paths, the subset currently `synced` — the read
	 * {@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter} gates public URL
	 * rewriting on. `modified` does not count: the remote copy exists but is stale, so the
	 * origin is the safe answer until the re-upload lands.
	 *
	 * Batch-shaped because the rewriter is handed a whole page's asset paths at once; a
	 * single path is just a one-element call. It answers with the **content hash**, not a
	 * bare yes, since the rewriter builds the versioned object key from it
	 * ({@see \Durabl\Plugin\Tools\Cdn\CdnObjectKey}) — free here, as `sync_status` is
	 * not in `uniq_rel_path_hash` and the row is read either way, unlike
	 * {@see self::synced_core_hashes()}, whose index carries `content_hash` for it.
	 *
	 * @param string[] $rel_paths
	 * @return array<string,string> Subset of `$rel_paths` that is on the CDN, mapped to the
	 *                              `content_hash` its object key is versioned by.
	 */
	public function filter_synced_rel_paths( array $rel_paths ): array {
		$rows = $this->rows_by_rel_path(
			$rel_paths,
			'`content_hash`',
			'`sync_status` = %s',
			array( CdnFile::STATUS_SYNCED )
		);

		return array_map(
			static function ( array $row ): string {
				return (string) $row['content_hash'];
			},
			$rows
		);
	}

	/**
	 * What the last scan recorded for these paths: `size`, `mtime`, the `content_hash`
	 * taken at that point and the row's `sync_status`.
	 *
	 * The read behind the hash fast path
	 * ({@see \Durabl\Plugin\Service\CdnFileInventoryService::build_rows()}): a
	 * `synced` file whose size and mtime still match needs no `md5_file()` at all, and
	 * answering that for a whole batch costs one query per {@see self::UPDATE_CHUNK_SIZE}
	 * instead of one file read each. `sync_status` is part of the answer because only a
	 * `synced` row may be trusted — any other status is one something has already declared
	 * out of step with the CDN, and a stamp must not overrule that.
	 *
	 * A path with no row is simply absent — the caller then hashes it, which is what a new
	 * file needs anyway.
	 *
	 * @param string[] $rel_paths
	 * @return array<string,array{size:int,mtime:int,content_hash:string,sync_status:string}>
	 */
	public function stat_by_rel_paths( array $rel_paths ): array {
		$rows = $this->rows_by_rel_path( $rel_paths, '`size`, `mtime`, `content_hash`, `sync_status`' );

		return array_map(
			static function ( array $row ): array {
				return array(
					'size'         => (int) $row['size'],
					'mtime'        => (int) $row['mtime'],
					'content_hash' => (string) $row['content_hash'],
					'sync_status'  => (string) $row['sync_status'],
				);
			},
			$rows
		);
	}

	/**
	 * Chunked `rel_path_hash IN (…)` read, keyed back by the caller's own path spelling.
	 *
	 * Always matched on `rel_path_hash` (`uniq_rel_path_hash`, fixed-width `char(32)`),
	 * never the `varchar(1024)` `rel_path` — that is what keeps these point lookups on a
	 * hot public path. Building the hash → path map here also collapses duplicates before
	 * they reach the `IN (…)` list.
	 *
	 * @param string[]     $rel_paths
	 * @param string       $columns        Backticked column list to select alongside the hash.
	 * @param string       $predicate      Extra WHERE term with placeholders, ANDed in.
	 * @param array<mixed> $predicate_args Values for `$predicate`, bound before the hashes.
	 * @return array<string,array<string,mixed>>
	 * @phpstan-param literal-string $columns
	 * @phpstan-param literal-string $predicate
	 */
	private function rows_by_rel_path( array $rel_paths, string $columns, string $predicate = '', array $predicate_args = array() ): array {
		global $wpdb;

		$by_hash = array();
		foreach ( $rel_paths as $rel_path ) {
			if ( '' !== $rel_path ) {
				$by_hash[ md5( $rel_path ) ] = $rel_path;
			}
		}

		if ( empty( $by_hash ) ) {
			return array();
		}

		$where  = '' === $predicate ? '' : $predicate . ' AND ';
		$result = array();

		foreach ( array_chunk( $by_hash, self::UPDATE_CHUNK_SIZE, true ) as $chunk ) {
			$hashes       = array_keys( $chunk );
			$placeholders = implode( ', ', array_fill( 0, count( $hashes ), '%s' ) );

			$rows = $wpdb->get_results(
				Sql::prepare(
					'SELECT `rel_path_hash`, ' . $columns . ' FROM %i WHERE ' . $where . '`rel_path_hash` IN ( ' . $placeholders . ' )',
					array_merge( array( CdnFile::table() ), $predicate_args, $hashes )
				),
				ARRAY_A
			);

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$hash = (string) ( $row['rel_path_hash'] ?? '' );
				if ( isset( $chunk[ $hash ] ) ) {
					$result[ $chunk[ $hash ] ] = $row;
				}
			}
		}

		return $result;
	}

	/**
	 * Every `synced` core file's `rel_path_hash`, mapped to the `content_hash` its object
	 * key is versioned by.
	 *
	 * Core arrives one URL at a time — `includes_url()` per script module during
	 * registry bootstrap — so there is no group to batch and the set is held whole
	 * instead. Only `source = 'core'`: it is bounded by the install, `uploads` is
	 * not. Read once per render and never cached — an upgrade moves every core row
	 * to `modified` at once.
	 *
	 * @return array<string,string> `rel_path_hash` => `content_hash`.
	 */
	public function synced_core_hashes(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `rel_path_hash`, `content_hash` FROM %i WHERE `sync_status` = %s AND `source` = %s',
				CdnFile::table(),
				CdnFile::STATUS_SYNCED,
				CdnFile::SOURCE_CORE
			),
			ARRAY_A
		);

		$hashes = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$hashes[ (string) $row['rel_path_hash'] ] = (string) $row['content_hash'];
		}

		return $hashes;
	}

	/**
	 * Moves every `synced` row under these ABSPATH-relative directory prefixes to
	 * `modified` — "the remote copy may be stale, serve the origin until it is re-pushed".
	 *
	 * The one write here that does not know what actually changed. A plugin, theme or core
	 * update replaces `.css`/`.js` without touching the media hooks, so those rows kept
	 * saying `synced` with the previous hash while {@see self::filter_synced_rel_paths()}
	 * pointed public URLs at a CDN copy of the *old* file — indefinitely with auto-sync
	 * off. `modified` is already the state for "changed, not re-pushed yet", so an upgrade
	 * enters it rather than inventing a new one.
	 *
	 * An `origin` row moves too: it was kept on the origin for the bytes the update replaced,
	 * so the push checks the new ones. It has no `synced_hash`, so the scan cannot return it
	 * to `synced`.
	 *
	 * Status-blind about the rest: `pending`/`failed` already need an upload, `deleted` is
	 * the reconciler's business. Nothing is re-uploaded needlessly — the next scan
	 * re-hashes the subtree and {@see self::upsert_batch()} returns any file still
	 * matching the pushed copy straight to `synced`.
	 *
	 * `LIKE` on `rel_path` is the one query here that cannot use `rel_path_hash` — a
	 * subtree has no hash. It costs a scan of a table bounded by the tracked file count,
	 * on an operator-triggered event, never on a request path.
	 *
	 * @param string[] $prefixes Directory paths relative to ABSPATH, no trailing slash
	 *                           (e.g. `wp-content/plugins/woocommerce`).
	 * @return int Rows moved to `modified`.
	 */
	public function mark_synced_as_modified_under( array $prefixes ): int {
		global $wpdb;

		$conditions = array();
		$args       = array( CdnFile::table(), CdnFile::STATUS_MODIFIED, current_time( 'mysql', true ) );

		foreach ( $prefixes as $prefix ) {
			$prefix = trim( (string) $prefix, '/' );
			if ( '' === $prefix ) {
				continue;
			}

			$conditions[] = '`rel_path` LIKE %s';
			$args[]       = $wpdb->esc_like( $prefix . '/' ) . '%';
		}

		if ( empty( $conditions ) ) {
			return 0;
		}

		$args[] = CdnFile::STATUS_SYNCED;
		$args[] = CdnFile::STATUS_UPLOADED;
		$args[] = CdnFile::STATUS_ORIGIN;

		// `uploaded` too: its confirmation would otherwise mark the pre-upgrade copy
		// `synced` before any scan saw the new bytes.
		$updated = $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `sync_status` = %s, `updated_at` = %s WHERE ( '
				. implode( ' OR ', $conditions )
				. ' ) AND `sync_status` IN ( %s, %s, %s )',
				$args
			)
		);

		return false === $updated ? 0 : (int) $updated;
	}

	/**
	 * Re-upload the stylesheets under `$under` (all of them when empty) and outside
	 * `$except`, because the origin their references were rewritten against changed
	 * ({@see \Durabl\Plugin\Service\CdnCssOrigins}).
	 *
	 * Unlike {@see self::mark_synced_as_modified_under()} the file did not change, so
	 * `synced_hash` is cleared too: otherwise the next scan would find the content still
	 * equal to the pushed copy and return the row to `synced` with the old bytes on the
	 * storage. That is done for every live status, since a `modified` or `failed` row
	 * reverted to its pushed content would take the same way back. Only `synced` and
	 * `uploaded` move to `modified`; the others need an upload already.
	 *
	 * A row uploaded before keys were versioned has an empty `remote_key` and its object
	 * at `rel_path` ({@see \Durabl\Plugin\Service\CdnSyncService} `replaced_key()`): that
	 * key is written down before `synced_hash`, the half of the test that found it, is
	 * cleared — MySQL assigns left to right.
	 *
	 * @param string[] $under  Directory paths relative to ABSPATH, no trailing slash.
	 * @param string[] $except Directory paths relative to ABSPATH, no trailing slash.
	 * @return int Rows changed.
	 */
	public function mark_stylesheets_for_reupload( array $under, array $except ): int {
		global $wpdb;

		$args = array( CdnFile::table(), CdnFile::STATUS_SYNCED, CdnFile::STATUS_UPLOADED, CdnFile::STATUS_MODIFIED, current_time( 'mysql', true ), '%.css', CdnFile::STATUS_DELETED );

		$include = array();
		foreach ( $under as $prefix ) {
			$include[] = '`rel_path` LIKE %s';
			$args[]    = $wpdb->esc_like( trim( (string) $prefix, '/' ) . '/' ) . '%';
		}

		$exclude = array();
		foreach ( $except as $prefix ) {
			$exclude[] = '`rel_path` NOT LIKE %s';
			$args[]    = $wpdb->esc_like( trim( (string) $prefix, '/' ) . '/' ) . '%';
		}

		$where = '`rel_path` LIKE %s AND `sync_status` <> %s'
			. ( empty( $include ) ? '' : ' AND ( ' . implode( ' OR ', $include ) . ' )' )
			. ( empty( $exclude ) ? '' : ' AND ' . implode( ' AND ', $exclude ) );

		$updated = $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `remote_key` = IF(`remote_key` = '' AND `synced_hash` <> '', `rel_path`, `remote_key`),"
				. ' `sync_status` = IF(`sync_status` IN ( %s, %s ), %s, `sync_status`),'
				. " `synced_hash` = '', `updated_at` = %s WHERE " . $where,
				$args
			)
		);

		return false === $updated ? 0 : (int) $updated;
	}

	/**
	 * Reconciles files that vanished from disk after a full scan walk: rows not
	 * stamped with `$token` are either hard-deleted (if still `pending`/`failed`/`origin` —
	 * nothing on the storage to remove) or moved to `deleted` (if `synced`/
	 * `modified` — the CDN copy must be removed). Rows already `deleted` are left
	 * untouched. Call ONLY after a complete walk, or live files get culled.
	 *
	 * One walk covers the whole install, so the sweep does too: the scan indexes every
	 * static file for the one storage every blog is served from, and "not stamped with
	 * this token" therefore means "gone from disk" without qualification. It used to be
	 * scoped to the blogs a walk covered, back when a subsite's uploads were only walked
	 * while that blog had delivery on — an unscoped sweep then read the shared tree and
	 * every other blog's media as vanished. Nothing narrows a walk any more (see
	 * {@see \Durabl\Plugin\Service\CdnFileInventoryService::walk()}), so nothing
	 * narrows this.
	 *
	 * Still call it ONLY after a **complete** walk — an unreadable directory is the one
	 * remaining way for a live file to look missing, and the caller's `$complete` flag is
	 * what guards that.
	 */
	public function mark_missing_as_deleted( string $token ): void {
		while ( $this->mark_missing_batch( $token, self::RECONCILE_BATCH_SIZE ) > 0 ) {
			continue;
		}
	}

	/**
	 * One bounded slice of {@see self::mark_missing_as_deleted()}: at most `$limit` rows
	 * dropped and at most `$limit` rows moved to `deleted`. Answers how many rows the two
	 * statements touched, so `0` means nothing missing is left.
	 *
	 * The background scan calls it under its step budget, a batch at a time. One
	 * statement over every vanished row is what a cleared-out media library turned into:
	 * a million-row `DELETE` that outlives the step's wall clock while it locks the table.
	 * Each batch is complete on its own, so a step killed between two batches leaves
	 * nothing to undo — the next step simply finds fewer rows.
	 */
	public function mark_missing_batch( string $token, int $limit ): int {
		return $this->remove( '`last_scan_token` <> %s', array( $token ), max( 1, $limit ) );
	}

	/**
	 * The two-statement retirement rule, shared by everything that takes rows out.
	 *
	 * `pending`/`failed` never reached the storage and `origin` holds no object on it, so
	 * there is nothing to remove and the row simply goes. `synced`/`modified`/`uploaded` have an object up there, so the row becomes
	 * `deleted` and the push's delete phase owns the rest. Rows already `deleted` are
	 * left alone — they are already queued.
	 *
	 * `$where` is assembled from this class's own fragments and placeholders; it is never
	 * built from caller input.
	 *
	 * @param string           $where Predicate for both statements, with placeholders.
	 * @param array<int,mixed> $args  Values those placeholders bind.
	 * @param int              $limit Rows each statement may touch.
	 * @phpstan-param literal-string $where
	 * @return int Rows the two statements touched.
	 */
	private function remove( string $where, array $args, int $limit ): int {
		global $wpdb;

		$table = CdnFile::table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is this class's own fragment; every value in it is a placeholder bound from $args.
		$deleted = $wpdb->query(
			Sql::prepare(
				"DELETE FROM %i WHERE {$where} AND `sync_status` IN ('pending', 'failed', 'origin') LIMIT %d",
				array_merge( array( $table ), $args, array( $limit ) )
			)
		);

		$retired = $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `sync_status` = 'deleted', `updated_at` = %s WHERE {$where} AND `sync_status` IN ('synced', 'modified', 'uploaded') LIMIT %d",
				array_merge( array( $table, current_time( 'mysql', true ) ), $args, array( $limit ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// A failed statement is not "nothing left": answering 0 would end a reconcile
		// with vanished rows still live.
		if ( false === $deleted || false === $retired ) {
			throw new \RuntimeException( 'CDN reconcile statement failed.' );
		}

		return (int) $deleted + (int) $retired;
	}

	/**
	 * Marks the given ABSPATH-relative paths as removed — the real-time delete
	 * hook. Same rule as {@see self::mark_missing_as_deleted()}: `pending`/`failed`/`origin`
	 * rows are hard-deleted, `synced`/`modified`/`uploaded` become `deleted`.
	 *
	 * @param string[] $rel_paths
	 */
	public function mark_deleted_by_rel_paths( array $rel_paths ): void {
		global $wpdb;

		if ( empty( $rel_paths ) ) {
			return;
		}

		$table = CdnFile::table();
		$now   = current_time( 'mysql', true );

		foreach ( array_chunk( $rel_paths, self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$hashes       = array_map( 'md5', $chunk );
			$placeholders = implode( ', ', array_fill( 0, count( $hashes ), '%s' ) );

			$wpdb->query(
				Sql::prepare(
					"DELETE FROM %i WHERE `sync_status` IN ('pending', 'failed', 'origin') AND `rel_path_hash` IN ( " . $placeholders . ' )',
					array_merge( array( $table ), $hashes )
				)
			);

			$wpdb->query(
				Sql::prepare(
					"UPDATE %i SET `sync_status` = 'deleted', `updated_at` = %s WHERE `sync_status` IN ('synced', 'modified', 'uploaded') AND `rel_path_hash` IN ( " . $placeholders . ' )',
					array_merge( array( $table, $now ), $hashes )
				)
			);
		}
	}

	/**
	 * Take a file the scanner deleted or repaired out of delivery: a `synced`, `uploaded`,
	 * `modified`, `pending` or `failed` row becomes `$status` (`deleted` or `modified`) with its
	 * attempts and `synced_hash` cleared, so the next push neither skips it nor links to the old
	 * bytes. A `pending` row is included because an upload may be in flight for it.
	 *
	 * With `$content_hash` (a repair) the row's hash moves to the bytes now on disk. That is what
	 * makes a push that read the row before the repair lose its commit
	 * ({@see self::mark_uploaded_batch()} pins the hash it read), so the old, infected bytes
	 * cannot be marked `uploaded` under a new key afterwards. A `deleted` row loses the commit
	 * by its status.
	 *
	 * A repair also reaches an `origin` row, whose verdict was about the bytes the repair
	 * replaced. A deletion leaves it alone: it has no object for the delete phase to remove,
	 * and the reconcile drops the row once the file is gone.
	 *
	 * @param string      $status       {@see CdnFile::STATUS_DELETED} or {@see CdnFile::STATUS_MODIFIED}.
	 * @param string|(callable(): ?string)|null $content_hash MD5 of the file as it is now; null leaves the stored
	 *                                          hash. A callable is called only when the row exists, so a file
	 *                                          the table does not track is never hashed.
	 * @return string|null The key the object was stored under before (the path itself for a row
	 *                     uploaded before keys were versioned), null when nothing was on the storage.
	 */
	public function quarantine_by_rel_path_hash( string $hash, string $status, $content_hash = null ): ?string {
		global $wpdb;

		$table = CdnFile::table();
		$row   = $wpdb->get_row(
			Sql::prepare( 'SELECT `rel_path`, `remote_key`, `synced_hash` FROM %i WHERE `rel_path_hash` = %s', $table, $hash ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}

		if ( is_callable( $content_hash ) ) {
			$content_hash = $content_hash();
		}

		$hash_sql  = null !== $content_hash && '' !== $content_hash ? ', `content_hash` = %s' : '';
		$hash_args = '' !== $hash_sql ? array( $content_hash ) : array();
		$statuses  = CdnFile::STATUS_MODIFIED === $status
			? "'synced', 'uploaded', 'modified', 'pending', 'failed', 'origin'"
			: "'synced', 'uploaded', 'modified', 'pending', 'failed'";

		$wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `sync_status` = %s, `attempts` = 0, `synced_hash` = ''" . $hash_sql . ', `updated_at` = %s WHERE `rel_path_hash` = %s AND `sync_status` IN ( ' . $statuses . ' )',
				array_merge( array( $table, $status ), $hash_args, array( current_time( 'mysql', true ), $hash ) )
			)
		);

		if ( '' !== (string) $row['remote_key'] ) {
			return (string) $row['remote_key'];
		}

		return '' !== (string) $row['synced_hash'] ? (string) $row['rel_path'] : null;
	}

	/**
	 * Which of these `rel_path_hash` values have an open malware finding: a `new` malware issue
	 * of the latest complete scan run, or an `active` incremental finding that no ignore rule
	 * hides. An `ignored` finding is the administrator's decision and does not count; a
	 * closed one (repaired, deleted, resolved) no longer does. The same rule keeps such a file
	 * out of {@see self::page_pending_uploads()}.
	 *
	 * Fails open on a database error, after logging it: the caller only uses the answer to
	 * quarantine rows already uploaded, while the upload selection itself fails closed.
	 *
	 * @param string[] $hashes
	 * @return string[] The subset of `$hashes` with an open finding.
	 */
	public function has_open_malware( array $hashes ): array {
		global $wpdb;

		$open = array();
		foreach ( array_chunk( array_values( array_unique( $hashes ) ), self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$in   = 'IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ' )';
			$rows = $wpdb->get_col(
				Sql::prepare(
					'SELECT i.`rel_path_hash` ' . self::ISSUE_OPEN_FROM . ' ' . $in . ' UNION SELECT f.`rel_path_hash` ' . self::FINDING_OPEN_FROM . ' ' . $in,
					array_merge( self::open_malware_tables(), $chunk, self::open_malware_tables( true ), $chunk )
				)
			);

			if ( ! is_array( $rows ) ) {
				Logger::log_error( 'CDN: the open malware findings could not be read.', array( 'message' => (string) $wpdb->last_error ) );
				continue;
			}
			$open = array_merge( $open, array_map( 'strval', $rows ) );
		}

		return array_values( array_unique( $open ) );
	}

	/**
	 * Of these paths, those whose row is on the storage or on its way there (`synced`,
	 * `uploaded`): the rows an open finding must take back out.
	 *
	 * @param string[] $rel_paths
	 * @return string[]
	 */
	public function delivered_rel_paths( array $rel_paths ): array {
		return array_keys(
			$this->rows_by_rel_path(
				$rel_paths,
				'`id`',
				'`sync_status` IN ( %s, %s )',
				array( CdnFile::STATUS_SYNCED, CdnFile::STATUS_UPLOADED )
			)
		);
	}

	/**
	 * One page of `synced` and `uploaded` files, keyset-paginated like
	 * {@see self::page_pending_uploads()} and not filtered by findings.
	 *
	 * @return CdnFile[]
	 */
	public function page_delivered( int $after_id, int $limit ): array {
		return $this->select_page( array( CdnFile::STATUS_SYNCED, CdnFile::STATUS_UPLOADED ), $after_id, $limit, null, null, false );
	}

	/**
	 * Tables of {@see self::ISSUE_OPEN_FROM} (`$findings` false) or {@see self::FINDING_OPEN_FROM}
	 * (true), in placeholder order.
	 *
	 * @return string[]
	 */
	private static function open_malware_tables( bool $findings = false ): array {
		return $findings
			? array( ScanIncrementalFinding::table(), ScanIssue::table() )
			: array( ScanIssue::table(), ScanRun::table() );
	}

	/**
	 * Upserts a single file — the real-time add/update hook. Does not touch the
	 * scan token (the file is on disk, so the next full scan re-stamps it).
	 *
	 * @param array{rel_path:string,content_hash:string,size:int,mtime:int,source:string} $row
	 */
	public function upsert_one( array $row ): void {
		// The scan token is irrelevant for a live single-file update; reuse the
		// batch path with an empty token (never used for reconciliation here).
		$this->upsert_batch( '', array( $row ) );
	}

	/**
	 * One page of files awaiting upload to the CDN — `pending` (new), `modified`
	 * (changed since last sync) and `failed` (a previous upload attempt errored),
	 * ids strictly greater than `$after_id`, ordered by id. Keyset-paginated so the
	 * sync never loads the whole table. `failed` is included so a full refresh
	 * re-attempts stuck files.
	 *
	 * With `$cap_failed_attempts`, rows that reached {@see self::MAX_SYNC_ATTEMPTS} are
	 * excluded — the *automatic* push passes it so a file the target permanently rejects
	 * stops being re-uploaded, while a manual refresh still retries everything. The cap
	 * only ever drops `failed` rows; `pending`/`modified` carry `attempts` = 0.
	 *
	 * With `$failed_since` (a UTC `Y-m-d H:i:s`, the start of the run asking), a row that
	 * turned `failed` at or after it is left out: it already had its attempt in this run,
	 * and a file whose transfer kills PHP would otherwise be picked again by every step
	 * that resumes behind it.
	 *
	 * @return CdnFile[]
	 */
	public function page_pending_uploads( int $after_id, int $limit, bool $cap_failed_attempts = false, ?string $failed_since = null ): array {
		return $this->select_page(
			array( CdnFile::STATUS_PENDING, CdnFile::STATUS_MODIFIED, CdnFile::STATUS_FAILED ),
			$after_id,
			$limit,
			$cap_failed_attempts ? self::MAX_SYNC_ATTEMPTS : null,
			$failed_since
		);
	}

	/**
	 * One page of `failed` files that still have attempt budget left, for the bounded
	 * re-transfer cycle. Same keyset pagination as {@see self::page_pending_uploads()},
	 * scoped to the stuck files the automatic cycle should still retry — past
	 * {@see self::MAX_SYNC_ATTEMPTS} only an explicit full refresh re-attempts them.
	 * `$failed_since` as in {@see self::page_pending_uploads()}.
	 *
	 * @return CdnFile[]
	 */
	public function page_failed( int $after_id, int $limit, ?string $failed_since = null ): array {
		return $this->select_page( array( CdnFile::STATUS_FAILED ), $after_id, $limit, self::MAX_SYNC_ATTEMPTS, $failed_since );
	}

	/**
	 * Count of `failed` files that still have attempt budget left — the re-transfer tick
	 * arms a cycle only when this is non-zero, so it self-suspends once every remaining
	 * failure is permanently stuck. Those still count toward the UI's failed total via
	 * {@see self::count_by_status()}.
	 */
	public function count_failed(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			Sql::prepare(
				"SELECT COUNT(*) FROM %i WHERE `sync_status` = 'failed' AND `attempts` < %d",
				CdnFile::table(),
				self::MAX_SYNC_ATTEMPTS
			)
		);
	}

	/**
	 * One page of files awaiting removal from the CDN — `deleted`. Same keyset
	 * pagination as {@see self::page_pending_uploads()} and not filtered by findings:
	 * an infected file must leave the storage too.
	 *
	 * @return CdnFile[]
	 */
	public function page_pending_deletions( int $after_id, int $limit ): array {
		return $this->select_page( array( CdnFile::STATUS_DELETED ), $after_id, $limit, null, null, false );
	}

	/**
	 * Row counts grouped by sync_status (missing statuses report 0).
	 *
	 * Network-wide, and every caller wants it that way: there is one CDN storage for
	 * the installation, so these counts describe that storage rather than any one blog.
	 * The push needs every row or it reports "nothing to do" while another blog's files
	 * sit pending, and the only screen that shows them is the network admin's. Ownership
	 * stays on the row — it decides what a deleted blog takes with it and what the scan's
	 * sweep may retire — it just never narrows a count.
	 *
	 * @return array<string,int>
	 */
	public function count_by_status(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare( 'SELECT `sync_status`, COUNT(*) AS `c` FROM %i GROUP BY `sync_status`', CdnFile::table() ),
			ARRAY_A
		);

		$counts = array(
			CdnFile::STATUS_PENDING  => 0,
			CdnFile::STATUS_UPLOADED => 0,
			CdnFile::STATUS_SYNCED   => 0,
			CdnFile::STATUS_MODIFIED => 0,
			CdnFile::STATUS_FAILED   => 0,
			CdnFile::STATUS_DELETED  => 0,
			CdnFile::STATUS_ORIGIN   => 0,
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['sync_status'] ] = (int) $row['c'];
		}

		return $counts;
	}

	/**
	 * Per-source breakdown for the Control-tab table navigation: how many files
	 * each origin ({@see CdnFile} `SOURCE_*` — uploads/theme/plugin/core/content)
	 * contributes, and their on-disk bytes, within the given (already-built) WHERE
	 * scope. `files` counts every row in scope; `bytes` excludes `deleted` rows
	 * (mirrors {@see self::total_bytes()}). Only sources actually present are
	 * returned, ordered most-files-first so the largest origins lead. Feeds the
	 * Control-tab filter chips via {@see self::paginate()}.
	 *
	 * @param string       $where_sql Pre-built ` WHERE …` clause (or '') — status/search scope only.
	 * @param array<mixed> $args      Bound values for the placeholders in `$where_sql`.
	 * @return array<int,array{source:string,files:int,bytes:int}>
	 * @phpstan-param literal-string $where_sql
	 */
	private function source_breakdown( string $where_sql, array $args ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				"SELECT `source`, COUNT(*) AS `files`, COALESCE(SUM(IF(`sync_status` <> 'deleted', `size`, 0)), 0) AS `bytes`"
				. ' FROM %i' . $where_sql . ' GROUP BY `source` ORDER BY `files` DESC',
				array_merge( array( CdnFile::table() ), $args )
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'source' => (string) $row['source'],
					'files'  => (int) $row['files'],
					'bytes'  => (int) $row['bytes'],
				);
			},
			$rows
		);
	}

	/**
	 * Total bytes of the files currently tracked on disk. `deleted` rows are
	 * excluded — they no longer occupy storage, they are only awaiting a remote
	 * removal — so this reflects the actual on-disk footprint the CDN would hold.
	 */
	public function total_bytes(): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			Sql::prepare(
				"SELECT COALESCE(SUM(`size`), 0) FROM %i WHERE `sync_status` <> 'deleted'",
				CdnFile::table()
			)
		);
	}

	/**
	 * A page of tracked files for the Control-tab table, filtered/searched/sorted
	 * and shaped to the REST wire contract ({@see self::to_wire()}).
	 *
	 * The `by_source` breakdown is computed over the **status/type/search scope
	 * only** — deliberately ignoring the `source` selection — so the Control-tab
	 * filter chips show every origin in the current status/type/search view and
	 * keep their counts when one source is picked (only the list itself narrows).
	 * Summing its `files` gives the scope total the header/`All` chip show.
	 *
	 * @param array{page:int,per_page:int,status:string,source:string,extensions?:string[],search:string,order_by:string,order:string} $params
	 * @return array{items:array<int,array<string,mixed>>,total:int,by_source:array<int,array{source:string,files:int,bytes:int}>}
	 */
	public function paginate( array $params ): array {
		global $wpdb;

		$table = CdnFile::table();

		// ── WHERE ───────────────────────────────────────────────────────────
		// Scope = status + file type + search (shared by the list, its total, and
		// the per-source breakdown). The `source` selection narrows only the list.
		$scope_where = array();
		$scope_args  = array();

		$status = (string) ( $params['status'] ?? '' );
		if ( '' !== $status ) {
			$scope_where[] = '`sync_status` = %s';
			$scope_args[]  = $status;
		}

		// File-type filter: rows whose `rel_path` ends in one of the resolved
		// extensions (the service maps the category → extension list). The
		// extensions are our own constants, but they still bind as values; the
		// default collation is case-insensitive, matching the scan's lower-cased
		// extension gate.
		$extensions = array_values(
			array_filter(
				(array) ( $params['extensions'] ?? array() ),
				static function ( $value ): bool {
					return ! empty( $value );
				}
			)
		);
		if ( ! empty( $extensions ) ) {
			$ext_clauses = array();
			foreach ( $extensions as $ext ) {
				$ext_clauses[] = '`rel_path` LIKE %s';
				$scope_args[]  = '%.' . $wpdb->esc_like( (string) $ext );
			}
			$scope_where[] = '( ' . implode( ' OR ', $ext_clauses ) . ' )';
		}

		$search = trim( (string) ( $params['search'] ?? '' ) );
		if ( '' !== $search ) {
			$scope_where[] = '`rel_path` LIKE %s';
			$scope_args[]  = '%' . $wpdb->esc_like( $search ) . '%';
		}

		$scope_sql = empty( $scope_where ) ? '' : ' WHERE ' . implode( ' AND ', $scope_where );
		$by_source = $this->source_breakdown( $scope_sql, $scope_args );

		$where = $scope_where;
		$args  = $scope_args;

		$source = (string) ( $params['source'] ?? '' );
		if ( '' !== $source ) {
			$where[] = '`source` = %s';
			$args[]  = $source;
		}

		$where_sql = empty( $where ) ? '' : ' WHERE ' . implode( ' AND ', $where );

		// ── ORDER — column comes from the whitelist, direction is normalized to a
		// literal, so neither is ever raw request input. With no explicit sort,
		// files awaiting a CDN action lead and `synced` trails ({@see self::STATUS_ORDER}).
		$order_by  = (string) ( $params['order_by'] ?? '' );
		$order_dir = 'desc' === strtolower( (string) ( $params['order'] ?? 'asc' ) ) ? 'DESC' : 'ASC';
		$order_sql = isset( self::SORT_COLUMNS[ $order_by ] )
			? '`' . self::SORT_COLUMNS[ $order_by ] . '` ' . $order_dir . ', `id` ASC'
			: self::status_priority_order_sql();

		$total = (int) $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(*) FROM %i' . $where_sql,
				array_merge( array( $table ), $args )
			)
		);

		$per_page = max( 1, (int) ( $params['per_page'] ?? 25 ) );
		$page     = max( 1, (int) ( $params['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `rel_path`, `size`, `sync_status`, `source`, `updated_at` FROM %i'
				. $where_sql
				. ' ORDER BY ' . $order_sql
				. ' LIMIT %d OFFSET %d',
				array_merge( array( $table ), $args, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		return array(
			'items'     => is_array( $rows ) ? array_map( array( $this, 'to_wire' ), $rows ) : array(),
			'total'     => $total,
			'by_source' => $by_source,
		);
	}

	/**
	 * Default ORDER BY: a CASE over `sync_status` that ranks {@see self::STATUS_ORDER}
	 * (action-needed statuses first, `synced` last), tie-broken by `id`. The status
	 * literals are our own constants, so they are inlined safely — no request input
	 * reaches the SQL.
	 *
	 * @phpstan-return literal-string
	 */
	private static function status_priority_order_sql(): string {
		$cases = '';
		foreach ( self::STATUS_ORDER as $rank => $status ) {
			$cases .= " WHEN '" . $status . "' THEN " . $rank;
		}

		return '(CASE `sync_status`' . $cases . ' ELSE ' . count( self::STATUS_ORDER ) . ' END) ASC, `id` ASC';
	}

	/**
	 * Marks files as uploaded: the bytes are on the storage under `remote_key`, and the
	 * status becomes `uploaded` until the data centers confirm a refresh
	 * ({@see self::confirm_uploaded_before()}). Called by the CDN push once the transfer
	 * landed. `synced_hash` is cleared rather than advanced: it names the copy the edge
	 * serves, and until the confirmation no copy of this file is known to be served — a
	 * scan finding the content back at an older version must schedule an upload of it,
	 * not declare it `synced` against an object already retired.
	 *
	 * **Conditional on the content the uploader actually sent**, which is the whole point
	 * of the signature. The push reads a page of rows and uploads them one by one, seconds
	 * to minutes later, and `content_hash` can move in that window (a manual scan, a media
	 * hook, an upgrade invalidation). Written unconditionally, this recorded a
	 * `synced_hash` the CDN never received, and since the row also went `synced` the
	 * rewriter served that stale copy with **no later scan able to notice** — disk still
	 * matches `content_hash`, so nothing moves the row again. Pinning each row to the hash
	 * it was read with leaves a moved row queued for the next run instead: one redundant
	 * upload, against a permanently stale asset. The confirmation copies `content_hash`
	 * into `synced_hash`, which is the hash this guard pinned.
	 *
	 * `remote_key` is recorded in the same write — the key carries a content fingerprint
	 * ({@see \Durabl\Plugin\Tools\Cdn\CdnObjectKey}), so a later change uploads to a
	 * *different* key and has to delete this one. It comes from the caller rather than
	 * being re-derived, so the stored key is provably the one written to.
	 *
	 * `remote_md5`, the MD5 of the bytes sent (the rewritten body for a stylesheet), goes in
	 * the same write: the changes feed compares the storage's MD5 of the key with it to tell
	 * the plugin's own upload from an outside overwrite. An absent value stores `NULL`.
	 *
	 * A `deleted` row never commits: the scanner removed the file after the push read it, and
	 * a late `uploaded` would put its bytes back in delivery
	 * ({@see \Durabl\Plugin\Service\CdnScannerBridge}). A repair moves `content_hash` instead.
	 *
	 * Returns the ids the guard let through: retiring the replaced object is only right for
	 * a row really committed against the new key.
	 *
	 * @param array<int,array{id:int,content_hash:string,remote_key:string,remote_md5?:string|null}> $commits One entry
	 *        per pushed file: the row's id, the `content_hash` it was read with, the
	 *        storage key the bytes went to and the MD5 of those bytes.
	 * @return int[] ids that reached `uploaded`.
	 */
	public function mark_uploaded_batch( array $commits ): array {
		global $wpdb;

		$rows = array();
		foreach ( $commits as $commit ) {
			$id = (int) ( $commit['id'] ?? 0 );
			if ( $id > 0 ) {
				$rows[] = array(
					'id'           => $id,
					'content_hash' => (string) ( $commit['content_hash'] ?? '' ),
					'remote_key'   => (string) ( $commit['remote_key'] ?? '' ),
					'remote_md5'   => (string) ( $commit['remote_md5'] ?? '' ),
				);
			}
		}

		if ( empty( $rows ) ) {
			return array();
		}

		$table     = CdnFile::table();
		$now       = current_time( 'mysql', true );
		$committed = array();

		foreach ( array_chunk( $rows, self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			// `remote_key` differs per row, so it is assigned through a CASE over the id
			// while the guard stays in the WHERE. Both halves are placeholders.
			$cases     = '';
			$md5_cases = '';
			$clauses   = array();
			$args      = array( $table );

			foreach ( $chunk as $row ) {
				$cases .= ' WHEN %d THEN %s';
				$args[] = $row['id'];
				$args[] = $row['remote_key'];
			}
			foreach ( $chunk as $row ) {
				$md5_cases .= ' WHEN %d THEN %s';
				$args[]     = $row['id'];
				$args[]     = $row['remote_md5'];
			}

			$args[] = $now;

			// One OR-ed pair per row rather than a `(id, content_hash) IN (…)` row
			// constructor: MySQL before 8.0.16 cannot range-optimise that form, so it
			// would turn every flush into a full table scan. Each term here is a
			// primary-key equality on both engines.
			$guard_args = array();
			foreach ( $chunk as $row ) {
				$clauses[]    = "( `id` = %d AND `content_hash` = %s AND `sync_status` <> 'deleted' )";
				$guard_args[] = $row['id'];
				$guard_args[] = $row['content_hash'];
			}

			$guard = implode( ' OR ', $clauses );

			$wpdb->query(
				Sql::prepare(
					"UPDATE %i SET `sync_status` = 'uploaded', `synced_hash` = '', `attempts` = 0,"
					. ' `remote_key` = CASE `id`' . $cases . ' ELSE `remote_key` END,'
					. ' `remote_md5` = NULLIF( CASE `id`' . $md5_cases . " ELSE `remote_md5` END, '' ),"
					. ' `updated_at` = %s WHERE ' . $guard,
					array_merge( $args, $guard_args )
				)
			);

			// Re-asked rather than derived from the affected-row count, which reports zero
			// for a row already in the target state. `content_hash` is untouched by the
			// UPDATE, so the same predicate selects exactly the rows it took.
			$ids = $wpdb->get_col(
				Sql::prepare(
					'SELECT `id` FROM %i WHERE ' . $guard,
					array_merge( array( $table ), $guard_args )
				)
			);

			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				$committed[] = (int) $id;
			}
		}

		return $committed;
	}

	/**
	 * Keep pushed files on the origin ({@see CdnFile::STATUS_ORIGIN}) instead of uploading
	 * them. The row forgets its object: the caller retires the key it named.
	 *
	 * Guarded like {@see self::mark_uploaded_batch()}: a row commits only while its
	 * `content_hash` is still the one the push read and checked, and a `deleted` row never
	 * commits. A row whose content moved is left for the next push, which checks the new
	 * content.
	 *
	 * @param array<int,array{id:int,content_hash:string}> $commits
	 * @return int[] ids that reached `origin`.
	 */
	public function mark_origin_batch( array $commits ): array {
		global $wpdb;

		$table     = CdnFile::table();
		$committed = array();

		foreach ( array_chunk( $commits, self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$clauses    = array();
			$guard_args = array();
			foreach ( $chunk as $commit ) {
				$clauses[]    = "( `id` = %d AND `content_hash` = %s AND `sync_status` <> 'deleted' )";
				$guard_args[] = (int) $commit['id'];
				$guard_args[] = (string) $commit['content_hash'];
			}
			$guard = implode( ' OR ', $clauses );

			$wpdb->query(
				Sql::prepare(
					"UPDATE %i SET `sync_status` = 'origin', `synced_hash` = '', `remote_key` = '', `remote_md5` = NULL, `attempts` = 0, `updated_at` = %s WHERE " . $guard,
					array_merge( array( $table, current_time( 'mysql', true ) ), $guard_args )
				)
			);

			$ids = $wpdb->get_col(
				Sql::prepare(
					"SELECT `id` FROM %i WHERE `sync_status` = 'origin' AND ( " . $guard . ' )',
					array_merge( array( $table ), $guard_args )
				)
			);
			foreach ( is_array( $ids ) ? $ids : array() as $id ) {
				$committed[] = (int) $id;
			}
		}

		return $committed;
	}

	/**
	 * The scripts kept on the origin directly in `$folder` (not in its subfolders), as
	 * paths relative to `ABSPATH`. Read by status first, so the scan covers the few
	 * `origin` rows, not the table.
	 *
	 * @param string $folder A folder relative to `ABSPATH`, no trailing slash.
	 * @return string[]
	 */
	public function origin_scripts_in_folder( string $folder ): array {
		global $wpdb;

		$paths = $wpdb->get_col(
			Sql::prepare(
				"SELECT `rel_path` FROM %i WHERE `sync_status` = 'origin' AND " . self::FOLDER_SCRIPTS_SQL,
				array_merge( array( CdnFile::table() ), self::folder_scripts_args( $folder ) )
			)
		);

		return array_map( 'strval', is_array( $paths ) ? $paths : array() );
	}

	/**
	 * Keep every script directly in `$folder` on the origin: a script there starts a
	 * worker from a URL ({@see \Durabl\Plugin\Service\CdnOriginScripts}). Rows already
	 * `origin` or `deleted` are left alone.
	 *
	 * Returns the rows moved, read before the move, so that the caller retires the objects
	 * they named: `remote_key`, or `rel_path` for a row uploaded before keys were
	 * versioned (`synced_hash` set, `remote_key` empty).
	 *
	 * @param string $folder A folder relative to `ABSPATH`, no trailing slash.
	 * @return array<int,array{id:int,rel_path:string,remote_key:string,synced_hash:string,sync_status:string}>
	 */
	public function move_folder_scripts_to_origin( string $folder ): array {
		global $wpdb;

		$table = CdnFile::table();
		$rows  = $wpdb->get_results(
			Sql::prepare(
				"SELECT `id`, `rel_path`, `remote_key`, `synced_hash`, `sync_status` FROM %i WHERE `sync_status` NOT IN ('origin', 'deleted') AND " . self::FOLDER_SCRIPTS_SQL,
				array_merge( array( $table ), self::folder_scripts_args( $folder ) )
			),
			ARRAY_A
		);

		$moved = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$moved[] = array(
				'id'          => (int) $row['id'],
				'rel_path'    => (string) $row['rel_path'],
				'remote_key'  => (string) $row['remote_key'],
				'synced_hash' => (string) $row['synced_hash'],
				'sync_status' => (string) $row['sync_status'],
			);
		}

		foreach ( array_chunk( array_column( $moved, 'id' ), self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$wpdb->query(
				Sql::prepare(
					"UPDATE %i SET `sync_status` = 'origin', `synced_hash` = '', `remote_key` = '', `remote_md5` = NULL, `attempts` = 0, `updated_at` = %s WHERE `sync_status` NOT IN ('origin', 'deleted') AND `id` IN ( " . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
					array_merge( array( $table, current_time( 'mysql', true ) ), $chunk )
				)
			);
		}

		return $moved;
	}

	/**
	 * The values {@see self::FOLDER_SCRIPTS_SQL} binds for `$folder`.
	 *
	 * @return string[]
	 */
	private static function folder_scripts_args( string $folder ): array {
		global $wpdb;

		$prefix = '' === $folder ? '' : $wpdb->esc_like( trim( $folder, '/' ) . '/' );

		return array( $prefix . '%', $prefix . '%/%', '%.js', '%.mjs' );
	}

	/**
	 * The `synced` or `uploaded` rows whose object sits at one of these storage keys, keyed by
	 * `remote_key`. A `pending`, `modified` or `failed` row is not here: its upload is still to
	 * come or under way, so the storage's state of its key says nothing about it. An empty
	 * `remote_key` (an object of the legacy layout) never matches.
	 *
	 * @param string[] $keys
	 * @return array<string,array<int,array{id:int,remote_md5:string|null}>>
	 */
	public function open_rows_by_remote_keys( array $keys ): array {
		global $wpdb;

		$result = array();
		foreach ( array_chunk(
			array_values(
				array_filter(
					array_unique( $keys ),
					static function ( string $key ): bool {
						return '' !== $key;
					}
				)
			),
			self::UPDATE_CHUNK_SIZE
		) as $chunk ) {
			$rows = $wpdb->get_results(
				Sql::prepare(
					"SELECT `id`, `remote_key`, `remote_md5` FROM %i WHERE `sync_status` IN ( 'synced', 'uploaded' ) AND `remote_key` IN ( " . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ' )',
					array_merge( array( CdnFile::table() ), $chunk )
				),
				ARRAY_A
			);

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$result[ (string) $row['remote_key'] ][] = array(
					'id'         => (int) $row['id'],
					'remote_md5' => null === $row['remote_md5'] ? null : (string) $row['remote_md5'],
				);
			}
		}

		return $result;
	}

	/**
	 * Take rows whose object was changed outside the plugin back to `modified`, so the URL
	 * rewriter stops pointing at it and the next push uploads the local file. One statement
	 * per chunk. `synced_hash` is cleared: the local file is unchanged, and a scan that
	 * found it equal to the pushed copy would otherwise return the row to `synced`.
	 *
	 * Re-checked in the statement: a row that left `synced`/`uploaded` or moved to another
	 * key since it was read is not touched.
	 *
	 * @param array<int,array{id:int,remote_key:string}> $rows
	 * @return int Rows changed.
	 */
	public function mark_modified_externally( array $rows ): int {
		global $wpdb;

		$changed = 0;
		foreach ( array_chunk( $rows, self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$args    = array( CdnFile::table(), CdnFile::STATUS_MODIFIED, current_time( 'mysql', true ) );
			$clauses = array();
			foreach ( $chunk as $row ) {
				$clauses[] = '( `id` = %d AND `remote_key` = %s )';
				$args[]    = $row['id'];
				$args[]    = $row['remote_key'];
			}

			$updated = $wpdb->query(
				Sql::prepare(
					"UPDATE %i SET `sync_status` = %s, `synced_hash` = '', `attempts` = 0, `updated_at` = %s WHERE `sync_status` IN ( 'synced', 'uploaded' ) AND ( " . implode( ' OR ', $clauses ) . ' )',
					$args
				)
			);
			if ( false === $updated ) {
				throw new \RuntimeException( 'CDN external change statement failed.' );
			}

			$changed += (int) $updated;
		}

		return $changed;
	}

	/**
	 * One page of rows in the given statuses that name an object (`remote_key` set), after
	 * `$after_id`, for the daily reconcile. `$updated_before` (UTC `Y-m-d H:i:s`), when given,
	 * leaves out a row committed since — one the walk of the storage may not have seen yet.
	 *
	 * @param string[] $statuses
	 * @return array<int,array{id:int,rel_path_hash:string,remote_key:string,sync_status:string}>
	 */
	public function page_with_remote_key( array $statuses, int $after_id, int $limit, ?string $updated_before = null ): array {
		global $wpdb;

		if ( array() === $statuses ) {
			return array();
		}

		$args = array_merge( array( CdnFile::table() ), array_values( $statuses ), array( $after_id ) );
		$sql  = 'SELECT `id`, `rel_path_hash`, `remote_key`, `sync_status` FROM %i WHERE `sync_status` IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . " ) AND `remote_key` <> '' AND `id` > %d";
		if ( null !== $updated_before ) {
			$sql   .= ' AND `updated_at` < %s';
			$args[] = $updated_before;
		}
		$args[] = max( 1, $limit );

		$rows = $wpdb->get_results( Sql::prepare( $sql . ' ORDER BY `id` LIMIT %d', $args ), ARRAY_A );

		return array_map(
			static function ( array $row ): array {
				return array(
					'id'            => (int) $row['id'],
					'rel_path_hash' => (string) $row['rel_path_hash'],
					'remote_key'    => (string) $row['remote_key'],
					'sync_status'   => (string) $row['sync_status'],
				);
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Moves every `uploaded` row committed before `$before` (UTC `Y-m-d H:i:s`) to
	 * `synced`: every data center has refreshed from the storage since its bytes went up,
	 * so the edge serves them and the URL rewriter may point at them. `synced_hash`
	 * catches up to `content_hash`, which is the hash the upload was pinned to
	 * ({@see self::mark_uploaded_batch()}) — a row whose content moved since is
	 * `modified` already and is not touched.
	 *
	 * `updated_at` is the upload's commit, which is after its transfer, so a refresh that
	 * started before the bytes landed cannot confirm them. Strictly earlier, at second
	 * resolution, for the same reason.
	 *
	 * @return int Rows confirmed.
	 */
	public function confirm_uploaded_before( string $before ): int {
		global $wpdb;

		$updated = $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `sync_status` = 'synced', `synced_hash` = `content_hash`, `updated_at` = %s WHERE `sync_status` = 'uploaded' AND `updated_at` < %s",
				CdnFile::table(),
				current_time( 'mysql', true ),
				$before
			)
		);

		if ( false === $updated ) {
			throw new \RuntimeException( 'CDN confirmation statement failed.' );
		}

		return (int) $updated;
	}

	/**
	 * When the oldest `uploaded` row was committed (UTC `Y-m-d H:i:s`), or null when none
	 * waits for the edge.
	 */
	public function oldest_uploaded_at(): ?string {
		global $wpdb;

		$value = $wpdb->get_var(
			Sql::prepare(
				"SELECT MIN(`updated_at`) FROM %i WHERE `sync_status` = 'uploaded'",
				CdnFile::table()
			)
		);

		return null === $value ? null : (string) $value;
	}

	/**
	 * The object each of these files points at now, keyed by `rel_path_hash`: its
	 * `remote_key`, or — for a row uploaded before keys were versioned — the plain
	 * `rel_path` its object sits at. A hash with no row, or a row with no object, is absent.
	 *
	 * What the retired-object sweep checks before it deletes, so an object a file points
	 * at again is never removed.
	 *
	 * @param string[] $hashes
	 * @return array<string,string>
	 */
	public function current_keys_by_hash( array $hashes ): array {
		global $wpdb;

		$keys = array();
		foreach ( array_chunk( array_values( array_unique( $hashes ) ), self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$rows = $wpdb->get_results(
				Sql::prepare(
					'SELECT `rel_path_hash`, `rel_path`, `remote_key`, `synced_hash` FROM %i WHERE `rel_path_hash` IN ( '
					. implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ' )',
					array_merge( array( CdnFile::table() ), $chunk )
				),
				ARRAY_A
			);

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( '' !== (string) $row['remote_key'] ) {
					$keys[ (string) $row['rel_path_hash'] ] = (string) $row['remote_key'];
				} elseif ( '' !== (string) $row['synced_hash'] ) {
					$keys[ (string) $row['rel_path_hash'] ] = (string) $row['rel_path'];
				}
			}
		}

		return $keys;
	}

	/**
	 * Marks files as failed to upload: status becomes `failed`, `attempts` is bumped and
	 * `synced_hash` is left untouched (it never caught up, so the file still needs a
	 * push). A `failed` row is re-attempted by the next full refresh and, until it hits
	 * {@see self::MAX_SYNC_ATTEMPTS}, by the bounded re-transfer cycle.
	 *
	 * A row that turned `synced` or `uploaded` meanwhile is left alone: its bytes are on
	 * the storage, so recording a failure would lie about the remote copy and keep the
	 * re-transfer cycle awake over a file with nothing to send.
	 *
	 * @param int[] $ids
	 */
	public function mark_failed_batch( array $ids ): void {
		global $wpdb;

		$ids = array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static function ( int $id ): bool {
					return 0 !== $id;
				}
			)
		);
		if ( empty( $ids ) ) {
			return;
		}

		$table = CdnFile::table();
		$now   = current_time( 'mysql', true );

		foreach ( array_chunk( $ids, self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$wpdb->query(
				Sql::prepare(
					"UPDATE %i SET `sync_status` = 'failed', `attempts` = `attempts` + 1, `updated_at` = %s WHERE `id` IN ( " . $placeholders . ' ) AND `sync_status` NOT IN ( %s, %s )',
					array_merge( array( $table, $now ), $chunk, array( CdnFile::STATUS_SYNCED, CdnFile::STATUS_UPLOADED ) )
				)
			);
		}
	}

	/**
	 * Hard-deletes rows by id — called after a `deleted` file has been removed
	 * from the CDN, so it drops out of the changeset for good.
	 *
	 * Only rows still `deleted` are dropped. A file that reappeared on disk mid-delete-phase
	 * was already moved back to `pending` by whatever noticed it, and dropping the row then
	 * would leave it off the CDN until some later full scan re-added it.
	 *
	 * @param int[] $ids
	 */
	public function delete_rows( array $ids ): void {
		global $wpdb;

		$ids = array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static function ( int $id ): bool {
					return 0 !== $id;
				}
			)
		);
		if ( empty( $ids ) ) {
			return;
		}

		$table = CdnFile::table();

		foreach ( array_chunk( $ids, self::UPDATE_CHUNK_SIZE ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$wpdb->query(
				Sql::prepare(
					'DELETE FROM %i WHERE `id` IN ( ' . $placeholders . ' ) AND `sync_status` = %s',
					array_merge( array( $table ), $chunk, array( CdnFile::STATUS_DELETED ) )
				)
			);
		}
	}

	/**
	 * Resets the whole table's sync state after the upstream CDN storage has been
	 * torn down (delivery disabled or the domain unlinked). The old storage is
	 * gone, so every row's relationship to it is stale:
	 *   - `deleted` rows targeted a remote copy that no longer exists — there is
	 *     nothing to remove on the fresh storage, so they are hard-deleted, and so is
	 *     every retired object ({@see \Durabl\Plugin\Model\CdnRetiredObject});
	 *   - `synced` / `modified` / `failed` / `uploaded` rows must be pushed again from scratch,
	 *     so they go back to `pending` with `synced_hash` cleared.
	 * `pending` rows are already queued for upload and are left untouched. After
	 * this the next sync re-uploads the full on-disk inventory to the new storage,
	 * and {@see \Durabl\Plugin\Service\CdnSettingsService::has_cdn_content()}
	 * reports nothing on the CDN until it lands — so link replacement can never
	 * 404 the front end against an empty new storage.
	 */
	public function reset_sync_state(): void {
		global $wpdb;

		$table = CdnFile::table();

		$wpdb->query(
			Sql::prepare( "DELETE FROM %i WHERE `sync_status` = 'deleted'", $table )
		);

		// The retired objects sat on the old storage too: nothing on the new one to sweep.
		$wpdb->query( Sql::prepare( 'DELETE FROM %i', CdnRetiredObject::table() ) );

		$wpdb->query(
			Sql::prepare(
				// `remote_key` and `remote_md5` go with `synced_hash`: the storage they pointed
				// into is gone, so the row knows of no object anywhere and the next push
				// writes a fresh key.
				"UPDATE %i SET `sync_status` = 'pending', `synced_hash` = '', `remote_key` = '', `remote_md5` = NULL, `attempts` = 0, `updated_at` = %s WHERE `sync_status` IN ('synced', 'modified', 'failed', 'uploaded')",
				$table,
				current_time( 'mysql', true )
			)
		);
	}

	/**
	 * Shapes a raw file row to the Control-table wire contract the frontend reads
	 * (`file_size`, `last_synced_at`) rather than the physical column names.
	 *
	 * There is no dedicated "synced at" column, so `last_synced_at` is only
	 * meaningful once a row has actually been pushed: `synced`/`modified`/`uploaded` rows
	 * surface their `updated_at` (the point they reached that state), while
	 * `pending`/`deleted` — never synced or already gone — report blank, matching
	 * how the UI renders them.
	 *
	 * @param array<string,mixed> $row
	 * @return array{id:int,rel_path:string,file_size:int,sync_status:string,source:string,last_synced_at:string}
	 */
	private function to_wire( array $row ): array {
		$status = (string) $row['sync_status'];
		$synced = in_array( $status, array( CdnFile::STATUS_SYNCED, CdnFile::STATUS_MODIFIED, CdnFile::STATUS_UPLOADED ), true );

		return array(
			'id'             => (int) $row['id'],
			'rel_path'       => (string) $row['rel_path'],
			'file_size'      => (int) $row['size'],
			'sync_status'    => $status,
			'source'         => (string) $row['source'],
			'last_synced_at' => $synced ? (string) $row['updated_at'] : '',
		);
	}

	/**
	 * Hydrates one page of rows whose `sync_status` is in the given set, with id
	 * strictly greater than `$after_id`, ordered by id, capped at `$limit`. When
	 * `$max_attempts` is non-null, rows whose `attempts` reached it are excluded —
	 * used by the auto retry set to skip files that keep failing. When `$failed_since` is
	 * non-null, `failed` rows updated at or after it are excluded too — a filter over the
	 * primary-key walk, so it needs no index of its own. With `$upload`, files with an open
	 * malware finding ({@see self::has_open_malware()}) are excluded.
	 *
	 * @param string[] $statuses
	 * @return CdnFile[]
	 */
	private function select_page( array $statuses, int $after_id, int $limit, ?int $max_attempts = null, ?string $failed_since = null, bool $upload = true ): array {
		global $wpdb;

		if ( empty( $statuses ) ) {
			return array();
		}

		$placeholders  = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$attempts_sql  = null === $max_attempts ? '' : ' AND `attempts` < %d';
		$attempts_args = null === $max_attempts ? array() : array( $max_attempts );
		$since_sql     = null === $failed_since ? '' : ' AND NOT ( `sync_status` = %s AND `updated_at` >= %s )';
		$since_args    = null === $failed_since ? array() : array( CdnFile::STATUS_FAILED, $failed_since );

		// An upload selection leaves out a file with an open malware finding. The statement is
		// one, so an error in the subquery fails the whole page: no rows, never an unchecked one.
		$open_sql  = ! $upload ? '' : ' AND NOT EXISTS ( SELECT 1 ' . self::ISSUE_OPEN_FROM . ' = c.`rel_path_hash` ) AND NOT EXISTS ( SELECT 1 ' . self::FINDING_OPEN_FROM . ' = c.`rel_path_hash` )';
		$open_args = ! $upload ? array() : array_merge( self::open_malware_tables(), self::open_malware_tables( true ) );

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `rel_path`, `remote_key`, `content_hash`, `synced_hash`, `size`, `sync_status`, `attempts`, `source`, `created_at`, `updated_at`'
				. ' FROM %i c WHERE `sync_status` IN ( ' . $placeholders . ' ) AND `id` > %d' . $attempts_sql . $since_sql . $open_sql . ' ORDER BY `id` LIMIT %d',
				array_merge( array( CdnFile::table() ), $statuses, array( max( 0, $after_id ) ), $attempts_args, $since_args, $open_args, array( max( 1, $limit ) ) )
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			Logger::log_error( 'CDN: a page of files could not be read, so none of it is uploaded.', array( 'message' => (string) $wpdb->last_error ) );
			return array();
		}

		return array_map( array( CdnFile::class, 'from_row' ), $rows );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
