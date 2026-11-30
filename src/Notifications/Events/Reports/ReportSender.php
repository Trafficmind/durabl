<?php

namespace Durabl\Plugin\Notifications\Events\Reports;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\Events\AlertLimiter;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationDispatcher;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\Report\ReportLinks;
use Durabl\Plugin\Scanner\ScanSites;

defined( 'ABSPATH' ) || exit;

/**
 * `report.firewall` and `report.traffic`: the sending side of the scheduled reports. The figures come from the
 * {@see ReportDataProvider}.
 *
 * One hourly job, booked on every blog and taking the network's turn in its body
 * ({@see \Durabl\Plugin\Cron\NetworkJobGuard::JOB_REPORTS}). The tick holds the schedule as state, so a changed
 * frequency or switch needs no re-booking and a missed tick loses nothing:
 *
 * - **Due** is the latest {@see ReportPeriod} (yesterday, the previous Monday–Sunday week, the previous month, in UTC)
 *   from 01:00 UTC on. Only that one period is sent: a site that was down for three weeks gets one report.
 * - **Once per period.** {@see self::OPTION} keeps the end of the last period handled per report. It is written
 *   after a send that went out, and **not** while the alert limit would drop the mail, the provider threw (a source
 *   that could not be read) or the mail failed, so the next tick tries again. A provider answering null — nothing
 *   happened in the period — is a handled period.
 * - **Starts from the switch.** The first tick that finds a report on without a memory only records the current
 *   period: nothing is sent for a period that ended before the report was on.
 * - A report switched off costs one read of the settings option per tick; the tick reads no other option.
 *
 * On a switch from daily to weekly nothing is sent until the next week ends; the other way round, yesterday's report
 * follows at once if 01:00 UTC has passed.
 */
final class ReportSender {

	/** The hourly cron hook. */
	public const HOOK = DURABL_PREFIX . 'report_tick';

	/**
	 * The end (unix time) of the last period handled, per event id. Network-scoped, never autoloaded.
	 */
	public const OPTION = DURABL_PREFIX . 'notify_report_state';

	/** How long one network turn suppresses the next one: a little under the hourly cadence. */
	public const WINDOW = 50 * MINUTE_IN_SECONDS;

	/** The reports, and the Durabl page that holds each one's full figures. */
	private const PAGES = array(
		EventCatalogue::REPORT_FIREWALL => 'durabl-waf',
		EventCatalogue::REPORT_TRAFFIC  => 'durabl-analytics',
	);

	/** @var ReportDataProvider */
	private $provider;
	/** @var NotificationDispatcher */
	private $notifications;
	/** @var AlertLimiter */
	private $limiter;

	public function __construct( ReportDataProvider $provider, NotificationDispatcher $notifications, AlertLimiter $limiter ) {
		$this->provider      = $provider;
		$this->notifications = $notifications;
		$this->limiter       = $limiter;
	}

	/** Book the hourly tick, once per blog. */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/** Clear the hourly tick. */
	public static function unschedule(): void {
		Cron::unschedule_hook( self::HOOK );
	}

	/** The job's body: send each report that is on and due. */
	public function run(): void {
		$enabled = array();
		foreach ( array_keys( self::PAGES ) as $id ) {
			// A report that is not released is neither shown nor sent (D11): it must not be built every hour either.
			if ( EventCatalogue::is_released( $id ) && EventSettings::is_enabled( $id ) ) {
				$enabled[] = $id;
			}
		}
		if ( empty( $enabled ) ) {
			return;
		}

		$handled = NetworkOptions::get( self::OPTION, array() );
		$handled = is_array( $handled ) ? $handled : array();

		foreach ( $enabled as $id ) {
			$params = EventSettings::params( $id );
			$period = ReportPeriod::latest_due( (string) ( $params['frequency'] ?? '' ), time() );
			$last   = (int) ( $handled[ $id ] ?? 0 );

			if ( $period->end_ts() <= $last ) {
				continue;
			}

			if ( 0 === $last ) {
				$handled[ $id ] = $period->end_ts();
				NetworkOptions::update( self::OPTION, $handled, false );
				continue;
			}

			if ( ! $this->limiter->would_allow( $id ) ) {
				continue;
			}

			$figures = $this->figures( $id, $period );
			if ( false === $figures ) {
				continue;
			}

			if ( null === $figures ) {
				$handled[ $id ] = $period->end_ts();
				NetworkOptions::update( self::OPTION, $handled, false );
				continue;
			}

			$result = $this->notifications->dispatch(
				new NotificationEvent(
					$id,
					array_merge(
						$figures,
						array(
							'frequency'    => $period->frequency(),
							'period_start' => $period->start_utc(),
							'period_end'   => $period->end_utc(),
							'report_url'   => ReportLinks::admin( 'admin.php?page=' . self::PAGES[ $id ] ),
						)
					)
				)
			);

			// The period is handled once its mail went out, or when nobody is configured to receive it; a failed
			// or dropped send is retried at the next tick.
			if ( null !== $result && ( $result->is_sent() || $result->is_skipped() ) ) {
				$handled[ $id ] = $period->end_ts();
				NetworkOptions::update( self::OPTION, $handled, false );
			}
		}
	}

	/**
	 * Ask the provider on the main site.
	 *
	 * @return array<string,mixed>|null|false The figures, null for nothing to report, false after a failure.
	 */
	private function figures( string $id, ReportPeriod $period ) {
		try {
			return ScanSites::within(
				ScanSites::main_site_id(),
				function () use ( $id, $period ): ?array {
					return $this->provider->report_data( $id, $period );
				}
			);
		} catch ( \Throwable $throwable ) {
			Logger::log_warning(
				'[messages] A report could not be built.',
				array(
					'event'     => $id,
					'exception' => get_class( $throwable ),
				)
			);

			return false;
		}
	}
}
