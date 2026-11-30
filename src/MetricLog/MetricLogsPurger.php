<?php

namespace Durabl\Plugin\MetricLog;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\MetricLogsRetentionService;

defined( 'ABSPATH' ) || exit;

/** Executes one fault-contained metric-log retention pass. */
class MetricLogsPurger {

	/** Hourly age/cap retention pass over the shared metric-log table. */
	public const CRON_HOOK = DURABL_PREFIX . 'purge_metric_logs';

	/**
	 * One network pass per hourly interval, even when per-blog events are phase-shifted.
	 *
	 * Deliberately the *whole* interval rather than the half the longer-running guarded
	 * jobs use. The marker is stamped when a tick is actually dispatched, not when it was
	 * scheduled, and WP-Cron's lag varies with the traffic a blog happens to receive — so
	 * an hour whose lag is shorter than the previous one lands just inside the window and
	 * defers to the next hour. That is the cheaper failure here: nothing about retention is
	 * time-critical, while a shorter window would let two blogs whose events sit far apart
	 * in the hour both run, paying for a second full-table count on every single hour.
	 */
	private const NETWORK_WINDOW_SECONDS = HOUR_IN_SECONDS;

	/** @var MetricLogsRetentionService */
	private $retention;

	public function __construct( MetricLogsRetentionService $retention ) {
		$this->retention = $retention;
	}

	/** Book the recurring retention pass when it is not already present. */
	public static function schedule(): void {
		if ( false !== wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		$at = time() + 15 * MINUTE_IN_SECONDS;
		if ( WpVersion::at_least( '5.7' ) ) {
			$booked = true === wp_schedule_event( $at, 'hourly', self::CRON_HOOK, array(), true );
		} else {
			// WordPress < 5.7 has no `$wp_error`: a refusal is `false`, a booking `true` from
			// 5.1 and nothing at all before it.
			$booked = false !== wp_schedule_event( $at, 'hourly', self::CRON_HOOK );
		}

		if ( ! $booked ) {
			Logger::log_warning( '[metric_logs] Hourly retention event could not be booked.', array( 'at' => $at ) );
		}
	}

	/** Clear every recurring retention event for the current blog. */
	public static function unschedule(): void {
		Cron::unschedule_hook( self::CRON_HOOK );
	}

	/**
	 * Purge expired rows, then measure the resulting table and trim its overflow.
	 *
	 * The phases are isolated deliberately. A failed age statement must not prevent the
	 * cap from protecting storage, and a failed count/trim must not undo an age delete
	 * that already committed. Returning zeros for failed phases gives cron callers a
	 * stable result while the corresponding failure remains visible in the log.
	 *
	 * @return array{by_age:int,by_count:int}
	 */
	public function run(): array {
		$purged = NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_METRIC_LOGS_RETENTION,
			self::NETWORK_WINDOW_SECONDS,
			function (): array {
				return $this->run_pass();
			}
		);

		return $purged ?? array(
			'by_age'   => 0,
			'by_count' => 0,
		);
	}

	/**
	 * Execute both retention phases after the network-wide guard grants this tick.
	 *
	 * @return array{by_age:int,by_count:int}
	 */
	private function run_pass(): array {
		$by_age   = $this->purge_by_age();
		$by_count = $this->purge_by_count();

		return array(
			'by_age'   => $by_age,
			'by_count' => $by_count,
		);
	}

	/** Run the age phase without allowing failures past the cron boundary. */
	private function purge_by_age(): int {
		try {
			$deleted = $this->retention->purge_older_than();

			if ( null !== $deleted ) {
				return $deleted;
			}

			Logger::log_error( '[metric_logs] Age retention query failed.' );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'[metric_logs] Age retention could not run.',
				array( 'exception' => get_class( $e ) )
			);
		}

		return 0;
	}

	/** Run the fresh count/cap phase without allowing failures past the cron boundary. */
	private function purge_by_count(): int {
		try {
			$deleted = $this->retention->purge_excess();

			if ( null !== $deleted ) {
				return $deleted;
			}

			Logger::log_error( '[metric_logs] Row-count or cap query failed.' );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'[metric_logs] Row-cap retention could not run.',
				array( 'exception' => get_class( $e ) )
			);
		}

		return 0;
	}
}
