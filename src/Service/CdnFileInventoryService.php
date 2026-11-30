<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Model\CdnFile;
use Durabl\Plugin\Repository\CdnFilesRepository;
use Durabl\Plugin\Tools\Filesystem\SortedTreeWalker;

defined( 'ABSPATH' ) || exit;

// The sync scan and the background hash phase read files directly; WP_Filesystem
// is not bootstrapped in cron, so the raw filesystem functions below are required.
// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * Deterministic filesystem inventory shared by sync and background CDN scans.
 *
 * This component owns target-root traversal, incomplete-walk detection and the
 * canonical repository-row builder. Scan orchestration remains outside: sync
 * consumes the iterator in one pass, while background scan persists paths and
 * hashes them across resumable cron steps.
 */
class CdnFileInventoryService {

	/** Rows buffered before a repository flush. */
	public const BATCH_SIZE = 500;

	/**
	 * Files larger than the storage server accepts are not inventoried.
	 *
	 * Keep this value aligned with the storage server's `maxFileSizeMb`; larger
	 * uploads are aborted and discarded there. It also bounds the hashing cost:
	 * every file that is inventoried is read whole by md5_file(), so the value must
	 * stay within 256 MB (CdnFileInventoryServiceTest holds it).
	 */
	public const MAX_UPLOAD_SIZE = 100 * 1024 * 1024; // 100 MB.
	/** @var CdnFilesRepository */
	private $repository;
	/** @var CdnAssetPolicyService */
	private $asset_policy;
	/** @var SortedTreeWalker */
	private $walker;

	public function __construct(
		CdnFilesRepository $repository,
		CdnAssetPolicyService $asset_policy,
		?SortedTreeWalker $walker = null
	) {
		$this->repository   = $repository;
		$this->asset_policy = $asset_policy;
		$this->walker       = $walker ?? new SortedTreeWalker();
	}

	/**
	 * Build, persist and reconcile a complete synchronous inventory in one pass.
	 *
	 * Mints and owns the run token, upserts every current file stamped with it,
	 * and reconciles deletions once the walk finishes. Readable roots continue to
	 * be processed after a missing/unreadable root; a partial walk skips deletion
	 * reconciliation ({@see self::reconcile_deletions()}).
	 *
	 * One walk covers the whole install — there is one storage and one scan filling it,
	 * so nothing narrows the set of files a run is responsible for.
	 *
	 * @return array{scanned:int,complete:bool}
	 */
	public function scan(): array {
		$token      = self::new_token();
		$paths      = array();
		$scanned    = 0;
		$incomplete = false;

		// Collected a batch at a time rather than row by row, so the hash fast path can
		// ask about the whole batch in one query ({@see self::build_rows()}).
		foreach ( $this->walk( $incomplete ) as $abs ) {
			$paths[] = $abs;

			if ( count( $paths ) >= self::BATCH_SIZE ) {
				$scanned += $this->persist( $token, $paths );
				$paths    = array();
			}
		}

		$scanned += $this->persist( $token, $paths );

		$this->reconcile_deletions( $token, ! $incomplete );

		return array(
			'scanned'  => $scanned,
			'complete' => ! $incomplete,
		);
	}

	/**
	 * Upsert one batch of paths under `$token` and report how many rows it produced.
	 *
	 * @param string[] $paths
	 */
	private function persist( string $token, array $paths ): int {
		if ( empty( $paths ) ) {
			return 0;
		}

		$rows = $this->build_rows( $paths );
		$this->repository->upsert_batch( $token, $rows );

		return count( $rows );
	}

	/**
	 * Reconcile deletions for a finished scan run: mark rows not stamped with the
	 * run token as deleted, but only on a complete walk. A partial walk (a
	 * missing/unreadable dir or a symlink cycle) leaves live rows untouched so a
	 * transient read failure never culls real files off the CDN. Shared by the
	 * synchronous scan and the background coordinator so both apply one rule.
	 *
	 * The walk covers everything, so the sweep does too — `$complete` is the only
	 * condition left, and it is the load-bearing one: an unreadable directory is what
	 * makes a live file look missing.
	 */
	public function reconcile_deletions( string $token, bool $complete ): void {
		if ( $complete ) {
			$this->repository->mark_missing_as_deleted( $token );
		}
	}

