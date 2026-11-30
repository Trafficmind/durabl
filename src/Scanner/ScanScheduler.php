<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Scanner\Settings\ScanSchedule;

defined( 'ABSPATH' ) || exit;

/**
 * Books WP-Cron events that fire scheduled scans according to the user's
 * Scan Scheduling preferences. Shortcuts: once daily, twice daily,
 * every-other day, weekdays, weekends, odd days + weekends, custom —
 * all available without premium gating.
 *
 * The grid is indexed by day-offset from today (0 = today, 1 = tomorrow, ...).
 * DOW-based shortcuts (weekdays, weekends, ...) are projected onto offsets
 * via today's day-of-week in WP timezone. Parity-based shortcuts
 * (every_other_day) are anchored to WP-timezone midnight so they stay
 * phase-stable across reschedules regardless of UTC offset.
 *
 * The actual scan launch goes through {@see \Durabl\Plugin\Service\ScanRunService::start_scan()}
 * via the {@see CronRegistry::SCAN_RUN} hook registered in Plugin.
 */
class ScanScheduler {

	/**
	 * Number of forward days we plan ahead. Re-booked after every run so a
	 * rolling 7-day window is always queued.
	 */
	private const PLAN_DAYS = 7;

	/**
	 * Re-book every blog's slots — for the one caller that changes the schedule itself, a
	 * settings save. Booking acts on the *current* blog's `cron` array, so without the
	 * walk a subsite would keep firing the schedule the admin just replaced.
	 *
	 * Past `wp_is_large_network()` the walk is refused — `each_blog()` then runs nothing at
	 * all, so the blog the save came from is re-booked here instead. The rest keep the
	 * previous plan until their next activation; the body is network-guarded either way, so
	 * the cost is a scan at the old slot's time, not a second concurrent one.
	 */
	public static function reschedule_network(): void {
		$visited = NetworkSites::each_blog(
			static function (): void {
				self::reschedule();
			},
			'scan_schedule_saved'
		);

		if ( null === $visited ) {
			self::reschedule();
		}
	}

	/**
	 * Clear this blog's scheduled scan events and book a fresh week based on
	 * the current saved schedule. Safe to call repeatedly - every invocation
	 * wipes the prior plan first.
	 */
	public static function reschedule(): void {
		self::unschedule_all();

		$schedule = ScanSchedule::get();
		if ( ! ScanSchedule::runs_scans( $schedule ) ) {
			return;
		}

		$now          = time();
		$period_start = self::today_midnight( $now );
		if ( null === $period_start ) {
			return;
		}

		$grid = self::build_offset_grid( $schedule, $period_start );
		if ( null === $grid ) {
			return;
		}

		foreach ( $grid as $offset => $hours ) {
			$day = $period_start->modify( "+{$offset} day" );
			// A whole number of days is always a valid modifier; false is never returned.
			if ( false === $day ) {
				continue;
			}
			foreach ( $hours as $hour => $enabled ) {
				if ( ! $enabled ) {
					continue;
				}
				// One deterministic offset for every slot of this installation: it spreads
				// fire times across the hour without re-rolling on each reschedule (which
				// would re-book an already-fired slot later in the same hour — the
				// duplicate-scan bug) and without moving slots relative to each other.
				$timestamp = $day->setTime( (int) $hour, 0, 0 )->getTimestamp() + self::slot_offset();
				if ( $timestamp <= $now ) {
					continue;
				}
				wp_schedule_single_event( $timestamp, CronRegistry::SCAN_RUN );
			}
		}
	}

	/**
	 * Remove every queued scan-run event. Used on settings change, plugin
	 * deactivation, and full uninstall.
	 */
	public static function unschedule_all(): void {
		wp_clear_scheduled_hook( CronRegistry::SCAN_RUN );
	}

