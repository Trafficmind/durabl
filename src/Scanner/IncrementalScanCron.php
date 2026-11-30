<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\FileChangeTrackingService;
use Durabl\Plugin\Service\FileDeltaScanService;
use Durabl\Plugin\Service\TargetedScanService;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron adapter for the incremental scan: two self-rebooking one-shot chains
 * (delta walk, targeted worker) and an hourly watchdog that re-arms them.
 *
 * - The next tick is booked *before* the work, so a failure cannot end a chain.
 *   Work left over pulls the next tick forward to "now" (the next request).
 * - An idle tick pushes the next one back to when work is due — the next delta
 *   generation, the earliest queued row — bounded by IDLE_MAX_INTERVAL, so a site
 *   with nothing changing does not spawn a cron request every minute. Whatever
 *   queues work pulls its tick forward (book_targeted_now(), book_delta_now(),
 *   a delta step that enqueued paths).
 * - Each body runs under a fail-fast network lock (`scan_delta`, `scan_targeted`)
 *   — on single-site too, since past WP_CRON_LOCK_TIMEOUT core hands the cron
 *   lock to a second process. The worker's lock is also what makes its stale
 *   recovery safe.
 * - Every blog books the chains, like every other shared job; how often a delta
 *   generation starts is decided by the network checkpoint, not by how many
 *   blogs tick, so N blogs only finish steps sooner.
 * - While background monitoring is off the chains are not re-booked; the
 *   watchdog brings them back once it is on.
 *
 * WP-Cron fires only on requests, so "every minute" is a lower bound on latency,
 * not a promise; the services are scheduler-agnostic for a future system-cron or
 * WP-CLI entry point.
 */
class IncrementalScanCron {

	/** Seconds between ticks of either chain. */
	private const TICK_INTERVAL = 60;

	/** Longest an idle chain waits before it looks again. */
	private const IDLE_MAX_INTERVAL = 15 * MINUTE_IN_SECONDS;

	/** Seconds of work per tick — inside a default 30 s max_execution_time. */
	private const STEP_SECONDS = 20;

	/** @var FileDeltaScanService */
	private $delta;
	/** @var TargetedScanService */
	private $worker;

	public function __construct(
		FileDeltaScanService $delta,
		TargetedScanService $worker
	) {
		$this->delta  = $delta;
		$this->worker = $worker;
	}

	/**
	 * Books the watchdog, and the two chains when monitoring is on. Also the
	 * hourly watchdog's body: it re-arms a chain that went missing, or starts
	 * them once monitoring is switched on.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( CronRegistry::SCAN_INCREMENTAL_WATCHDOG ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', CronRegistry::SCAN_INCREMENTAL_WATCHDOG );
		}
		if ( self::runs_here() ) {
			self::book( CronRegistry::SCAN_DELTA_TICK, time() + self::TICK_INTERVAL );
			self::book( CronRegistry::SCAN_TARGETED_TICK, time() + self::TICK_INTERVAL );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( CronRegistry::SCAN_DELTA_TICK );
		Cron::unschedule_hook( CronRegistry::SCAN_TARGETED_TICK );
		Cron::unschedule_hook( CronRegistry::SCAN_INCREMENTAL_WATCHDOG );
	}

	/** A hook just queued work: make sure this blog runs the worker on its next request. */
	public static function book_targeted_now(): void {
		self::advance( CronRegistry::SCAN_TARGETED_TICK );
	}

	/** A hook registered a subtree: bring the delta tick forward. */
	public static function book_delta_now(): void {
		self::advance( CronRegistry::SCAN_DELTA_TICK );
	}

	/**
	 * Whether this request may run the incremental bodies: background monitoring
	 * is on, and this is the main network. The delta baseline, the queue and the
	 * findings are installation-wide tables (base_prefix) while locks and the
	 * generation checkpoint are per network, so on a multi-network install a
	 * second network's generation would restamp every baseline row and each
	 * network's reconcile would read the other's rows as unseen. One network owns
	 * the chains; a single network — and single-site — is always the main one.
	 */
	public static function runs_here(): bool {
		return FileChangeTrackingService::enabled() && (int) get_current_network_id() === (int) get_main_network_id();
	}

