<?php

namespace Durabl\Plugin\Notifications\Graphics;

defined( 'ABSPATH' ) || exit;

/**
 * Section 5.2 of `contract/email-graphics/README.md`: the map zoomed to one country, with a pin on
 * the place or, without one, on the country's default pin pixel. A place outside the view or off
 * the country as the map draws it (an exclave, an island the map lacks) gives no image, and the
 * caller draws the highlighted world map instead.
 *
 * The file is checked (sha256 and structure), decoded to its 0/1/2 index raster, the pin sprite is
 * composited into the indices with integer arithmetic, and the result is written as a new
 * palette PNG whose `tRNS` makes the background and the borders transparent; over them the pin's
 * shadow and edges are part transparent. The index raster, the `PLTE` data and the `tRNS` data
 * match the reference engine's byte for byte (the `focus` cases of `fixtures.json`); the deflate
 * output may differ.
 *
 * @phpstan-import-type Focus from MapAssets
 * @phpstan-import-type FocusEntry from MapAssets
 */
class FocusMapRenderer {

	/** Offset of the first chunk after the eight signature bytes. */
	private const FIRST_CHUNK = 8;

	/** How far, in pixels on each axis, the country may lie from the pin pixel (step 4). */
	private const PLACE_REACH = 8;

	/** @var MapAssets */
	private $assets;

	/** @var FocusMapFiles */
	private $files;

	/** @var float|null */
	private static $radians = null;

	public function __construct( MapAssets $assets, FocusMapFiles $files ) {
		$this->assets = $assets;
		$this->files  = $files;
	}

	/**
	 * The pinned focus map as a PNG, or null for "no image".
	 *
	 * @param string    $code         A valid uppercase ISO code.
	 * @param int|null  $latitude_e4  The place's latitude in ten-thousandths of a degree, or null.
	 * @param int|null  $longitude_e4 The place's longitude in ten-thousandths of a degree, or null.
	 */
	public function render( string $code, ?int $latitude_e4, ?int $longitude_e4 ): ?string {
		$pinned = $this->pinned( $code, $latitude_e4, $longitude_e4 );
		if ( null === $pinned ) {
			return null;
		}
		$focus = $this->assets->focus();
		if ( null === $focus ) {
			return null;
		}

		$compressed = gzcompress( $pinned['scanlines'], 9 );
		if ( false === $compressed ) {
			return null;
		}

		return PngWriter::SIGNATURE
			. PngWriter::chunk( 'IHDR', pack( 'NNCCCCC', $focus['width'], $focus['height'], 8, 3, 0, 0, 0 ) )
			. PngWriter::chunk( 'PLTE', $pinned['palette'] )
			. PngWriter::chunk( 'tRNS', $pinned['alpha'] )
			. PngWriter::chunk( 'IDAT', $compressed )
			. PngWriter::chunk( 'IEND', '' );
	}

	/**
	 * The palette data, the alpha of each palette entry and the filtered rows (filter type 0) of
	 * the pinned map, or null.
	 *
	 * @return array{palette: string, alpha: string, scanlines: string}|null
	 */
	public function pinned( string $code, ?int $latitude_e4, ?int $longitude_e4 ): ?array {
		$focus = $this->assets->focus();
		$meta  = $this->assets->meta();
		$entry = $this->assets->focus_entry( $code );
		if ( null === $focus || null === $meta || null === $entry ) {
			return null;
		}

		$file = $this->files->get( $entry['code'], $entry['sha256'] );
		if ( null === $file ) {
			return null;
		}
		$decoded = self::decode( $file, $focus['width'], $focus['height'] );
		if ( null === $decoded ) {
			return null;
		}

		list( $palette, $rows ) = $decoded;
		$tip                    = self::pin_pixel( $focus, $entry, $latitude_e4, $longitude_e4, $rows );
		if ( null === $tip ) {
			return null;
		}
		$accent    = $meta['colours']['accent'];
		$positions = array();
		foreach ( $palette as $index => $colour ) {
			$key = self::key( $colour );
			if ( ! isset( $positions[ $key ] ) ) {
				$positions[ $key ] = $index;
			}
		}

		$width  = $focus['width'];
		$height = $focus['height'];
		$pin    = $focus['pin'];
		$sprite = $pin['pixels'];
		for ( $j = 0; $j < $pin['height']; $j++ ) {
			$y = $tip[1] + $pin['y'] + $j;
			if ( $y < 0 || $y >= $height ) {
				continue;
			}
			for ( $i = 0; $i < $pin['width']; $i++ ) {
				$x = $tip[0] + $pin['x'] + $i;
				if ( $x < 0 || $x >= $width ) {
					continue;
				}
				$p      = 3 * ( $j * $pin['width'] + $i );
				$shadow = ord( $sprite[ $p ] );
				$fill   = ord( $sprite[ $p + 1 ] );
				$stroke = ord( $sprite[ $p + 2 ] );
				if ( 0 === $shadow && 0 === $fill && 0 === $stroke ) {
					continue;
				}

				$offset = $y * ( $width + 1 ) + 1 + $x;
				$index  = ord( $rows[ $offset ] );
				$below  = 0 === $index ? array( 0, 0, 0 ) : $palette[ $index ];
				$colour = array(
					self::blend( $below[0], ord( $accent[0] ), $shadow, $fill, $stroke ),
					self::blend( $below[1], ord( $accent[1] ), $shadow, $fill, $stroke ),
					self::blend( $below[2], ord( $accent[2] ), $shadow, $fill, $stroke ),
					255,
				);
				if ( 0 === $index ) {
					$colour = self::unpremultiply( $colour, $shadow, $fill, $stroke );
				}
				$rows[ $offset ] = chr( self::index_of( $colour, $palette, $positions ) );
			}
		}

		$data  = '';
		$alpha = '';
		foreach ( $palette as $colour ) {
			$data  .= chr( $colour[0] ) . chr( $colour[1] ) . chr( $colour[2] );
			$alpha .= chr( $colour[3] );
		}

		return array(
			'palette'   => $data,
			'alpha'     => $alpha,
			'scanlines' => $rows,
		);
	}

