<?php

namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Tools\Filesystem\Stream;

defined( 'ABSPATH' ) || exit;

/**
 * Shared chunked-scanning primitives for the content checks
 * (FileContentMalwareCheck, DatabaseContentCheck).
 *
 * Both checks scan arbitrarily large content against the regex signature set
 * without ever feeding the whole thing to the regex engine at once. Content is
 * walked in fixed CHUNK_SIZE windows, each extended by OVERLAP_BYTES so a
 * signature straddling a chunk boundary is still matched (the overlap region is
 * scanned by both the chunk that precedes it and the one that follows). First
 * match wins, and the byte cursor between chunks is serialisable, so a single
 * huge file or database field can be paused and resumed across HTTP steps
 * without exceeding the stage budget.
 *
 * The windowing bounds regex cost, not peak memory: FileContentMalwareCheck
 * streams bytes off disk and never holds more than one window, but
 * DatabaseContentCheck matches a field WordPress has already loaded whole into
 * memory (get_posts()/get_comments()/$wpdb), so for the database the windows
 * cap per-call match cost and make resume possible while the field itself is
 * held in full by the row fetch above this trait.
 *
 * PHP 8.0 traits cannot declare constants, so the using classes define
 * CHUNK_SIZE / OVERLAP_BYTES / READ_SIZE themselves (identical values, READ_SIZE
 * declared `@var int`) and this trait reads them via late static binding.
 */
trait ChunkedContentScan {

	/**
	 * Walks an in-memory content string in overlapping windows.
	 *
	 * The callback receives each window and its byte offset. Returning any
	 * non-null value stops the scan and exposes that value as `result`; returning
	 * null continues until EOF or the scan timer asks the caller to pause.
	 *
	 * @template T
	 * @param callable(string,int):(T|null) $inspect_window
	 * @return array{result:T|null,next_offset:?int}
	 */
	protected function scan_string_windows( string $content, callable $inspect_window, int $start = 0 ): array {
		$len = strlen( $content );
		$pos = max( 0, $start );

		while ( $pos < $len ) {
			$window = (string) substr( $content, $pos, static::READ_SIZE );
			$result = $inspect_window( $window, $pos );
			if ( null !== $result ) {
				return array(
					'result'      => $result,
					'next_offset' => null,
				);
			}

			if ( $pos + static::READ_SIZE >= $len ) {
				break;
			}

			// Below the content's length, checked above, so the sum is never past PHP_INT_MAX.
			$pos = (int) ( $pos + static::CHUNK_SIZE );

			if ( $this->chunk_timer_exceeded() ) {
				return array(
					'result'      => null,
					'next_offset' => $pos,
				);
			}
		}

		return array(
			'result'      => null,
			'next_offset' => null,
		);
	}

	/**
	 * Walks an open stream in overlapping windows.
	 *
	 * The callback receives each window and its byte offset. Returning any
	 * non-null value stops the scan and exposes that value as `result`; returning
	 * null continues until EOF, a failed seek, or the scan timer asks the caller
	 * to pause.
	 *
	 * @template T
	 * @param resource                      $handle
	 * @param callable(string,int):(T|null) $inspect_window
	 * @return array{result:T|null,next_offset:?int}
	 */
	protected function scan_stream_windows( $handle, callable $inspect_window, int $start = 0 ): array {
		$pos = max( 0, $start );
		if ( $pos > 0 && 0 !== fseek( $handle, $pos ) ) {
			$pos = 0;
			fseek( $handle, 0 );
		}

		while ( true ) {
			$window = $this->read_stream_window( $handle );
			if ( '' === $window ) {
				return array(
					'result'      => null,
					'next_offset' => null,
				);
			}

			$result = $inspect_window( $window, $pos );
			if ( null !== $result ) {
				return array(
					'result'      => $result,
					'next_offset' => null,
				);
			}

			if ( strlen( $window ) < static::READ_SIZE ) {
				return array(
					'result'      => null,
					'next_offset' => null,
				);
			}

			// A file offset one window past a full read: never past PHP_INT_MAX.
			$pos = (int) ( $pos + static::CHUNK_SIZE );
			if ( 0 !== fseek( $handle, $pos ) ) {
				return array(
					'result'      => null,
					'next_offset' => null,
				);
			}

			if ( $this->chunk_timer_exceeded() ) {
				return array(
					'result'      => null,
					'next_offset' => $pos,
				);
			}
		}
	}

	/**
	 * Reads one stream window, looping over 64 KB reads so short fread() calls
	 * still fill the requested window unless EOF is reached.
	 *
	 * @param resource $handle
	 */
	protected function read_stream_window( $handle ): string {
		$window    = '';
		$remaining = static::READ_SIZE;
		while ( $remaining > 0 ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Scanner needs bounded streaming reads from local filesystem files.
			$chunk = Stream::read( $handle, min( 65536, $remaining ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$window   .= $chunk;
			$remaining = static::READ_SIZE - strlen( $window );
		}
		return $window;
	}

	private function chunk_timer_exceeded(): bool {
		return null !== $this->timer && $this->timer->exceeded();
	}

	/**
	 * Returns the first signature matching anywhere in $buffer, normalised to a
	 * flat match array, or null when nothing matches. Signatures are applied in
	 * catalog order so the first match wins.
	 *
	 * The pattern is wrapped only in `/…/iS` delimiters (identical to the
	 * compile-time validation in MalwareSignaturesProvider); $matches[0] is the
	 * full match and there is no outer capture group, so any backreferences in a
	 * signature keep their original numbering.
	 *
	 * @param array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}> $signatures
	 * @return array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string}|null
	 */
	protected function match_signatures( string $buffer, array $signatures ): ?array {
		// Prefilter literals already looked up in this buffer: many signatures share one.
		$literals = array();

		foreach ( $signatures as $signature ) {
			$literal = isset( $signature['prefilter'] ) ? (string) $signature['prefilter'] : '';
			if ( '' !== $literal ) {
				if ( ! isset( $literals[ $literal ] ) ) {
					// The same /iS PCRE the signature runs on, so case folding is identical on every PHP
					// and locale (stripos() folds by locale before PHP 8.2). Unevaluable counts as present.
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed literal lookup only disables the shortcut.
					$found                = @preg_match( '/' . preg_quote( $literal, '/' ) . '/iS', $buffer );
					$literals[ $literal ] = 0 !== $found;
				}
				if ( ! $literals[ $literal ] ) {
					continue;
				}
			}

			$regex = '/' . $signature['pattern'] . '/iS';
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Patterns are compile-validated before this point; a stray bad pattern is skipped without interrupting the scan.
			$result = @preg_match( $regex, $buffer, $matches );
			if ( false === $result ) {
				$this->signature_error( $signature );
				continue;
			}
			if ( 1 !== $result ) {
				continue;
			}

			return array(
				'id'          => $signature['id'],
				'severity'    => $signature['severity'],
				'type'        => $signature['type'],
				'description' => $signature['description'],
				'matched'     => $matches[0],
				'source'      => $signature['source'],
				'version'     => $signature['version'] ?? '',
			);
		}

		return null;
	}

	/**
	 * Called when a signature could not be evaluated: preg_match() failed at
	 * runtime (backtrack, recursion or JIT stack limit). The loop above still
	 * moves on as if it did not match; a user that must not read such a pass as
	 * clean overrides this to record it (LocalSignatureScanner does).
	 *
	 * @param array<string,string> $signature
	 */
	protected function signature_error( array $signature ): void {
		unset( $signature );
	}
}
