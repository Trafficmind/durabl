<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;

defined( 'ABSPATH' ) || exit;

/**
 * The sparkline grid of a scheduled report: one point per UTC hour of a daily report and one
 * per UTC day of a weekly or monthly report, ascending, current period only. Both reports
 * build and check their card series here.
 */
final class ReportSeries {

	/** Whether the period `[$since, $until)` is one day, drawn hour by hour. */
	public static function hourly( int $since, int $until ): bool {
		return DAY_IN_SECONDS === $until - $since;
	}

	/** The aggregate tier whose buckets are the period's points. */
	public static function resolution( int $since, int $until ): string {
		return self::hourly( $since, $until ) ? AnalyticsTier::RES_H1 : AnalyticsTier::RES_D1;
	}

	/** The raw history's bucket size for the period's points: `hour` or `day`. */
	public static function grouping( int $since, int $until ): string {
		return self::hourly( $since, $until ) ? 'hour' : 'day';
	}

	/** The seconds one point covers. */
	public static function step( int $since, int $until ): int {
		return self::hourly( $since, $until ) ? HOUR_IN_SECONDS : DAY_IN_SECONDS;
	}

	/** The number of points of the period; 0 for a range that is not whole hours or days. */
	public static function size( int $since, int $until ): int {
		$step = self::step( $since, $until );

		return $until > $since && 0 === ( $until - $since ) % $step ? intdiv( $until - $since, $step ) : 0;
	}

	/** The UTC start of the point a timestamp falls in. */
	public static function bucket( int $timestamp, int $since, int $until ): int {
		return $timestamp - ( ( $timestamp - $since ) % self::step( $since, $until ) );
	}

	/**
	 * A map of UTC bucket starts (mysql timestamps) to counts as the period's series, a
	 * bucket that holds no row being zero. `null` (an unreadable source) stays `null`.
	 *
	 * @param array<string,int>|null $counts
	 * @return array<int,int>|null
	 */
	public static function fill( ?array $counts, int $since, int $until ): ?array {
		if ( null === $counts ) {
			return null;
		}

		$step   = self::step( $since, $until );
		$series = array();
		for ( $bucket = $since; $bucket < $until; $bucket += $step ) {
			$series[] = max( 0, (int) ( $counts[ gmdate( 'Y-m-d H:i:s', $bucket ) ] ?? 0 ) );
		}

		return $series;
	}

	/**
	 * Aggregate rows (`period` + `$metric`) as the period's zero-filled series.
	 *
	 * @param array<int,array<string,mixed>>|null $rows
	 * @return array<int,int>|null
	 */
	public static function from_rows( ?array $rows, string $metric, int $since, int $until ): ?array {
		if ( null === $rows ) {
			return null;
		}

		$counts = array();
		foreach ( $rows as $row ) {
			$period            = (string) ( $row['period'] ?? '' );
			$counts[ $period ] = ( $counts[ $period ] ?? 0 ) + max( 0, (int) ( $row[ $metric ] ?? 0 ) );
		}

		return self::fill( $counts, $since, $until );
	}

	/**
	 * Locally blocked requests per point, from the `system_type` aggregate Web Firewall
	 * reads (`h1` for a day, `d1` for a week or month), over every blog of the network.
	 * `null` means the aggregate could not be read.
	 *
	 * @return array<int,int>|null
	 */
	public static function blocked_requests( int $since, int $until ): ?array {
		return self::from_rows(
			TrafficAggregateQueries::dimension_label_series_between(
				TrafficDimensions::DIM_SYSTEM_TYPE,
				RequestLogType::SYSTEM_TYPES_BLOCK,
				self::resolution( $since, $until ),
				$since,
				$until,
				'requests',
				true
			),
			'requests',
			$since,
			$until
		);
	}

	/**
	 * A ratio per point whose bucket without a measurement (`null`) repeats the nearest
	 * measured point before it, leading ones the first measured point: a bucket nobody
	 * requested has no ratio, and drawing it as zero would show a drop that never happened.
	 * `null` when no point was measured.
	 *
	 * @param array<int,int|null> $values
	 * @return array<int,int>|null
	 */
	public static function carry_forward( array $values ): ?array {
		$measured = array_values( array_filter( $values, 'is_int' ) );
		if ( array() === $measured ) {
			return null;
		}

		$last   = $measured[0];
		$series = array();
		foreach ( $values as $value ) {
			$last     = is_int( $value ) ? $value : $last;
			$series[] = $last;
		}

		return $series;
	}

	/**
	 * A card's measured series as drawn: non-negative integers, exactly `$size` of them
	 * (when `$size` is given); anything else is no series.
	 *
	 * @param mixed $values
	 * @return array<int,int>
	 */
	public static function integers( $values, ?int $size = null ): array {
		if ( ! is_array( $values ) || ( null !== $size && count( $values ) !== $size ) ) {
			return array();
		}
		foreach ( $values as $value ) {
			if ( ! is_int( $value ) || $value < 0 ) {
				return array();
			}
		}

		return array_values( $values );
	}
}
