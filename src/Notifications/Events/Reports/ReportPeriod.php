<?php

namespace Durabl\Plugin\Notifications\Events\Reports;

use Durabl\Plugin\Notifications\Events\EventCatalogue;

defined( 'ABSPATH' ) || exit;

/**
 * The previous full period a report covers (spec D19): yesterday, the previous Monday–Sunday week or the previous
 * calendar month, **in UTC** — the panel's analytics and the request log count in UTC, and one installation has one
 * calendar whatever its blogs' time zones. It starts inclusive and ends exclusive (the start of the next period).
 *
 * A period is **due** from {@see self::DUE_HOUR}:00 UTC on the day it ended, when the late rows of the last hour
 * have reached the aggregates.
 */
final class ReportPeriod {

	/** UTC hour a finished period is reported from. */
	public const DUE_HOUR = 1;

	/** @var string */
	private $frequency;
	/** @var int */
	private $start;
	/** @var int */
	private $end;

	private function __construct( string $frequency, int $start, int $end ) {
		$this->frequency = $frequency;
		$this->start     = $start;
		$this->end       = $end;
	}

	/**
	 * The latest period already due at `$now`.
	 *
	 * @param string $frequency An {@see EventCatalogue::FREQUENCIES} value; anything else is weekly.
	 * @param int    $now       Unix time.
	 */
	public static function latest_due( string $frequency, int $now ): self {
		$local = ( new \DateTimeImmutable( '@' . $now ) )->setTime( 0, 0, 0 );

		switch ( $frequency ) {
			case EventCatalogue::FREQUENCY_DAILY:
				$end  = $local;
				$step = '-1 day';
				break;
			case EventCatalogue::FREQUENCY_MONTHLY:
				$end  = $local->modify( 'first day of this month' )->setTime( 0, 0, 0 );
				$step = 'first day of previous month';
				break;
			default:
				$frequency = EventCatalogue::FREQUENCY_WEEKLY;
				$end       = $local->modify( '-' . ( (int) $local->format( 'N' ) - 1 ) . ' days' );
				$step      = '-7 days';
		}

		// The period that ended at `$end` is reported from 01:00; before that the one before it is the latest.
		if ( $now < $end->setTime( self::DUE_HOUR, 0, 0 )->getTimestamp() ) {
			$end = $end->modify( $step );
		}

		return new self( $frequency, $end->modify( $step )->getTimestamp(), $end->getTimestamp() );
	}

	public function frequency(): string {
		return $this->frequency;
	}

	/**
	 * The calendar period immediately before this one, ending at this period's start.
	 */
	public function previous(): self {
		$end = new \DateTimeImmutable( '@' . $this->start );

		switch ( $this->frequency ) {
			case EventCatalogue::FREQUENCY_DAILY:
				$start = $end->modify( '-1 day' );
				break;
			case EventCatalogue::FREQUENCY_MONTHLY:
				$start = $end->modify( 'first day of previous month' );
				break;
			default:
				$start = $end->modify( '-7 days' );
		}

		return new self( $this->frequency, $start->getTimestamp(), $this->start );
	}

	/** Unix time of the first second covered. */
	public function start_ts(): int {
		return $this->start;
	}

	/** Unix time the period ends at (exclusive). */
	public function end_ts(): int {
		return $this->end;
	}

	/** The start as a UTC mysql timestamp. */
	public function start_utc(): string {
		return gmdate( 'Y-m-d H:i:s', $this->start );
	}

	/** The end as a UTC mysql timestamp. */
	public function end_utc(): string {
		return gmdate( 'Y-m-d H:i:s', $this->end );
	}
}