	/**
	 * Yield every configured static path in deterministic global order.
	 *
	 * Target roots and directory entries use the same segment comparison as the
	 * background resume cursor ({@see SortedTreeWalker}). A root or directory that
	 * cannot yield a configured file is not entered
	 * ({@see CdnAssetPolicyService::is_walkable_directory()}). Missing/unreadable directories
	 * mark the walk incomplete but do not stop readable siblings from being inventoried.
	 *
	 * **Resumable.** `$resume_after` is a path a previous walk handled; everything up to
	 * it is pruned without being walked again, so a resumed step costs the part of the
	 * tree still ahead of the cursor. `$should_stop` is asked after every handled entry —
	 * a filtered-out file and an excluded directory included, so a subtree that yields
	 * nothing cannot carry a step past its deadline — and the entry the walk paused on
	 * comes back in `$stopped_at`, the cursor of the next walk. A pause never raises
	 * `$incomplete`.
	 *
	 * @param bool                 $incomplete   Set true when any directory cannot be read.
	 * @param string|null          $resume_after Last path handled by a previous walk, or null.
	 * @param (callable():bool)|null $should_stop Asked after every handled entry; true pauses the walk.
	 * @param string|null          $stopped_at   The entry the walk paused on, or null when it was exhausted.
	 * @return \Generator<string>
	 */
	public function walk( bool &$incomplete, ?string $resume_after = null, ?callable $should_stop = null, ?string &$stopped_at = null ): \Generator {
		$stopped_at = null;
		$paths      = $this->walker->walk(
			array_values( array_filter( $this->asset_policy->target_dirs(), array( $this->asset_policy, 'is_walkable_directory' ) ) ),
			$resume_after,
			array( $this->asset_policy, 'is_walkable_directory' ),
			function ( string $file ): bool {
				return $this->is_configured_static_path( wp_normalize_path( $file ) );
			},
			$incomplete,
			array( $this->asset_policy, 'is_followable_link' ),
			$should_stop,
			$stopped_at
		);

		foreach ( $paths as $path ) {
			yield wp_normalize_path( $path );
		}
	}

	/**
	 * Compare paths in the same segment order used by {@see self::walk()}.
	 *
	 * Segment comparison mirrors the depth-first traversal even when a sibling
	 * filename contains characters that sort before `/`. The result is stable
	 * when an anchor disappears between background scan steps.
	 */
	public static function compare_paths( string $a, string $b ): int {
		return SortedTreeWalker::compare_paths( $a, $b );
	}

