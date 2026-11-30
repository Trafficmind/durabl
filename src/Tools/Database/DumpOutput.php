<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

// Exception messages here are plain text for the JSON answer and the log, never HTML output.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * The unfinished backup file during one step of {@see DumpRunner}: cut back to the last
 * checkpoint, appended to — through gzip or not — and closed with its new size.
 *
 * Writes are gathered and handed on a megabyte at a time: one `gzwrite()` per row costs
 * more than compressing the row. Level 3 compresses about three times faster than the
 * default 6 for a file some 8% larger, which is what a dump bound by compression wants.
 */
final class DumpOutput {

	/** Bytes gathered before they are written. */
	private const FLUSH_BYTES = 1048576;

	/** The gzip level. */
	private const LEVEL = 3;

	/** @var resource */
	private $handle;

	/** @var bool */
	private $compress;

	/** @var string */
	private $path;

	/** @var int Uncompressed bytes written by this step. */
	private $raw = 0;

	/** @var string Text not yet written. */
	private $buffer = '';

	/** @var bool */
	private $closed = false;

	/**
	 * Open the file for this step, cut back to `$checkpoint` bytes.
	 *
	 * @throws OperationFailure When the file cannot be opened.
	 */
	public function __construct( string $path, bool $compress, int $checkpoint ) {
		$this->path     = $path;
		$this->compress = $compress;

		// Whatever a step that died wrote past the checkpoint goes first.
		if ( file_exists( $path ) ) {
			$cut = @fopen( $path, 'r+b' );
			if ( false === $cut || ! ftruncate( $cut, max( 0, $checkpoint ) ) ) {
				throw new OperationFailure( __( 'The backup file could not be written', 'durabl' ), '', OperationFailure::CODE_WRITE_FAILED );
			}
			fclose( $cut );
		} elseif ( $checkpoint > 0 ) {
			throw new OperationFailure( __( 'The unfinished backup file is missing', 'durabl' ), '', OperationFailure::CODE_WRITE_FAILED );
		}

		$handle = $compress ? @gzopen( $path, 'ab' . self::LEVEL ) : @fopen( $path, 'ab' );
		if ( false === $handle ) {
			throw new OperationFailure( __( 'The backup file could not be opened', 'durabl' ), '', OperationFailure::CODE_WRITE_FAILED );
		}
		$this->handle = $handle;
	}

	/**
	 * Append text.
	 *
	 * @throws OperationFailure When the disk refuses the bytes.
	 */
	public function write( string $text ): void {
		$this->buffer .= $text;
		$this->raw    += strlen( $text );
		if ( strlen( $this->buffer ) >= self::FLUSH_BYTES ) {
			$this->flush();
		}
	}

	/** Uncompressed bytes this step wrote. */
	public function raw(): int {
		return $this->raw;
	}

	/**
	 * Close the file and answer its size — the next checkpoint.
	 *
	 * @throws OperationFailure When the last bytes could not be flushed: a gzip member left
	 *                          without its trailer would not unpack.
	 */
	public function close(): int {
		if ( ! $this->closed ) {
			$this->flush();
			$this->closed = true;
			$closed       = $this->compress ? gzclose( $this->handle ) : fclose( $this->handle );
			if ( false === $closed ) {
				throw new OperationFailure( __( 'The backup file could not be written. The disk may be full.', 'durabl' ), '', OperationFailure::CODE_DISK_FULL );
			}
		}
		clearstatcache( true, $this->path );

		return (int) @filesize( $this->path );
	}

	/**
	 * Write what was gathered.
	 *
	 * @throws OperationFailure When the disk refuses the bytes.
	 */
	private function flush(): void {
		if ( '' === $this->buffer ) {
			return;
		}
		$length       = strlen( $this->buffer );
		$written      = $this->compress ? gzwrite( $this->handle, $this->buffer ) : fwrite( $this->handle, $this->buffer );
		$this->buffer = '';
		if ( $written !== $length ) {
			throw new OperationFailure( __( 'The backup file could not be written. The disk may be full.', 'durabl' ), '', OperationFailure::CODE_DISK_FULL );
		}
	}
}
