<?php

namespace Durabl\Plugin\Notifications\Graphics;

defined( 'ABSPATH' ) || exit;

/**
 * The world maps of the emails (`contract/email-graphics/README.md`, sections 4 and 5): a
 * copy of the base map with only the PLTE data and its CRC replaced. No pixel is drawn and
 * nothing is compressed, so the bytes are the same as the panel's.
 *
 * The input is validated by {@see EmailGraphics}.
 */
class MapRenderer {

	/** @var MapAssets */
	private $assets;

	public function __construct( MapAssets $assets ) {
		$this->assets = $assets;
	}

	/**
	 * The choropleth: each listed country filled by its level, 1 to 5. Null when no known
	 * country has a sum above zero, or the base map is not available.
	 *
	 * @param array<int, array{country: string, value: int|float}> $entries Validated entries with distinct codes.
	 */
	public function choropleth( array $entries ): ?string {
		$meta = $this->assets->meta();
		if ( null === $meta ) {
			return null;
		}

		// Codes that share an index (a territory and its metropolis) add up; the sum saturates.
		$sums = array();
		foreach ( $entries as $entry ) {
			$index = $meta['countries'][ $entry['country'] ] ?? null;
			if ( null === $index ) {
				continue;
			}
			$sum = ( $sums[ $index ] ?? 0 ) + $entry['value'];
			// A float sum of two values up to 2^53 - 1 that truly exceeds the cap rounds to
			// 2^53 or more, so this comparison saturates it correctly.
			if ( $sum > Values::MAX ) {
				$sum = Values::MAX;
			}
			$sums[ $index ] = $sum;
		}

		$sums = array_filter(
			$sums,
			static function ( $sum ): bool {
				return $sum > 0;
			}
		);
		if ( array() === $sums ) {
			return null;
		}

		$reduced = Values::reduce( $sums );
		$max     = 0;
		foreach ( $reduced as $sum ) {
			$max = max( $max, $sum );
		}
		if ( 0 === $max ) {
			return null;
		}
		$palette = $this->base_palette( $meta['colours'] );
		foreach ( $reduced as $index => $sum ) {
			$level   = max( 1, intdiv( 5 * $sum + $max - 1, $max ) );
			$palette = substr_replace( $palette, $meta['colours']['levels'][ $level - 1 ], 3 * $index, 3 );
		}

		return $this->with_palette( $palette );
	}

	/**
	 * The highlight: one country in the accent colour. Null for a code the map does not
	 * draw, or when the base map is not available.
	 *
	 * @param string $country A validated ISO 3166-1 alpha-2 code.
	 */
	public function highlight( string $country ): ?string {
		$meta  = $this->assets->meta();
		$index = null !== $meta ? ( $meta['countries'][ $country ] ?? null ) : null;
		if ( null === $meta || null === $index ) {
			return null;
		}

		$palette = substr_replace( $this->base_palette( $meta['colours'] ), $meta['colours']['accent'], 3 * $index, 3 );

		return $this->with_palette( $palette );
	}

	/**
	 * Index 0 in the background colour, every other index in the land colour.
	 *
	 * @param array{background: string, land: string} $colours
	 */
	private function base_palette( array $colours ): string {
		return $colours['background'] . str_repeat( $colours['land'], 255 );
	}

	/** The base map with the 768 PLTE data bytes and the 4 CRC bytes replaced; nothing else changes. */
	private function with_palette( string $palette ): ?string {
		$meta = $this->assets->meta();
		$base = $this->assets->base_map();
		if ( null === $meta || null === $base || MapAssets::PLTE_LENGTH !== strlen( $palette ) ) {
			return null;
		}

		return substr_replace( $base, $palette . PngWriter::crc( 'PLTE' . $palette ), $meta['plte_offset'], MapAssets::PLTE_LENGTH + 4 );
	}
}
