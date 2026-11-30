<?php

namespace Durabl\Plugin\Notifications\Graphics;

defined( 'ABSPATH' ) || exit;

/**
 * The KPI sparkline (`contract/email-graphics/README.md`, section 6): integer arithmetic only,
 * every division truncating toward zero, so the index buffer is the same as the panel's.
 *
 * Memory stays flat: no pixel array. Three counters per subcolumn (1216 each) hold the
 * line, and every output row is built as a string. The input is validated by
 * {@see EmailGraphics}.
 */
class SparklineRenderer {

	private const W  = 304;
	private const H  = 74;
	private const S  = 4;
	private const WS = 1216;
	private const HS = 296;
	private const F  = 16;
	private const YT = 24;
	private const YB = 272;
	private const R  = 4;
	private const G  = 64;

	/** @var MapAssets */
	private $assets;

	public function __construct( MapAssets $assets ) {
		$this->assets = $assets;
	}

	/**
	 * The sparkline PNG: 304×74, every palette entry the accent colour with its index as the
	 * alpha. Null without zlib or without the metadata.
	 *
	 * @param array<int, int|float> $series 2 to 48 validated values.
	 */
	public function render( array $series ): ?string {
		if ( ! $this->zlib_available() ) {
			return null;
		}
		$meta = $this->assets->meta();
		if ( null === $meta ) {
			return null;
		}

		$pixels    = $this->pixels( $series );
		$scanlines = '';
		for ( $row = 0; $row < self::H; $row++ ) {
			$scanlines .= "\x00" . substr( $pixels, $row * self::W, self::W );
		}
		$alpha = '';
		for ( $index = 0; $index < 256; $index++ ) {
			$alpha .= chr( $index );
		}

		return PngWriter::palette_image( self::W, self::H, str_repeat( $meta['colours']['accent'], 256 ), $alpha, $scanlines );
	}

	/**
	 * The index buffer: W*H bytes, row by row, each the pixel's alpha (steps 1–8).
	 *
	 * @param array<int, int|float> $series 2 to 48 validated values.
	 */
	public function pixels( array $series ): string {
		// Step 1.
		$values = array_values( Values::reduce( array_values( $series ) ) );
		$count  = count( $values );
		$low    = PHP_INT_MAX;
		$high   = 0;
		foreach ( $values as $value ) {
			$low  = min( $low, $value );
			$high = max( $high, $value );
		}

		// Step 2: nodes in 1/16 of a subpixel.
		$xs = array();
		$ys = array();
		foreach ( $values as $i => $value ) {
			$xs[] = intdiv( self::WS * $i, $count - 1 ) * self::F;
			$ys[] = $high === $low
				? intdiv( self::YT + self::YB, 2 ) * self::F
				: ( self::YB - intdiv( ( self::YB - self::YT ) * ( $value - $low ), $high - $low ) ) * self::F;
		}

		// Step 3.
		$xs = self::chaikin( self::chaikin( $xs ) );
		$ys = self::chaikin( self::chaikin( $ys ) );

		// Step 4: line height per subcolumn.
		$line = array();
		$last = count( $xs ) - 1;
		$j    = 0;
		for ( $c = 0; $c < self::WS; $c++ ) {
			$xc = 16 * $c + 8;
			while ( $j + 1 < $last && $xs[ $j + 1 ] < $xc ) {
				++$j;
			}
			$line[ $c ] = $ys[ $j ] + intdiv( ( $ys[ $j + 1 ] - $ys[ $j ] ) * ( $xc - $xs[ $j ] ), $xs[ $j + 1 ] - $xs[ $j ] );
		}

		// Step 5: the band of the line per subcolumn, as subrows [top, bottom).
		$top    = array();
		$bottom = array();
		for ( $c = 0; $c < self::WS; $c++ ) {
			$y            = $line[ $c ];
			$a            = $c > 0 ? intdiv( $line[ $c - 1 ] + $y, 2 ) : $y;
			$b            = $c < self::WS - 1 ? intdiv( $y + $line[ $c + 1 ], 2 ) : $y;
			$top[ $c ]    = intdiv( min( $y, $a, $b ) - self::R * self::F + 7, 16 );
			$bottom[ $c ] = intdiv( max( $y, $a, $b ) + self::R * self::F + 7, 16 );
		}
		unset( $line, $xs, $ys );

		// Steps 6–8: coverage, alpha and the buffer, one row string at a time.
		$buffer = '';
		for ( $py = 0; $py < self::H; $py++ ) {
			$sub_top    = self::S * $py;
			$sub_bottom = $sub_top + self::S;
			$gradient   = intdiv( self::G * ( self::H - 1 - $py ), self::H - 1 );
			$row        = '';
			for ( $px = 0; $px < self::W; $px++ ) {
				$line_cover = 0;
				$fill_cover = 0;
				for ( $c = self::S * $px, $end = $c + self::S; $c < $end; $c++ ) {
					$line_cover += max( 0, min( $bottom[ $c ], $sub_bottom ) - max( $top[ $c ], $sub_top ) );
					$fill_cover += max( 0, min( self::HS, $sub_bottom ) - max( $bottom[ $c ], $sub_top ) );
				}
				$line_alpha = intdiv( $line_cover * 255, 16 );
				$fill_alpha = intdiv( $fill_cover * $gradient, 16 );
				$row       .= chr( $line_alpha + intdiv( ( 255 - $line_alpha ) * $fill_alpha, 255 ) );
			}
			$buffer .= $row;
		}

		return $buffer;
	}

	/** Whether zlib can compress the image; a test overrides it. */
	protected function zlib_available(): bool {
		return function_exists( 'gzcompress' );
	}

	/**
	 * One Chaikin smoothing pass that keeps the end points (step 3).
	 *
	 * @param list<int> $points
	 * @return list<int>
	 */
	private static function chaikin( array $points ): array {
		$count  = count( $points );
		$result = array( $points[0] );
		for ( $i = 0; $i < $count - 1; $i++ ) {
			$result[] = intdiv( 3 * $points[ $i ] + $points[ $i + 1 ], 4 );
			$result[] = intdiv( $points[ $i ] + 3 * $points[ $i + 1 ], 4 );
		}
		$result[] = $points[ $count - 1 ];

		return $result;
	}
}
