<?php

namespace Durabl\Plugin\Notifications\Graphics;

defined( 'ABSPATH' ) || exit;

/**
 * The input values of the email graphics and their reduction
 * (`contract/email-graphics/README.md`, section 2).
 *
 * A value is a non-negative integer up to 2^53 − 1. On 32-bit PHP a value above
 * `PHP_INT_MAX` arrives as a `float`, so every step here is exact for an integral `float` too.
 */
final class Values {

	/** The largest accepted value: 2^53 − 1, exact as an `int` and as a `float`. */
	public const MAX = 9007199254740991;

	/** Every reduced value is below this bound. */
	private const REDUCED_BOUND = 32768;

	/**
	 * Whether `$value` is a valid input value: a non-negative `int`, or a finite `float`
	 * equal to its own `floor()`, not greater than {@see self::MAX}.
	 *
	 * @param mixed $value
	 */
	public static function is_value( $value ): bool {
		if ( is_int( $value ) ) {
			return $value >= 0 && $value <= self::MAX;
		}
		if ( is_float( $value ) ) {
			return is_finite( $value ) && $value >= 0 && floor( $value ) === $value && $value <= self::MAX;
		}

		return false;
	}

	/**
	 * `reduce(values)`: divide every value by the smallest power of two 2^k that brings the
	 * maximum below 32768, rounding down. The keys are kept.
	 *
	 * A division of an integral `float` up to 2^53 by a power of two is exact, and so is its
	 * `floor()`, so the result is the same on 32-bit and 64-bit PHP.
	 *
	 * @template K of array-key
	 * @param array<K, int|float> $values Valid values ({@see self::is_value()}).
	 * @return array<K, int> Every value below 32768.
	 */
	public static function reduce( array $values ): array {
		$max = 0;
		foreach ( $values as $value ) {
			if ( $value > $max ) {
				$max = $value;
			}
		}

		$divisor = 1.0;
		while ( floor( $max / $divisor ) >= self::REDUCED_BOUND ) {
			$divisor *= 2.0;
		}

		$reduced = array();
		foreach ( $values as $key => $value ) {
			$reduced[ $key ] = (int) floor( $value / $divisor );
		}

		return $reduced;
	}
}
