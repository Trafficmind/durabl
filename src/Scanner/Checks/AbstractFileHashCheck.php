<?php

namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Repository\ScanFileEntriesRepository;
use Durabl\Plugin\Scanner\FileHash\ChecksumsFetcher;
use Durabl\Plugin\Scanner\FileHash\ExpectedDigest;
use Durabl\Plugin\Scanner\FileHash\LineEndings;

defined( 'ABSPATH' ) || exit;

/**
 * Shared base for file-hash checks.
 * Provides helpers for detecting modified, deleted, and oversized files.
 *
 * File digests come from the file index built by FileIndexCheck. Phase 1 reads
 * the disk for one case alone: a file whose indexed digest does not match is read
 * once more with its line endings normalised (see matches_with_lf_endings()).
 * "Added" file detection is handled by subclasses via index queries
 * (get_unknown_in_dir).
 */
abstract class AbstractFileHashCheck extends AbstractCheck {

	/** @var ChecksumsFetcher */
	protected $fetcher;
	/** @var ScanFileEntriesRepository|null */
	protected $file_index;
	/**
	 * Memoised result of index->is_complete_for_run() for the current run.
	 * Avoids a network-option round-trip on every phase-2 call across many components
	 * — the marker is deliberately outside NetworkOptionsMigrator::prime_keys(), so the
	 * first read of a request is its own uncached `sitemeta` SELECT.
	 *
	 * @var bool|null
	 */
	private $index_is_complete;

	public function __construct(
		ChecksumsFetcher $fetcher,
		?ScanFileEntriesRepository $file_index = null
	) {
		$this->fetcher    = $fetcher;
		$this->file_index = $file_index;
	}

	public function requires_file_index(): bool {
		return true;
	}

	/**
	 * Returns true when this check should emit findings. Subclasses override
	 * this to return false when the user has disabled the check option but the
	 * check is still force-included (e.g. required by RemoteMalwareAnalysisCheck).
	 * Phase 1 and 2 index operations always run regardless of this flag so that
	 * file_status values are kept up to date for dependent checks.
	 */
	protected function emit_findings(): bool {
		return true;
	}

	/**
	 * Returns true only when FileIndexCheck completed a full walk for the current run.
	 * A partial walk (interrupted by timer) returns false, preventing file-hash checks
	 * from treating un-walked files as deleted.
	 * Result is memoised for the lifetime of this check instance.
	 */
	protected function is_index_complete(): bool {
		if ( null === $this->file_index ) {
			return false;
		}
		if ( null === $this->index_is_complete ) {
			$this->index_is_complete = $this->file_index->is_complete_for_run( $this->run_id );
		}
		return $this->index_is_complete;
	}

	/**
	 * The file index, for code reached only past is_index_complete(), which is
	 * false without one.
	 */
	protected function index(): ScanFileEntriesRepository {
		if ( null === $this->file_index ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal wiring error, never rendered.
			throw new \LogicException( static::class . ' has no file index.' );
		}
		return $this->file_index;
	}

	/**
	 * Whether the indexed file matches its official checksum entry, decided by
	 * {@see ExpectedDigest::matches()}: on SHA-256 wherever the source publishes one, on
	 * MD5 only for an MD5-only source. Subclasses must compare through here rather than
	 * on the MD5 alone. The SHA-256 is read from the index only when the entry needs it.
	 *
	 * @param string                                                   $index_rel ABSPATH-relative path of the file.
	 * @param string                                                   $md5       Indexed MD5 of the file.
	 * @param string|string[]|array{md5?: string[], sha256?: string[]} $expected
	 */
	protected function hash_matches( string $index_rel, string $md5, $expected ): bool {
		$sha256 = ExpectedDigest::has_sha256( $expected ) ? (string) $this->index()->get_sha256( $index_rel ) : '';
		return ExpectedDigest::matches( $expected, $md5, $sha256 );
	}

