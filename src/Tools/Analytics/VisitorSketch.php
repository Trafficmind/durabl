<?php
namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * A HyperLogLog sketch of the distinct visitors of one day: a few kilobytes that can be
 * merged with other days' sketches to estimate the distinct visitors of a whole window.
 *
 * It exists for one comparison. The Users change of a 30-day window needs the distinct
 * visitors of the 30 days before it, and distinct counts do not add up across days. The
 * visitor rows that could answer it exactly cost a row per visitor per day, which grows
 * with traffic; a sketch costs the same few kilobytes however many visitors the day had.
 * The current window stays an exact count; only the previous one is estimated, to about
 * 2% (one standard deviation, unbiased); up to a dozen or so visitors it is exact.
 *
 * The register of a visitor comes from its `ip_hash`, the first 8 bytes of an MD5, which
 * is uniform already: the first 12 bits pick one of 4 096 registers, the 52 bits after
 * them give a rank, the position of the first set bit plus one. The same arithmetic runs
 * in SQL when a day is sketched ({@see \Durabl\Plugin\Repository\TrafficAggregatesRepository::visitor_day_registers()}),
 * so that PHP never sees a visitor, only at most 4 096 (register, rank) pairs. The two must
 * not drift: `VisitorSketchTest` holds this class's reference of that arithmetic to the
 * estimator's accuracy, and the SQL is documented next to its statement.
 *
 * A sketch is stored as `[type byte][payload]`: type 1 lists only the registers in use as
 * (index high byte, index low byte, rank) triples, which is the small form for a quiet day;
 * type 2 holds all 4 096 ranks, one byte each. The list form is used while it is the
 * shorter of the two.
 */
final class VisitorSketch {

	/** Bits of the hash that choose a register. */
	public const PRECISION = 12;

	/** Registers a sketch has: 2^PRECISION. */
	public const REGISTERS = 4096;

	/** Bits of the hash that give the rank. */
	public const RANK_BITS = 52;

	/** Largest rank: every one of the RANK_BITS bits zero. */
	public const RANK_MAX = 53;

	/**
	 * The mask of the RANK_BITS low bits, 2^52 - 1, as the digits SQL reads. A string, not
	 * an int: on a 32-bit PHP the number is a float, and a float would reach the statement
	 * as `4.5035996273705E+15`.
	 */
	public const RANK_MASK_SQL = '4503599627370495';

	private const TYPE_LIST  = 1;
	private const TYPE_DENSE = 2;

	/**
	 * Encode a sketch, registers in use only.
	 *
	 * @param array<int,int> $registers Register index => rank (1..RANK_MAX); absent or 0 is unused.
	 * @return string Binary, at most 1 + REGISTERS bytes.
	 */
	public static function encode( array $registers ): string {
		$used = array();
		foreach ( $registers as $index => $rank ) {
			$index = (int) $index;
			$rank  = (int) $rank;
			if ( $rank > 0 && $index >= 0 && $index < self::REGISTERS ) {
				$used[ $index ] = min( $rank, self::RANK_MAX );
			}
		}

		ksort( $used );

		if ( count( $used ) * 3 < self::REGISTERS ) {
			$out = chr( self::TYPE_LIST );
			foreach ( $used as $index => $rank ) {
				$out .= chr( $index >> 8 ) . chr( $index & 255 ) . chr( $rank );
			}

			return $out;
		}

		$out = chr( self::TYPE_DENSE );
		for ( $i = 0; $i < self::REGISTERS; $i++ ) {
			$out .= chr( $used[ $i ] ?? 0 );
		}

		return $out;
	}

	/**
	 * Decode a stored sketch into the registers in use. Anything malformed decodes to
	 * nothing rather than to a wrong figure: a day that cannot be read is a day missing.
	 *
	 * @param string $bytes What {@see self::encode()} returned.
	 * @return array<int,int> Register index => rank, in use only.
	 */
	public static function decode( string $bytes ): array {
		$out = array();
		self::merge_encoded( $out, $bytes );

		return $out;
	}

