<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Checks\ChunkedContentScan;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Tools\Filesystem\Stream;

defined( 'ABSPATH' ) || exit;

/**
 * The local malware signature engine: the file-target signature pool and the
 * matching primitives, shared by FileContentMalwareCheck and the incremental
 * worker.
 *
 * The full scan keeps its own resumable, timer-bound stream walk
 * (ChunkedContentScan::scan_stream_windows()). The incremental worker uses
 * scan_bytes()/scan_stream() instead, which run to the end of the file in one
 * call and — for the stream — hash every byte exactly once in file order, so
 * the MD5 it reports is the MD5 of the bytes that were matched.
 *
 * Both take the caller's wall-clock deadline, checked between windows exactly
 * where the full scan checks its ScanTimer. A signature pass is unbounded in
 * itself — its cost is the file size times the catalogue — while the worker's
 * tick is not, so without it one large file ran past PHP's execution limit and
 * took the whole claim batch with it. An exhausted deadline is **never** a
 * verdict: `complete` goes false and the caller must retry, since "nothing
 * matched so far" is not "clean". A match already in hand is kept — matching has
 * stopped by then anyway, and only the (cheap) hashing is left. The check comes
 * after a chunk, never before one, so an expired budget still leaves a pass with
 * something done instead of an immediate no-op.
 *
 * Both also report `pcre_error`: the first signature whose preg_match() failed
 * at runtime (backtrack/JIT limits), which the shared match loop otherwise
 * reads as "no match". Only the synchronous upload gate acts on it today.
 */
class LocalSignatureScanner {

	/** @var MalwareSignaturesProvider|null */
	private $signature_provider;

	use ChunkedContentScan;

	/** Window geometry, identical to FileContentMalwareCheck (read by the trait). */
	const CHUNK_SIZE    = 1024 * 1024;
	const OVERLAP_BYTES = 64 * 1024;

	/** @var int */
	const READ_SIZE = self::CHUNK_SIZE + self::OVERLAP_BYTES;

	/** The `source` and the id prefix of a signature the administrator wrote (Scan settings → Advanced). */
	public const USER_SOURCE    = 'user';
	public const USER_ID_PREFIX = 'user.';

	/**
	 * Wall-clock deadline of the current call; null means "run to the end".
	 * Replaces the trait's ScanTimer — see chunk_timer_exceeded().
	 *
	 * @var float|null
	 */
	private $deadline;

	/**
	 * Id of the first signature preg_match() could not evaluate during the
	 * current scan_bytes()/scan_stream() call, or null. A failed evaluation is
	 * not a non-match, so callers that decide on the result read it as an
	 * incomplete pass; callers that ignore the key keep their old behaviour.
	 *
	 * @var string|null
	 */
	private $pcre_error;

	public function __construct( ?MalwareSignaturesProvider $signature_provider = null ) {
		$this->signature_provider = $signature_provider;
	}

	/**
	 * The active file-scan pool: backend signatures for the file target merged
	 * with the user-defined patterns from ScanAdvanced. With $network false the
	 * backend half comes from the cache alone, so nothing contacts the platform.
	 *
	 * @return array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}>
	 */
	public function signatures( bool $network = true ): array {
		$signatures = array();
		if ( null !== $this->signature_provider ) {
			$signatures = $network ? $this->signature_provider->file_signatures() : $this->signature_provider->cached_file_signatures();
		}
		return array_merge( $signatures, $this->user_signatures() );
	}

	/**
	 * The part of $signatures that applies to the file at $path (the catalogue's
	 * `file_kinds`, see {@see SignatureFileKind}); a file whose kind its name does
	 * not say gets the whole pool. The full scan's checks call it once per file.
	 *
	 * @template T of array<string,mixed>
	 * @param array<int,T> $signatures
	 * @return array<int,T>
	 */
	public function for_file( array $signatures, string $path ): array {
		return SignatureFileKind::filter( $signatures, $path );
	}

	/**
	 * The pause predicate ChunkedContentScan asks between windows. Declared here so
	 * the class's own method takes precedence over the trait's ScanTimer version:
	 * this engine is driven by a plain deadline, not by a scan's stage budget.
	 */
	private function chunk_timer_exceeded(): bool {
		return null !== $this->deadline && microtime( true ) >= $this->deadline;
	}

	/**
	 * Records the first signature the shared match loop could not evaluate.
	 *
	 * @param array<string,string> $signature
	 */
	protected function signature_error( array $signature ): void {
		if ( null === $this->pcre_error ) {
			$this->pcre_error = (string) ( $signature['id'] ?? '' );
		}
	}

	/**
	 * First signature matching anywhere in $buffer, or null.
	 *
	 * @param array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}> $signatures
	 * @return array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string}|null
	 */
	public function match( string $buffer, array $signatures ): ?array {
		return $this->match_signatures( $buffer, $signatures );
	}

	/**
	 * Matches an in-memory file in overlapping windows, to the end or to $deadline.
	 * With $path the pool is first narrowed to the signatures that apply to that file.
	 *
	 * `complete` false means the windows ran out of time before the last one: the
	 * absent match says nothing about the file and the caller must come back.
	 *
	 * @param array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}> $signatures
	 * @return array{match:?array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string},complete:bool,pcre_error:?string}
	 */
	public function scan_bytes( string $bytes, array $signatures, ?float $deadline = null, ?string $path = null ): array {
		if ( null !== $path ) {
			$signatures = $this->for_file( $signatures, $path );
		}
		if ( empty( $signatures ) ) {
			return array(
				'match'      => null,
				'complete'   => true,
				'pcre_error' => null,
			);
		}
		$this->deadline   = $deadline;
		$this->pcre_error = null;
		$scan             = $this->scan_string_windows(
			$bytes,
			function ( string $window ) use ( $signatures ): ?array {
				return $this->match_signatures( $window, $signatures );
			}
		);
		$this->deadline   = null;

		return array(
			'match'      => is_array( $scan['result'] ) ? $scan['result'] : null,
			'complete'   => null === $scan['next_offset'],
			'pcre_error' => $this->pcre_error,
		);
	}

