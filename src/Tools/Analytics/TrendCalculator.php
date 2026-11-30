<?php

namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Calculates the direction and absolute percentage change between two values.
 */
final class TrendCalculator {

	/**
	 * Calculate a trend from current and previous totals.
	 *
	 * @return array{direction: string, percent: float}
	 */
	public static function calc( int $current, int $previous ): array {
		if ( 0 === $previous ) {
			return array(
				'direction' => $current > 0 ? 'up' : 'same',
				'percent'   => $current > 0 ? 100.0 : 0.0,
			);
		}

		$delta = ( $current - $previous ) / $previous * 100;

		return array(
			'direction' => $delta > 0 ? 'up' : ( $delta < 0 ? 'down' : 'same' ),
			'percent'   => round( abs( $delta ), 2 ),
		);
	}
}