	/**
	 * The pin pixel (step 4): the place projected into the view and clamped to the margins, or the
	 * entry's default pixel without a usable place. Null for a place outside the view, or one with
	 * no pixel of the country within {@see self::PLACE_REACH} of the clamped pixel.
	 *
	 * @param Focus      $focus
	 * @param FocusEntry $entry
	 * @param string     $rows  The decoded rows, each led by its filter byte.
	 * @return array{0: int, 1: int}|null
	 */
	private static function pin_pixel( array $focus, array $entry, ?int $latitude_e4, ?int $longitude_e4, string $rows ): ?array {
		$fallback = array( $entry['pin_x'], $entry['pin_y'] );
		if (
			null === $latitude_e4 || null === $longitude_e4
			|| $latitude_e4 < -900000 || $latitude_e4 > 900000
			|| $longitude_e4 < -1800000 || $longitude_e4 > 1800000
		) {
			return $fallback;
		}

		if ( null === self::$radians ) {
			self::$radians = M_PI / 180;
		}
		$lambda = ( $longitude_e4 / 10000.0 ) * self::$radians;
		$phi    = ( $latitude_e4 / 10000.0 ) * self::$radians;
		$x      = $focus['scale'] * $lambda + $focus['tx'];
		$y      = $focus['ty'] - $focus['scale'] * ( 1.25 * log( tan( M_PI / 4 + 0.4 * $phi ) ) );
		$fx     = $entry['zoom'] * $x - $entry['left'];
		$fy     = $entry['zoom'] * $y - $entry['top'];
		$period = 2 * M_PI * $focus['scale'] * $entry['zoom'];
		if ( $fx < 0 ) {
			$fx += $period;
		} elseif ( $fx >= $focus['width'] ) {
			$fx -= $period;
		}
		if ( ! is_finite( $fx ) || ! is_finite( $fy ) ) {
			return null;
		}

		$px = (int) floor( $fx );
		$py = (int) floor( $fy );
		if ( $px < 0 || $py < 0 || $px >= $focus['width'] || $py >= $focus['height'] ) {
			return null;
		}

		$x     = min( $focus['width'] - $focus['side'] - 1, max( $focus['side'], $px ) );
		$y     = min( $focus['height'] - $focus['bottom'] - 1, max( $focus['top'], $py ) );
		$left  = max( 0, $x - self::PLACE_REACH );
		$count = min( $focus['width'] - 1, $x + self::PLACE_REACH ) - $left + 1;
		$last  = min( $focus['height'] - 1, $y + self::PLACE_REACH );
		for ( $row = max( 0, $y - self::PLACE_REACH ); $row <= $last; $row++ ) {
			if ( strcspn( $rows, "\x02", $row * ( $focus['width'] + 1 ) + 1 + $left, $count ) < $count ) {
				return array( $x, $y );
			}
		}

		return null;
	}

	/**
	 * One channel of a pin pixel (step 5): the shadow, then the fill in the accent colour, then the
	 * white stroke over the map's colour `$below`.
	 */
	private static function blend( int $below, int $accent, int $shadow, int $fill, int $stroke ): int {
		$value = intdiv( $below * ( 255 - $shadow ) + 127, 255 );
		$value = intdiv( $value * ( 255 - $fill ) + $accent * $fill + 127, 255 );

		return intdiv( $value * ( 255 - $stroke ) + 255 * $stroke + 127, 255 );
	}

	/**
	 * A pin pixel over the transparent background (step 5): `$premultiplied` is the blend over
	 * black, the pin's colour premultiplied by its alpha, which the same layers give over 0.
	 *
	 * @param array{0: int, 1: int, 2: int, 3: int} $premultiplied
	 * @return array{0: int, 1: int, 2: int, 3: int}
	 */
	private static function unpremultiply( array $premultiplied, int $shadow, int $fill, int $stroke ): array {
		$alpha = intdiv( $shadow * ( 255 - $fill ) + 255 * $fill + 127, 255 );
		$alpha = intdiv( $alpha * ( 255 - $stroke ) + 255 * $stroke + 127, 255 );
		$half  = intdiv( $alpha, 2 );

		return array(
			min( 255, intdiv( $premultiplied[0] * 255 + $half, $alpha ) ),
			min( 255, intdiv( $premultiplied[1] * 255 + $half, $alpha ) ),
			min( 255, intdiv( $premultiplied[2] * 255 + $half, $alpha ) ),
			$alpha,
		);
	}