	/**
	 * Matches and hashes an open file in one sequential pass.
	 *
	 * Every byte goes through hash_update() exactly once, in file order; each
	 * signature window is the in-memory tail of the previous chunk plus the new
	 * chunk, so nothing is re-read from disk. Matching stops at the first hit,
	 * reading and hashing continue to EOF. `complete` is false when a read failed,
	 * when the byte count differs from $expected_size, or when $deadline expired
	 * while matching was still open — the result is then not a verdict and `md5`
	 * is empty; `timed_out` tells the last case apart from a failed read, because
	 * the two want different answers from the caller.
	 *
	 * @param resource $handle
	 * @param array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}> $signatures
	 * @return array{match:?array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string},md5:string,sha256:string,bytes:int,complete:bool,timed_out:bool,pcre_error:?string}
	 */
	public function scan_stream( $handle, array $signatures, int $expected_size, ?float $deadline = null, ?string $path = null ): array {
		if ( null !== $path ) {
			$signatures = $this->for_file( $signatures, $path );
		}
		$this->pcre_error = null;
		$context          = hash_init( 'md5' );
		$sha256_context   = hash_init( 'sha256' );
		$tail             = '';
		$bytes            = 0;
		$match            = null;
		$complete         = true;
		$timed_out        = false;

		while ( true ) {
			$chunk = $this->read_chunk( $handle );
			if ( null === $chunk ) {
				$complete = false;
				break;
			}
			if ( '' === $chunk ) {
				break;
			}
			hash_update( $context, $chunk );
			hash_update( $sha256_context, $chunk );
			$bytes += strlen( $chunk );

			if ( null === $match && ! empty( $signatures ) ) {
				$window = $tail . $chunk;
				$match  = $this->match_signatures( $window, $signatures );
				$tail   = substr( $window, -self::OVERLAP_BYTES );
			}

			// Between chunks, the granularity the full scan's timer has, and after one
			// chunk has been done so a pass always makes progress. It gates matching
			// only: with a match in hand there is nothing left to bound, and abandoning
			// the read would throw away a verdict over a hash that is nearly free.
			if ( null === $match && ! empty( $signatures ) && null !== $deadline && microtime( true ) >= $deadline ) {
				$complete  = false;
				$timed_out = true;
				break;
			}
		}

		$md5 = hash_final( $context );
		if ( $bytes !== $expected_size ) {
			$complete = false;
		}

		return array(
			'match'      => $complete ? $match : null,
			'md5'        => $complete ? $md5 : '',
			'sha256'     => $complete ? hash_final( $sha256_context ) : '',
			'bytes'      => $bytes,
			'complete'   => $complete,
			'timed_out'  => $timed_out,
			'pcre_error' => $this->pcre_error,
		);
	}

	/**
	 * Reads up to CHUNK_SIZE bytes: '' at a clean EOF, null on a read error.
	 *
	 * @param resource $handle
	 */
	private function read_chunk( $handle ): ?string {
		$chunk = '';
		$len   = 0;
		while ( $len < self::CHUNK_SIZE ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Scanner needs bounded streaming reads from local filesystem files.
			$part = Stream::read( $handle, min( 65536, self::CHUNK_SIZE - $len ) );
			if ( false === $part ) {
				return null;
			}
			if ( '' === $part ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_feof -- Scanner needs bounded streaming reads from local filesystem files.
				if ( ! feof( $handle ) ) {
					return null;
				}
				break;
			}
			$chunk .= $part;
			$len    = strlen( $chunk );
		}
		return $chunk;
	}

	/**
	 * User-defined signatures from ScanAdvanced. Invalid patterns are skipped —
	 * ScanAdvanced validates them on save.
	 *
	 * @return array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}>
	 */
	private function user_signatures(): array {
		$signatures = array();

		$raw = (string) ( ScanAdvanced::get()['signatures'] ?? '' );
		if ( '' === trim( $raw ) ) {
			return $signatures;
		}

		$lines = preg_split( '/\r?\n/', $raw );
		if ( false === $lines ) {
			return $signatures;
		}

		foreach ( $lines as $line ) {
			$pattern = trim( (string) $line );
			if ( '' === $pattern ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Defensive: invalid patterns are rejected at save time but must not break scanning if they slip through.
			if ( false === @preg_match( self::delimit( $pattern ), '' ) ) {
				Logger::log_warning(
					'Malware signature skipped: invalid regex pattern.',
					array( 'pattern' => $pattern )
				);
				continue;
			}

			$signatures[] = array(
				'id'          => self::USER_ID_PREFIX . substr( md5( $pattern ), 0, 12 ),
				'pattern'     => $pattern,
				'severity'    => CheckFinding::SEVERITY_HIGH,
				'type'        => 'user_signature',
				'description' => __( 'The file matches a user-defined malware signature', 'durabl' ),
				'source'      => self::USER_SOURCE,
				'version'     => '',
			);
		}

		return $signatures;
	}

	/**
	 * Wraps a raw PCRE body in the `/…/iS` delimiters used for all content
	 * matching (the form ChunkedContentScan::match_signatures() applies).
	 */
	private static function delimit( string $pattern ): string {
		return '/' . $pattern . '/iS';
	}
}