	/**
	 * Merge a stored sketch straight into registers, keeping the larger rank of each — what
	 * {@see self::merge()} of its {@see self::decode()} gives, in one pass: a Network Admin
	 * read merges a sketch per blog per day, and building each one's array first was most of
	 * its cost. Malformed bytes merge nothing.
	 *
	 * @param array<int,int> $into  Registers merged into, by reference.
	 * @param string         $bytes What {@see self::encode()} returned.
	 * @return bool Whether the bytes were a sketch holding a register in use.
	 */
	public static function merge_encoded( array &$into, string $bytes ): bool {
		$payload = strlen( $bytes ) - 1;
		if ( $payload < 1 ) {
			return false;
		}

		$type = ord( $bytes[0] );
		$list = self::TYPE_LIST === $type && 0 === $payload % 3;
		if ( ! $list && ! ( self::TYPE_DENSE === $type && self::REGISTERS === $payload ) ) {
			return false;
		}

		// One native call for every byte, keyed from 1 — no per-byte `ord()`.
		$values = unpack( 'C*', $bytes, 1 );
		if ( false === $values ) {
			return false;
		}
		/** @var array<int,int> $values `C*` answers one int byte per position. */

		$used = false;

		if ( $list ) {
			for ( $at = 1; $at <= $payload; $at += 3 ) {
				$index = ( $values[ $at ] << 8 ) | $values[ $at + 1 ];
				$rank  = $values[ $at + 2 ];
				if ( $index < self::REGISTERS && $rank > 0 && $rank <= self::RANK_MAX ) {
					$used = true;
					if ( $rank > ( $into[ $index ] ?? 0 ) ) {
						$into[ $index ] = $rank;
					}
				}
			}

			return $used;
		}

		foreach ( $values as $position => $rank ) {
			if ( $rank > 0 && $rank <= self::RANK_MAX ) {
				$used  = true;
				$index = $position - 1;
				if ( $rank > ( $into[ $index ] ?? 0 ) ) {
					$into[ $index ] = $rank;
				}
			}
		}

		return $used;
	}

	/**
	 * Merge one sketch's registers into another's, keeping the larger rank of each: the
	 * sketch of the union of the two visitor sets.
	 *
	 * @param array<int,int> $into     Registers merged into, by reference.
	 * @param array<int,int> $addition Registers to add.
	 */
	public static function merge( array &$into, array $addition ): void {
		foreach ( $addition as $index => $rank ) {
			if ( $rank > ( $into[ $index ] ?? 0 ) ) {
				$into[ $index ] = $rank;
			}
		}
	}

	/**
	 * Estimated distinct visitors of a sketch.
	 *
	 * Linear counting while its own estimate is within 3 x the register count, the standard
	 * HyperLogLog estimate above that. The usual switch point is 2.5 x, taken on the
	 * standard estimate, and measured on 40 simulated sketches at each size it leaves a bias
	 * of about +2% around ten thousand visitors, where this switch, taken on the linear
	 * estimate, leaves none: the error there is its spread, about 2%, with the worst of those
	 * runs near 4%.
	 *
	 * @param array<int,int> $registers Register index => rank, in use only.
	 */
	public static function estimate( array $registers ): int {
		$m    = self::REGISTERS;
		$sum  = 0.0;
		$used = 0;

		foreach ( $registers as $rank ) {
			if ( $rank > 0 ) {
				$sum += 2.0 ** -$rank;
				++$used;
			}
		}

		$zeros = $m - $used;
		$sum  += $zeros; // An empty register contributes 2^0.

		if ( $zeros > 0 ) {
			$linear = $m * log( $m / $zeros );

			if ( $linear <= 3.0 * $m ) {
				return (int) round( $linear );
			}
		}

		return (int) round( ( 0.7213 / ( 1 + 1.079 / $m ) ) * $m * $m / $sum );
	}
}