	/** Delta chain: restricted passes first (same lock), then one generation step. */
	public function run_delta_tick(): void {
		if ( ! self::runs_here() ) {
			return;
		}
		self::book( CronRegistry::SCAN_DELTA_TICK, time() + self::TICK_INTERVAL );

		$state = NamedLock::with_network(
			'scan_delta',
			0,
			function (): string {
				$started = microtime( true );
				$this->delta->run_priority_roots( intdiv( self::STEP_SECONDS, 2 ) );
				$left = max( 1, self::STEP_SECONDS - (int) ceil( microtime( true ) - $started ) );
				return $this->delta->run_step( $left );
			}
		);

		if ( null === $state ) {
			return;
		}

		if ( FileDeltaScanService::STATE_IDLE !== $state && $this->worker->has_due_work() ) {
			self::advance( CronRegistry::SCAN_TARGETED_TICK );
		}

		$wait = $this->delta->seconds_until_due();
		if ( FileDeltaScanService::STATE_RUNNING === $state || 0 === $wait ) {
			self::advance( CronRegistry::SCAN_DELTA_TICK );
		} else {
			self::defer( CronRegistry::SCAN_DELTA_TICK, $wait );
		}
	}

	/** Worker chain: one bounded tick; pull the next one forward while work is due. */
	public function run_targeted_tick(): void {
		if ( ! self::runs_here() ) {
			return;
		}
		self::book( CronRegistry::SCAN_TARGETED_TICK, time() + self::TICK_INTERVAL );

		$stats = NamedLock::with_network(
			'scan_targeted',
			0,
			function (): array {
				return $this->worker->run_tick( self::STEP_SECONDS );
			}
		);
		if ( is_array( $stats ) && ! empty( $stats ) ) {
			// Nested under the whitelisted `count` key; LogSanitizer drops unknown top-level keys.
			Logger::log_info( 'Incremental scan: worker tick.', array( 'count' => $stats ) );
		}
		if ( null === $stats ) {
			return;
		}

		$wait = $this->worker->seconds_until_due();
		if ( 0 === $wait ) {
			self::advance( CronRegistry::SCAN_TARGETED_TICK );
		} else {
			self::defer( CronRegistry::SCAN_TARGETED_TICK, null === $wait ? self::IDLE_MAX_INTERVAL : $wait );
		}
	}

	/**
	 * The signature catalogue was just cached: rows that backed off for want of
	 * one are made due, and the worker's booked tick is pulled forward to the
	 * next request so they do not wait out the chain's minute either. The caller
	 * gates on runs_here() before resolving this adapter.
	 */
	public function resume_waiting_for_signatures(): void {
		if ( $this->worker->resume_waiting_for_signatures() > 0 ) {
			self::advance( CronRegistry::SCAN_TARGETED_TICK );
		}
	}

	/** Books a one-shot event unless one is already booked. */
	private static function book( string $hook, int $at ): void {
		if ( false === wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( $at, $hook );
		}
	}

	/**
	 * Moves the booked event back to `$seconds` from now, within
	 * [TICK_INTERVAL, IDLE_MAX_INTERVAL]. An event already due (something pulled it
	 * forward meanwhile) or already later is left alone. A refused re-booking is
	 * logged; the hourly watchdog re-arms the chain.
	 */
	private static function defer( string $hook, int $seconds ): void {
		$now  = time();
		$at   = $now + min( self::IDLE_MAX_INTERVAL, max( self::TICK_INTERVAL, $seconds ) );
		$next = wp_next_scheduled( $hook );

		if ( false !== $next ) {
			if ( $next <= $now || $next >= $at ) {
				return;
			}
			wp_unschedule_event( $next, $hook );
		}

		// `false` is a refusal on every supported release; before 5.1 a booking returns nothing.
		if ( false === wp_schedule_single_event( $at, $hook ) && false !== $next ) {
			// The hook is in the message: LogSanitizer keeps no `hook` context key.
			Logger::log_error(
				'[incremental_scan] Chain dropped: the ' . $hook . ' tick was unscheduled but could not be re-booked.',
				array( 'at' => $at )
			);
		}
	}

	/** Moves a booked event to now (or books one). */
	private static function advance( string $hook ): void {
		$next = wp_next_scheduled( $hook );
		if ( false !== $next ) {
			if ( $next <= time() ) {
				return;
			}
			wp_unschedule_event( $next, $hook );
		}
		wp_schedule_single_event( time(), $hook );
	}
}