	/**
	 * Whether a file {@see self::hash_matches()} did not accept is the official one with
	 * its CRLF line endings rewritten to LF — still official, so `known` and not
	 * reported. The one disk read of phase 1, and only on a mismatch.
	 *
	 * @param string                                                   $index_rel ABSPATH-relative path of the file.
	 * @param string                                                   $abs       Absolute path of the file.
	 * @param string|string[]|array{md5?: string[], sha256?: string[]} $expected
	 */
	protected function matches_with_lf_endings( string $index_rel, string $abs, $expected ): bool {
		$digests = LineEndings::lf_file_digests( $abs );
		if ( null === $digests || ! ExpectedDigest::matches( $expected, $digests[0], $digests[1] ) ) {
			return false;
		}

		$this->log_info(
			'file_hash_line_endings',
			__( 'A file differs from the official release only in its line endings and was verified as official', 'durabl' ),
			array( 'file' => $index_rel )
		);
		return true;
	}

	/**
	 * Whether a file {@see self::hash_matches()} did not accept is unverifiable rather
	 * than modified: its entry is decided on SHA-256 and the index holds none for it.
	 * Only a row hashed before SHA-256 identified file content has an MD5 without a
	 * SHA-256 — written by a walk that the plugin update to Migration0019 interrupted
	 * part-way — and comparing nothing with a published SHA-256 would report every such
	 * file as tampered. An MD5 an MD5-only source contributed to the entry still
	 * decides, exactly as in hash_matches().
	 *
	 * @param string                                                   $index_rel ABSPATH-relative path of the file.
	 * @param string                                                   $md5       Indexed MD5 of the file.
	 * @param string|string[]|array{md5?: string[], sha256?: string[]} $expected
	 */
	protected function hash_unverifiable( string $index_rel, string $md5, $expected ): bool {
		return ExpectedDigest::has_sha256( $expected )
			&& '' === (string) $this->index()->get_sha256( $index_rel )
			&& ! ExpectedDigest::matches( $expected, $md5, '' );
	}

	/**
	 * Whether a checksum entry names a file type FileIndexCheck indexes. Fonts,
	 * translations and the like are not indexed and so never verified; non-code formats
	 * (images, media, archives) are indexed inside component directories and are.
	 */
	public static function indexed_entry( string $rel ): bool {
		$ext = strtolower( (string) pathinfo( $rel, PATHINFO_EXTENSION ) );
		return isset( FileIndexCheck::SCANNED_FILENAMES[ basename( $rel ) ] )
			|| isset( FileIndexCheck::CODE_EXTENSIONS[ $ext ] )
			|| isset( FileIndexCheck::HASH_ONLY_EXTENSIONS[ $ext ] )
			|| isset( FileIndexCheck::NON_CODE_EXTENSIONS[ $ext ] );
	}