	/**
	 * Build the day-offset x hour grid that drives the scheduler.
	 *
	 * @param array<string, mixed> $schedule     The saved schedule ({@see ScanSchedule::get()}).
	 * @param \DateTimeImmutable   $period_start WP-timezone midnight of today, used to
	 *                                           anchor parity-based shortcuts to the local calendar.
	 * @return array<int,array<int,bool>>|null Grid of [day_offset][hour] => bool,
	 *                                         day_offset 0 = today in WP timezone.
	 *                                         Returns null if no slots would fire.
	 */
	private static function build_offset_grid( array $schedule, \DateTimeImmutable $period_start ): ?array {
		$empty = array_fill( 0, self::PLAN_DAYS, array_fill( 0, 24, false ) );

		$shortcut = (string) ( $schedule['shortcut'] ?? 'once_daily' );
		$start    = (string) ( $schedule['start_time'] ?? ScanSchedule::START_AUTO );
		// The custom grid names its own hours, so it neither needs nor picks the off-peak one.
		$hour      = 'custom' === $shortcut ? 0 : ( ScanSchedule::START_AUTO === $start ? self::auto_hour() : self::start_time_to_hour( $start ) );
		$today_dow = self::today_dow();
		$grid      = $empty;

		switch ( $shortcut ) {
			case 'twice_daily':
				for ( $d = 0; $d < self::PLAN_DAYS; $d++ ) {
					$grid[ $d ][ $hour ]               = true;
					$grid[ $d ][ ( $hour + 12 ) % 24 ] = true;
				}
				return $grid;

			case 'every_other_day':
				// Absolute parity anchored to local midnight so the alternating
				// pattern stays stable regardless of when reschedule runs or
				// what the site's UTC offset is.
				$base = (int) floor( $period_start->getTimestamp() / DAY_IN_SECONDS );
				for ( $d = 0; $d < self::PLAN_DAYS; $d++ ) {
					if ( 0 !== ( $base + $d ) % 2 ) {
						$grid[ $d ][ $hour ] = true;
					}
				}
				return $grid;

			case 'weekdays':
				for ( $d = 0; $d < self::PLAN_DAYS; $d++ ) {
					$dow = ( $today_dow + $d ) % 7;
					if ( $dow >= 1 && $dow <= 5 ) {
						$grid[ $d ][ $hour ] = true;
					}
				}
				return $grid;

			case 'weekends':
				for ( $d = 0; $d < self::PLAN_DAYS; $d++ ) {
					$dow = ( $today_dow + $d ) % 7;
					if ( 0 === $dow || 6 === $dow ) {
						$grid[ $d ][ $hour ] = true;
					}
				}
				return $grid;

			case 'odd_days_weekends':
				for ( $d = 0; $d < self::PLAN_DAYS; $d++ ) {
					$dow = ( $today_dow + $d ) % 7;
					if ( 0 === $dow || 6 === $dow || 0 !== ( $dow % 2 ) ) {
						$grid[ $d ][ $hour ] = true;
					}
				}
				return $grid;

			case 'custom':
				$week = ScanSchedule::normalize_custom_schedule(
					is_array( $schedule['custom_schedule'] ?? null ) ? $schedule['custom_schedule'] : array()
				);
				if ( ! ScanSchedule::custom_schedule_has_slots( $week ) ) {
					return null;
				}
				for ( $d = 0; $d < self::PLAN_DAYS; $d++ ) {
					$dow        = ( $today_dow + $d ) % 7;
					$grid[ $d ] = $week[ $dow ];
				}
				return $grid;

			case 'once_daily':
			default:
				for ( $d = 0; $d < self::PLAN_DAYS; $d++ ) {
					$grid[ $d ][ $hour ] = true;
				}
				return $grid;
		}
	}

	/**
	 * Today's day-of-week in WP's local timezone (0 = Sunday ... 6 = Saturday).
	 */
	private static function today_dow(): int {
		try {
			return (int) ( new \DateTimeImmutable( 'now', Time::timezone() ) )->format( 'w' );
		} catch ( \Exception $e ) {
			return (int) gmdate( 'w' );
		}
	}

	/**
	 * WP-timezone midnight of "today" relative to the given unix timestamp.
	 */
	private static function today_midnight( int $now ): ?\DateTimeImmutable {
		try {
			return ( new \DateTimeImmutable( '@' . $now ) )
				->setTimezone( Time::timezone() )
				->setTime( 0, 0, 0 );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Returns a persistent low-traffic hour (1-5 AM local) used for the
	 * automatic schedule. Picked once via {@see ScanSchedule::set_auto_hour()}
	 * and remembered so successive reschedules don't drift the daily slot.
	 */
	private static function auto_hour(): int {
		$stored = ScanSchedule::get_auto_hour();
		if ( null !== $stored ) {
			return $stored;
		}
		$hour = wp_rand( 1, 5 );
		ScanSchedule::set_auto_hour( $hour );
		return $hour;
	}

	/**
	 * Deterministic 0-3599s within-hour offset, one per installation: the same second
	 * past the hour for every slot of the plan. Do NOT swap in `wp_rand()` — an offset
	 * that re-rolls on each reschedule re-books an already-fired slot later in the same
	 * hour, which is a duplicate same-day scan and a duplicate `immediate` report.
	 *
	 * **Every slot shares it, which is what preserves the gaps the user configured.**
	 * Drawn per (day, hour) the offsets were independent, so two adjacent hours of the
	 * custom grid landed anywhere from one second to two hours apart — and the
	 * scheduled-scan dedupe reads that gap as its floor
	 * ({@see \Durabl\Plugin\Cron\NetworkJobGuard::SCAN_RUN_WINDOW_SECONDS}), so the
	 * second slot was silently swallowed whenever the draw put it under half an hour.
	 * One offset makes every gap exactly the one the grid asks for.
	 *
	 * The seed is the *network's* URL because every blog books the same slot and all must
	 * derive the same second — per blog they would land up to 59 minutes apart. It still
	 * spreads load across installations, which is the only thing the jitter is for.
	 */
	private static function slot_offset(): int {
		// Mask to a non-negative int (crc32 can be negative on 32-bit PHP).
		return ( crc32( network_home_url() ) & 0x7FFFFFFF ) % 3600;
	}

	/**
	 * Parse the human-friendly start-time label emitted by the UI
	 * (e.g. "6:00 PM", "0:00 AM") into a 0-23 hour. Unrecognised input
	 * falls back to 18 (6 PM) so a bad save can never blank the schedule.
	 */
	public static function start_time_to_hour( string $label ): int {
		if ( 1 !== preg_match( '/^\s*(\d{1,2}):\d{2}\s*(AM|PM)\s*$/i', $label, $m ) ) {
			return 18;
		}
		$hour   = (int) $m[1];
		$is_pm  = 'PM' === strtoupper( $m[2] );
		$hour12 = $hour % 12;
		return $is_pm ? $hour12 + 12 : $hour12;
	}
}
