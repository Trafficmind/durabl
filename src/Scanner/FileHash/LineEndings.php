<?php

namespace Durabl\Plugin\Scanner\FileHash;

use Durabl\Plugin\Scanner\Checks\FileIndexCheck;
use Durabl\Plugin\Tools\Filesystem\Stream;

defined( 'ABSPATH' ) || exit;

/**
 * Digests of a file with its CRLF line endings turned into LF — what a release file
 * looks like after an FTP client in ASCII mode or a Windows checkout rewrote its line
 * endings. An official file that differs only in that way is still the
 * official file: the bytes are the release's but for a `\r` before each `\n`, which
 * cannot introduce code.
 *
 * Only the CRLF → LF direction can be checked: the official digests are all there is,
 * so a release file that itself ships CRLF and was converted to LF stays `modified`.
 */
class LineEndings {

	private const CHUNK_SIZE = 1048576;

	/**
	 * MD5 and SHA-256 of the bytes with CRLF turned into LF, or null when they hold no
	 * CRLF — the digests would be the ones already compared.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function lf_digests( string $bytes ): ?array {
		if ( false === strpos( $bytes, "\r\n" ) ) {
			return null;
		}
		$lf = str_replace( "\r\n", "\n", $bytes );

		return array( md5( $lf ), hash( 'sha256', $lf ) );
	}

	/**
	 * The same digests for a file on disk, streamed, or null when it holds no CRLF,
	 * cannot be read to the end, is larger than FileIndexCheck::MAX_FILE_SIZE or is a
	 * non-code format (an image or archive has no line endings to rewrite, and reading
	 * one to find out would be the most expensive answer the check can give).
	 *
	 * A first read holding a line ending and no CRLF ends it there: a tool that rewrites
	 * line endings rewrites every one, so a file that starts in LF is a file edited, not
	 * converted — and every locally edited file would otherwise be read whole on every
	 * scan to learn that.
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function lf_file_digests( string $abs ): ?array {
		if ( isset( FileIndexCheck::NON_CODE_EXTENSIONS[ strtolower( (string) pathinfo( $abs, PATHINFO_EXTENSION ) ) ] ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A vanished file is unreadable.
		$size = @filesize( $abs );
		if ( false === $size || $size > FileIndexCheck::MAX_FILE_SIZE ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Hashing a local file; a vanished file is unreadable.
		$handle = @fopen( $abs, 'rb' );
		if ( false === $handle ) {
			return null;
		}

		$md5    = hash_init( 'md5' );
		$sha256 = hash_init( 'sha256' );
		$crlf   = false;
		$carry  = '';
		$first  = true;
		try {
			while ( ! feof( $handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming read of a local file.
				$chunk = Stream::read( $handle, self::CHUNK_SIZE );
				if ( false === $chunk ) {
					return null;
				}
				$chunk = $carry . $chunk;
				// A CR closing the chunk may open a CRLF the next chunk ends.
				$carry = '';
				if ( "\r" === substr( $chunk, -1 ) && ! feof( $handle ) ) {
					$carry = "\r";
					$chunk = (string) substr( $chunk, 0, -1 );
				}
				if ( false !== strpos( $chunk, "\r\n" ) ) {
					$crlf  = true;
					$chunk = str_replace( "\r\n", "\n", $chunk );
				} elseif ( $first && false !== strpos( $chunk, "\n" ) ) {
					return null;
				}
				$first = false;
				hash_update( $md5, $chunk );
				hash_update( $sha256, $chunk );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen above.
			fclose( $handle );
		}
		if ( '' !== $carry ) {
			hash_update( $md5, $carry );
			hash_update( $sha256, $carry );
		}

		return $crlf ? array( hash_final( $md5 ), hash_final( $sha256 ) ) : null;
	}
}
