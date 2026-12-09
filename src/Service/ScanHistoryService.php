<?php

namespace Durabl\Plugin\Service;

use DateTimeImmutable;
use DateTimeZone;
use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\Repository\ScanHistoryRepository;
use Durabl\Plugin\Scanner\ScanStatus;

defined( 'ABSPATH' ) || exit;

/**
 * The files each complete scan run scanned, for the Malware scan card's history chart.
 *
 * Kept apart from `scan_runs`: retention keeps one complete run there, this keeps the
 * chart's window of them, at most {@see self::MAX_ENTRIES}.
 *
 * The window is the only time boundary: it starts at the site's midnight
 * {@see self::WINDOW_DAYS} − 1 calendar days before today ({@see self::window_start()}).
 * The chart reads from that moment and the trim deletes only what finished before it,
 * so a daylight saving time change inside the window never cuts its first day short.
 */
class ScanHistoryService {

	public const MAX_ENTRIES = 1000;
	/** The chart's scale and the history's retention: today and the days before it, one slot each. */
	public const WINDOW_DAYS = 30;

	private const DB_FORMAT = 'Y-m-d H:i:s';

	/** @var ScanHistoryRepository */
	private $history;
	/** @var ScanStatus */
	private $status;

	public function __construct( ScanHistoryRepository $history, ScanStatus $status ) {
		$this->history = $history;
		$this->status  = $status;
	}

	/**
	 * Records a run that has just completed, then trims the history to the window.
	 *
	 * A run whose file malware phase did not complete (switched off, or no files planned)
	 * has no figure to chart and is skipped.
	 *
	 * @param int      $run_id The run that has just completed.
	 * @param int|null $now    Unix seconds; the current time when null.
	 */
	public function record_completed_run( int $run_id, ?int $now = null ): void {
		$now     = null === $now ? time() : $now;
		$malware = $this->status->malware_files_snapshot();

		if (
			(int) ( $malware['run_id'] ?? 0 ) === $run_id
			&& ScanStatus::MALWARE_STATE_COMPLETED === ( $malware['state'] ?? '' )
			&& (int) ( $malware['total_files'] ?? 0 ) > 0
		) {
			$this->history->record( $run_id, gmdate( self::DB_FORMAT, $now ), (int) ( $malware['scanned_files'] ?? 0 ) );
		}

		$this->history->delete_before( self::utc( $this->window_start( $this->site_now( $now ) ) ) );
		$this->history->keep_newest( self::MAX_ENTRIES );
	}

	/**
	 * The chart's days: one entry per site-local day of the last {@see self::WINDOW_DAYS}
	 * that had a complete run, oldest first. A day carries the figure of its last complete
	 * run and how many there were; a day without one is left out.
	 *
	 * `now` is the server's clock at the answer, so the page can keep its day on the
	 * server's clock rather than its own.
	 *
	 * @param int|null $now Unix seconds; the current time when null.
	 * @return array{today: string, timezone: string, now: int, days: array<int, array{day: string, scanned_files: int, scans: int}>}
	 */
	public function days( ?int $now = null ): array {
		$now   = null === $now ? time() : $now;
		$today = $this->site_now( $now );
		$zone  = $today->getTimezone();
		$utc   = new DateTimeZone( 'UTC' );

		$days = array();
		foreach ( $this->history->since( self::utc( $this->window_start( $today ) ), self::MAX_ENTRIES ) as $entry ) {
			$day = ( new DateTimeImmutable( $entry->finished_at, $utc ) )->setTimezone( $zone )->format( 'Y-m-d' );

			$days[ $day ] = array(
				'day'           => $day,
				'scanned_files' => $entry->scanned_files,
				'scans'         => isset( $days[ $day ] ) ? $days[ $day ]['scans'] + 1 : 1,
			);
		}
		ksort( $days );

		return array(
			'today'    => $today->format( 'Y-m-d' ),
			'timezone' => $zone->getName(),
			'now'      => $now,
			'days'     => array_values( $days ),
		);
	}

	/**
	 * A moment on the site's clock.
	 *
	 * @param int $now Unix seconds.
	 */
	private function site_now( int $now ): DateTimeImmutable {
		return ( new DateTimeImmutable( '@' . $now ) )->setTimezone( Time::timezone() );
	}

	/**
	 * The window's first moment: the site's midnight {@see self::WINDOW_DAYS} − 1 calendar
	 * days before `$today`, so the first day is a whole one whatever its length.
	 *
	 * @param DateTimeImmutable $today The current moment in the site's zone.
	 */
	private function window_start( DateTimeImmutable $today ): DateTimeImmutable {
		return $today->setTime( 0, 0, 0 )->modify( '-' . ( self::WINDOW_DAYS - 1 ) . ' days' );
	}

	/**
	 * A moment as stored: UTC, `Y-m-d H:i:s`.
	 */
	private static function utc( DateTimeImmutable $moment ): string {
		return $moment->setTimezone( new DateTimeZone( 'UTC' ) )->format( self::DB_FORMAT );
	}
}
