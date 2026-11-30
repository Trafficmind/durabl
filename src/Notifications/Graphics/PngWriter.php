<?php

namespace Durabl\Plugin\Notifications\Graphics;

defined( 'ABSPATH' ) || exit;

/**
 * Writes PNG chunks and palette images without an image library.
 *
 * The CRC comes from `hash( 'crc32b', …, true )`, which is big-endian on every platform;
 * PHP's `crc32()` is signed on 32-bit PHP.
 */
final class PngWriter {

	/** The eight bytes every PNG file starts with. */
	public const SIGNATURE = "\x89PNG\r\n\x1a\n";

	/** One chunk: data length, type, data and the CRC of type and data. */
	public static function chunk( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . self::crc( $type . $data );
	}

	/** The CRC-32 of `$bytes` as four big-endian bytes. */
	public static function crc( string $bytes ): string {
		return hash( 'crc32b', $bytes, true );
	}

	/**
	 * An 8-bit palette image with transparency: IHDR, PLTE, tRNS, one IDAT, IEND.
	 *
	 * Null when the data cannot be compressed. The caller checks that `gzcompress()` exists.
	 *
	 * @param string $palette   RGB triples, at most 256.
	 * @param string $alpha     One alpha byte per palette entry, at most as many entries.
	 * @param string $scanlines The rows of the image, each preceded by its filter byte.
	 */
	public static function palette_image( int $width, int $height, string $palette, string $alpha, string $scanlines ): ?string {
		$compressed = gzcompress( $scanlines, 9 );
		if ( false === $compressed ) {
			return null;
		}

		// Bit depth 8, colour type 3 (palette), compression 0, filter 0, no interlace.
		$header = pack( 'NNCCCCC', $width, $height, 8, 3, 0, 0, 0 );

		return self::SIGNATURE
			. self::chunk( 'IHDR', $header )
			. self::chunk( 'PLTE', $palette )
			. self::chunk( 'tRNS', $alpha )
			. self::chunk( 'IDAT', $compressed )
			. self::chunk( 'IEND', '' );
	}
}