	/**
	 * Build the repository rows for a batch of paths, hashing only the files that changed.
	 *
	 * **The entry point a scan should use.** Hashing every file on every scan meant an
	 * hourly auto-sync `md5_file()`d the whole tracked tree — gigabytes of disk I/O to
	 * find out nothing had moved. One query per batch answers what was recorded for these
	 * paths last time ({@see CdnFilesRepository::stat_by_rel_paths()}) and every file
	 * whose size and mtime still match is passed through on its stored hash.
	 *
	 * Paths that are not configured static files, or vanished mid-walk, are dropped — so
	 * the result is indexed from zero and may be shorter than the input.
	 *
	 * @param string[] $abs_paths
	 * @return array<int,array{rel_path:string,content_hash:string,size:int,mtime:int,source:string}>
	 */
	public function build_rows( array $abs_paths ): array {
		$known = $this->known_stats( $abs_paths );
		$rows  = array();

		foreach ( $abs_paths as $abs ) {
			$row = $this->build_row( $abs, $known[ $abs ] ?? null );
			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * What the last scan recorded for these files, keyed by **absolute** path — the lookup
	 * {@see self::build_row()} takes as `$known`; a path with no stored row is absent.
	 *
	 * Separate from {@see self::build_rows()} because the background scan needs the halves
	 * apart: it resolves a read-ahead chunk in one query but processes the files one at a
	 * time, so it can stop on its step budget between any two of them.
	 *
	 * @param string[] $abs_paths
	 * @return array<string,array{size:int,mtime:int,content_hash:string,sync_status:string}>
	 */
	public function known_stats( array $abs_paths ): array {
		if ( empty( $abs_paths ) ) {
			return array();
		}

		$rel_by_abs = array();
		foreach ( $abs_paths as $abs ) {
			$rel_by_abs[ $abs ] = $this->to_rel( $abs );
		}

		$by_rel = $this->repository->stat_by_rel_paths( array_values( $rel_by_abs ) );
		$known  = array();

		foreach ( $rel_by_abs as $abs => $rel ) {
			if ( isset( $by_rel[ $rel ] ) ) {
				$known[ $abs ] = $by_rel[ $rel ];
			}
		}

		return $known;
	}

	/**
	 * Build the canonical repository row for a configured static file.
	 *
	 * `$known` is what the last scan recorded for this path, when the caller has it. Same
	 * `size` **and** same non-zero `mtime` on a `synced` row that carries a hash means the
	 * bytes are the recorded ones: the file is never opened, the stored hash is passed
	 * through, and `sync_status` stays put — the upsert's transitions turn on
	 * `content_hash` changing ({@see CdnFilesRepository::upsert_batch()}).
	 *
	 * This is rsync's default quick check, with rsync's one blind spot: a file rewritten
	 * to the *same length* within the same second as the recorded mtime reads as
	 * unchanged. The alternative costs the whole tree read off disk every hour. `mtime` 0
	 * (pre-column row, or a failed `filemtime()`) never takes the fast path, nor does an
	 * empty stored hash — so a file unreadable when last seen is retried, not left blank.
	 *
	 * @param array{size:int,mtime:int,content_hash:string,sync_status:string}|null $known
	 * @return array{rel_path:string,content_hash:string,size:int,mtime:int,source:string}|null
	 */
	public function build_row( string $abs, ?array $known = null ): ?array {
		if ( ! $this->is_configured_static_path( $abs ) || ! is_file( $abs ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- file may vanish mid-walk.
		$size = @filesize( $abs );
		$size = false === $size ? 0 : $size;

		if ( $size > self::MAX_UPLOAD_SIZE ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- file may vanish mid-walk.
		$mtime = @filemtime( $abs );
		$mtime = false === $mtime ? 0 : $mtime;

		$hash = $this->unchanged_hash( $known, $size, $mtime );

		if ( null === $hash ) {
			$hash = '';
			// A file larger than MAX_UPLOAD_SIZE returned above, so this read is bounded.
			if ( $size > 0 && is_readable( $abs ) ) {
				$computed = md5_file( $abs );
				if ( false !== $computed ) {
					$hash = $computed;
				}
			}
		}

		return array(
			'rel_path'     => $this->to_rel( $abs ),
			'content_hash' => $hash,
			'size'         => $size,
			'mtime'        => $mtime,
			'source'       => $this->asset_policy->source_of( $abs ),
		);
	}

	/**
	 * The stored hash when the file on disk is provably the one it was taken from, or null
	 * when the file has to be read. Every condition below is a reason to hash — see
	 * {@see self::build_row()} for why each one matters.
	 *
	 * **Only a `synced` row may be trusted.** Any other status is one something has
	 * already declared out of step with the CDN, including a row
	 * {@see CdnFilesRepository::mark_synced_as_modified_under()} invalidated after an
	 * update. Reusing a stamp there would overrule that: the hash would come back
	 * unchanged, the upsert would see it equal to `synced_hash` and quietly return the row
	 * to `synced`, and the stale CDN copy would stay. Being strict costs nothing — every
	 * non-`synced` row is on its way to being read in full by the push anyway.
	 *
	 * An `origin` row is the other settled state and is trusted the same way: the push
	 * decided it from these bytes, and it needs no further work while they stand. Hashing it
	 * on every scan would read those scripts in full for nothing.
	 *
	 * @param array{size:int,mtime:int,content_hash:string,sync_status:string}|null $known
	 */
	private function unchanged_hash( ?array $known, int $size, int $mtime ): ?string {
		if ( null === $known || 0 === $mtime ) {
			return null;
		}

		$stored_hash = (string) ( $known['content_hash'] ?? '' );

		if ( '' === $stored_hash
			|| ! in_array( $known['sync_status'] ?? '', array( CdnFile::STATUS_SYNCED, CdnFile::STATUS_ORIGIN ), true )
			|| (int) ( $known['mtime'] ?? 0 ) !== $mtime
			|| (int) ( $known['size'] ?? -1 ) !== $size ) {
			return null;
		}

		return $stored_hash;
	}

	/** Whether a path passes the configured extension and source scopes. */
	public function is_configured_static_path( string $abs ): bool {
		return $this->asset_policy->is_configured_static_path( $abs );
	}

	/** Convert an absolute path to the stable path stored by the repository. */
	public function to_rel( string $abs ): string {
		$root = wp_normalize_path( ABSPATH );
		if ( Str::starts_with( $abs, $root ) ) {
			return ltrim( (string) substr( $abs, strlen( $root ) ), '/' );
		}

		return $abs;
	}

	/**
	 * A per-scan identity used to detect files that vanished from disk (rows not
	 * stamped with it after a full walk). 32 hex chars, fits `last_scan_token`.
	 * Shared by the synchronous facade scan and the background coordinator so both
	 * mint the run token the same way.
	 */
	public static function new_token(): string {
		return md5( uniqid( 'cdn', true ) );
	}
}

// phpcs:enable WordPress.WP.AlternativeFunctions