	/**
	 * Compares $checksums against the file index, starting at $offset.
	 *
	 * MD5 = null → deleted; md5 = '' → oversized; match → known (see hash_matches()
	 * for which digest decides the match), as is a mismatch that matches with CRLF
	 * line endings turned into LF (matches_with_lf_endings(), the one disk read); no
	 * SHA-256 to decide on → unverified (see hash_unverifiable(), no finding);
	 * mismatch → modified.
	 * Updates file_status in the index for each outcome.  Stops at the timer boundary
	 * and returns next_offset so the caller can resume.
	 *
	 * A match against $checksums that are not an official source's ($trusted false: a
	 * third party's map of a vendor's release) is `vendor`, not `known`: the file is part
	 * of the release, so phase 2 does not report it as added, but the malware engines
	 * still read it.
	 *
	 * @param string                                                                $base_dir  Absolute path with trailing slash.
	 * @param array<string, string|string[]|array{md5: string[], sha256: string[]}> $checksums Relative path => {@see ExpectedDigest} entry.
	 * @param int                                                                   $offset    Zero-based index into the checksums array to start from.
	 * @param bool                                                                  $trusted   Whether a match makes the file `known`.
	 * @return array{modified: string[], deleted: string[], oversized: string[], next_offset: int|null}
	 */
	protected function scan_known_files( string $base_dir, array $checksums, int $offset = 0, bool $trusted = true ): array {
		// Without a complete walk every un-walked file would appear deleted.
		if ( ! $this->is_index_complete() ) {
			return array(
				'modified'    => array(),
				'deleted'     => array(),
				'oversized'   => array(),
				'next_offset' => null,
			);
		}

		$modified         = array();
		$deleted          = array();
		$oversized        = array();
		$keys             = array_keys( $checksums );
		$total            = count( $keys );
		$abspath_len      = strlen( ABSPATH );
		$known_batch      = array();
		$modified_batch   = array();
		$oversized_batch  = array();
		$unverified_batch = array();
		$vendor_batch     = array();

		for ( $i = $offset; $i < $total; $i++ ) {
			$rel = $keys[ $i ];
			if ( ! self::indexed_entry( $rel ) ) {
				continue;
			}

			$abs       = $base_dir . $rel;
			$index_rel = (string) substr( $abs, $abspath_len );

			if ( $this->is_excluded( $rel, $abs ) ) {
				continue;
			}

			$md5 = $this->index()->get_md5( $index_rel );

			if ( null === $md5 ) {
				$deleted[] = $rel;
			} elseif ( '' === $md5 ) {
				$oversized[]       = $rel;
				$oversized_batch[] = $index_rel;
			} elseif ( $this->hash_matches( $index_rel, $md5, $checksums[ $rel ] ) || $this->matches_with_lf_endings( $index_rel, $abs, $checksums[ $rel ] ) ) {
				if ( $trusted ) {
					$known_batch[] = $index_rel;
				} else {
					$vendor_batch[] = $index_rel;
				}
			} elseif ( $this->hash_unverifiable( $index_rel, $md5, $checksums[ $rel ] ) ) {
				$unverified_batch[] = $index_rel;
			} else {
				$modified[]       = $rel;
				$modified_batch[] = $index_rel;
			}

			if ( null !== $this->timer && $this->timer->exceeded() ) {
				$this->flush_status_batches( $known_batch, $modified_batch, $oversized_batch, $unverified_batch, $vendor_batch );
				return array(
					'modified'    => $modified,
					'deleted'     => $deleted,
					'oversized'   => $oversized,
					'next_offset' => $i + 1,
				);
			}
		}

		$this->flush_status_batches( $known_batch, $modified_batch, $oversized_batch, $unverified_batch, $vendor_batch );

		return array(
			'modified'    => $modified,
			'deleted'     => $deleted,
			'oversized'   => $oversized,
			'next_offset' => null,
		);
	}

	/**
	 * Writes accumulated status batches to the index in a single round-trip each.
	 *
	 * @param string[] $known      ABSPATH-relative paths of files matching official checksums.
	 * @param string[] $modified   ABSPATH-relative paths of files with mismatched checksums.
	 * @param string[] $oversized  ABSPATH-relative paths of files too large to hash.
	 * @param string[] $unverified ABSPATH-relative paths of files indexed without the SHA-256 their entry needs.
	 * @param string[] $vendor     ABSPATH-relative paths of files matching a third party's map of a vendor's release.
	 */
	private function flush_status_batches( array $known, array $modified, array $oversized, array $unverified, array $vendor ): void {
		if ( ! empty( $known ) ) {
			$this->index()->mark_known_batch( $known );
		}
		if ( ! empty( $vendor ) ) {
			$this->index()->mark_vendor_batch( $vendor );
		}
		if ( ! empty( $modified ) ) {
			$this->index()->mark_modified_batch( $modified );
		}
		if ( ! empty( $oversized ) ) {
			$this->index()->mark_oversized_batch( $oversized );
		}
		if ( ! empty( $unverified ) ) {
			// Claimed for phase 1 so phase 2 does not report them as added. Logged, since
			// they leave no finding: the next walk hashes them and they are verified then.
			$this->index()->mark_unverified_batch( $unverified );
			$this->log_info(
				'file_hash_unverifiable',
				sprintf(
					/* translators: %d: number of files */
					__( '%d file(s) could not be verified against official checksums: they were indexed before SHA-256 hashing and will be verified by the next scan', 'durabl' ),
					count( $unverified )
				),
				array( 'count' => count( $unverified ) )
			);
		}
	}
}