	/**
	 * The palette (index 0 transparent, the others opaque) and the filtered rows of a focus map
	 * file (steps 2 and 3), or null when its structure is not exactly the contract's.
	 *
	 * @return array{0: list<array{0: int, 1: int, 2: int, 3: int}>, 1: string}|null
	 */
	private static function decode( string $png, int $width, int $height ): ?array {
		if ( PngWriter::SIGNATURE !== substr( $png, 0, self::FIRST_CHUNK ) ) {
			return null;
		}

		$chunks = array();
		$offset = self::FIRST_CHUNK;
		$length = strlen( $png );
		while ( $offset < $length ) {
			if ( $length < $offset + 12 ) {
				return null;
			}
			$size = unpack( 'N', (string) substr( $png, $offset, 4 ) );
			$size = is_array( $size ) ? (int) $size[1] : -1;
			if ( $size < 0 || $length < $offset + 12 + $size ) {
				return null;
			}
			$type = (string) substr( $png, $offset + 4, 4 );
			$data = (string) substr( $png, $offset + 8, $size );
			if ( ! hash_equals( PngWriter::crc( $type . $data ), (string) substr( $png, $offset + 8 + $size, 4 ) ) ) {
				return null;
			}
			$chunks[] = array( $type, $data );
			$offset  += 12 + $size;
			if ( 'IEND' === $type ) {
				break;
			}
		}
		if ( $offset !== $length ) {
			return null;
		}

		$order = implode( ' ', array_column( $chunks, 0 ) );
		if ( 1 !== preg_match( '/^IHDR PLTE (?:IDAT )+IEND$/D', $order ) || 13 !== strlen( $chunks[0][1] ) || 9 !== strlen( $chunks[1][1] ) ) {
			return null;
		}
		$header = unpack( 'Nwidth/Nheight/Cdepth/Ctype/Ccompression/Cfilter/Cinterlace', $chunks[0][1] );
		if (
			! is_array( $header ) || $width !== $header['width'] || $height !== $header['height']
			|| 8 !== $header['depth'] || 3 !== $header['type'] || 0 !== $header['compression'] || 0 !== $header['filter'] || 0 !== $header['interlace']
		) {
			return null;
		}

		$idat = '';
		foreach ( $chunks as $chunk ) {
			if ( 'IDAT' === $chunk[0] ) {
				$idat .= $chunk[1];
			}
		}
		$expected = $height * ( $width + 1 );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- gzuncompress warns on corrupt input; the false return is the signal.
		$rows = @gzuncompress( $idat, $expected + 1 );
		if ( ! is_string( $rows ) || strlen( $rows ) !== $expected || strspn( $rows, "\x00\x01\x02" ) !== $expected ) {
			return null;
		}
		for ( $y = 0; $y < $height; $y++ ) {
			if ( "\x00" !== $rows[ $y * ( $width + 1 ) ] ) {
				return null;
			}
		}

		$palette = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$palette[] = array( ord( $chunks[1][1][ 3 * $i ] ), ord( $chunks[1][1][ 3 * $i + 1 ] ), ord( $chunks[1][1][ 3 * $i + 2 ] ), 0 === $i ? 0 : 255 );
		}

		return array( $palette, $rows );
	}

	/**
	 * The palette index of a colour and its alpha (step 5): an equal entry, else a new entry while
	 * there is room, else the nearest by squared distance, the lowest index on a tie.
	 *
	 * @param array{0: int, 1: int, 2: int, 3: int}       $colour
	 * @param list<array{0: int, 1: int, 2: int, 3: int}> $palette
	 * @param array<string, int>                          $positions
	 */
	private static function index_of( array $colour, array &$palette, array &$positions ): int {
		$key = self::key( $colour );
		if ( isset( $positions[ $key ] ) ) {
			return $positions[ $key ];
		}
		if ( count( $palette ) < 256 ) {
			$palette[]         = $colour;
			$positions[ $key ] = count( $palette ) - 1;

			return $positions[ $key ];
		}

		$best     = 0;
		$distance = PHP_INT_MAX;
		foreach ( $palette as $index => $candidate ) {
			$d = ( $candidate[0] - $colour[0] ) ** 2 + ( $candidate[1] - $colour[1] ) ** 2 + ( $candidate[2] - $colour[2] ) ** 2 + ( $candidate[3] - $colour[3] ) ** 2;
			if ( $d < $distance ) {
				$best     = $index;
				$distance = $d;
			}
		}

		return $best;
	}

	/**
	 * A colour and its alpha as a four-byte string, which stays exact on 32-bit PHP.
	 *
	 * @param array{0: int, 1: int, 2: int, 3: int} $colour
	 */
	private static function key( array $colour ): string {
		return chr( $colour[0] ) . chr( $colour[1] ) . chr( $colour[2] ) . chr( $colour[3] );
	}
}
