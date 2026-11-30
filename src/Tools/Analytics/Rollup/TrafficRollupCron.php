<?php

namespace Durabl\Plugin\Tools\Analytics\Rollup;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\TrafficAggregatesRepository;
use Durabl\Plugin\Repository\CrawlEventsRepository;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron entry points for the traffic rollup.
 *
 * The rollup wants a roughly minutely run and WP ships no such interval, so the tick
 * re-books itself as a one-shot event rather than adding a `cron_schedules` filter
 * (which the plugin avoids everywhere else). The next tick is booked *before* the work
 * runs, so a failure cannot break the chain; the hourly
 * {@see self::CRON_WATCHDOG_HOOK} restarts it if it is lost anyway.
 *
 * WP-Cron fires only on an incoming request — punctual on a busy site, and a dead one
 * has nothing to aggregate. The rollup reads whatever the raw log still holds and never
 * forces its own run from the log's cleanup crons. It does hold one of them back, in one
 * direction only: each tick publishes its fold horizon ({@see RollupWatermarks}) and the
 * count-trim leaves rows newer than that alone while the chain is healthy. A chain stalled
 * past {@see self::STALE_AFTER_SECONDS} forfeits that and loses the window's resolution as
 * it always did (see Tools/Analytics/Rollup/CLAUDE.md).
 *
 * **On a network the chain is per blog, and that is the design**: the
 * `cron` option is each blog's own, so every blog runs its own bounded pass over its own
 * rows under its own watermarks and its own per-blog rollup lock. Two things are network-wide
 * because their subject is: the daily retention purge, and the sweep that folds for blogs
 * whose own chain never runs ({@see RollupSweeper}) — a blog receives no requests, or only
 * requests the WAF blocks before `init`, and then aggregates nothing while the shared log's
 * trim keeps enforcing a budget on its rows.
 */
class TrafficRollupCron {

	public const CRON_HOOK          = DURABL_PREFIX . 'rollup_traffic';
	public const CRON_WATCHDOG_HOOK = DURABL_PREFIX . 'rollup_traffic_watchdog';
	public const CRON_PURGE_HOOK    = DURABL_PREFIX . 'purge_traffic_aggregates';

	/** Seconds between rollup ticks. One minute = the finest bucket width. */
	private const TICK_INTERVAL = 60;

	/**
	 * Longest wait between two idle ticks. A tick that folded no new raw row doubles the
	 * wait for the next one up to this, and the first tick that folds one goes back to
	 * {@see self::TICK_INTERVAL}: a blog with no traffic otherwise spawns a cron request
	 * every minute to find nothing. Well under {@see self::STALE_AFTER_SECONDS}, so a
	 * backed-off chain never reads as stalled.
	 */
	private const IDLE_MAX_INTERVAL = 5 * MINUTE_IN_SECONDS;

	/** Per blog: the wait the last idle tick chose, absent while the chain is busy. */
	private const OPTION_IDLE_INTERVAL = DURABL_PREFIX . 'rollup_idle_interval';

	/**
	 * Seconds of folding one tick may spend, and the pass ceiling that bounds it.
	 *
	 * A pass is bounded by design ({@see TrafficRollupService::RAW_ROWS_PER_PASS}), so
	 * working off a backlog means repeating passes — and doing that one-per-minute would
	 * stretch a month of history over hours. The tick therefore loops until the budget
	 * is spent and, if there is still backlog, re-books itself for the next request
	 * instead of the next minute.
	 *
	 * 20 s keeps a tick well inside a default 30 s `max_execution_time`, since WP-Cron
	 * runs in a loopback HTTP request.
	 */
	private const TICK_BUDGET_SECONDS = 20;
	private const TICK_MAX_PASSES     = 60;

	/** Seconds the daily purge waits for the rollup lock — long enough to outlast a tick. */
	private const PURGE_LOCK_WAIT_SECONDS = 30;

	/**
	 * How long one network-wide purge suppresses the next: half the daily booking, so every
	 * blog's event of the same day is covered by the first one that ran, while tomorrow's is
	 * due again wherever in the day it happens to fire.
	 */
	private const PURGE_WINDOW_SECONDS = 12 * HOUR_IN_SECONDS;

	/**
	 * How far the raw watermarks may trail before {@see self::run_watchdog()} treats the
	 * chain as stalled — and past which {@see RollupWatermarks::floor_for()} stops holding the
	 * log's trim back for a fold that is not happening. Well above the normal lag — the open
	 * bucket plus a tick interval — so a healthy busy site never trips it.
	 */
	public const STALE_AFTER_SECONDS = 15 * MINUTE_IN_SECONDS;

	/** Wire cron callbacks. Called once from {@see \Durabl\Plugin\Plugin::init()}. */
	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'on_tick_cron' ) );
		add_action( self::CRON_WATCHDOG_HOOK, array( __CLASS__, 'run_watchdog' ) );
		add_action( self::CRON_PURGE_HOOK, array( __CLASS__, 'on_purge_cron' ) );
	}

	/*
	 * The action callbacks of the tick and purge hooks. They return nothing because
	 * WordPress discards an action callback's return value; the methods they run
	 * report their row counts to direct callers (WP-CLI, tests).
	 */

	/** {@see self::CRON_HOOK}: runs {@see self::run()}. */
	public static function on_tick_cron(): void {
		self::run();
	}

	/** {@see self::CRON_PURGE_HOOK}: runs {@see self::run_purge()}. */
	public static function on_purge_cron(): void {
		self::run_purge();
	}

	/** Activation entry: start the tick chain, book the watchdog and the daily purge. */
	public static function schedule(): void {
		self::schedule_next_tick();

		if ( false === wp_next_scheduled( self::CRON_WATCHDOG_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_WATCHDOG_HOOK );
		}
		if ( false === wp_next_scheduled( self::CRON_PURGE_HOOK ) ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', self::CRON_PURGE_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::CRON_HOOK );
		Cron::unschedule_hook( self::CRON_WATCHDOG_HOOK );
		Cron::unschedule_hook( self::CRON_PURGE_HOOK );
	}

	/**
	 * One rollup tick: passes until {@see self::TICK_BUDGET_SECONDS} is spent.
	 *
	 * Re-books itself *first*, so an exception — or a timeout — cannot end the chain.
	 * When the budget runs out with backlog left, the booked tick is pulled forward to
	 * "now" so the next request continues instead of the next minute: a bounded pass
	 * plus a one-per-minute chain would work off a month of history over hours.
	 *
	 * A second concurrent tick gives up at once: it would recompute the same windows and
	 * deadlock, the chain is already re-booked, and the running tick has the same backlog.
	 *
	 * On a network the tick ends by folding for blogs whose own chain is not running
	 * ({@see RollupSweeper}), which is why the two halves are separate methods: the sweep
	 * spends only what this blog's own fold left of the budget, and runs even when the fold
	 * was skipped — a tick that lost the lock has time and someone else's backlog to spend
	 * it on. The whole callback therefore still fits in one {@see self::TICK_BUDGET_SECONDS}
	 * envelope.
	 *
	 * @return array<string,int> Rows written per phase (handy for WP-CLI / tests).
	 */
	public static function run(): array {
		$started = microtime( true );

		self::schedule_next_tick();

		$written = self::fold( $started );

		try {
			RollupSweeper::run( (int) floor( self::TICK_BUDGET_SECONDS - ( microtime( true ) - $started ) ) );
		} catch ( \Throwable $e ) {
			// A cron callback must not let anything escape into the request that triggered
			// it, and a neighbour's backlog is the least of this tick's promises.
			Logger::log_error( '[traffic_rollup] Sweep failed.', array( 'error' => $e->getMessage() ) );
		}

		return $written;
	}

	/**
	 * This blog's own fold: the tick as it was before the sweep was added.
	 *
	 * @param  float $started `microtime()` the tick began, for the duration checks.
	 * @return array<string,int> Rows written per phase.
	 */
	private static function fold( float $started ): array {
		if ( ! TrafficAggregatesRepository::acquire_rollup_lock() ) {
			Logger::log_info( '[traffic_rollup] Tick skipped: another tick holds the rollup lock.' );

			return array();
		}

		Logger::log_info( '[traffic_rollup] Tick started.' );

		try {
			$result = self::guard(
				'[traffic_rollup] Tick failed.',
				static function ( TrafficRollupService $s ): array {
					return $s->catch_up(
						self::TICK_MAX_PASSES,
						null,
						self::TICK_BUDGET_SECONDS
					);
				}
			);

			$written = isset( $result['written'] ) && is_array( $result['written'] ) ? $result['written'] : array();

			Logger::log_info(
				'[traffic_rollup] Tick done.',
				array(
					'duration_sec' => round( microtime( true ) - $started, 3 ),
					'passes'       => $result['passes'] ?? 0,
					'rows'         => array_sum( $written ),
					'written'      => $written,
					'pending'      => ! empty( $result['pending'] ),
				)
			);

			if ( ! empty( $result['pending'] ) ) {
				self::advance_next_tick();
			} elseif ( isset( $result['passes'] ) ) {
				self::pace( 0 === self::raw_rows( $written ) );
			}

			return $written;
		} finally {
			TrafficAggregatesRepository::release_rollup_lock();
			self::publish_watermark();
			try {
				( new CrawlEventsRepository() )->purge_current_blog();
			} catch ( \Throwable $e ) {
				Logger::log_error( '[traffic_rollup] Minimal crawl input retention failed.' );
			}
			self::log_chain_state( $started );
		}
	}

	/**
	 * Hourly guard over both ways the chain can stop feeding the reports: the one-shot event
	 * going missing, and the event surviving while no tick runs — WP-Cron fires only on an
	 * incoming request, so a blocked loopback or a stuck `doing_cron` lock leaves a queued
	 * event that never executes.
	 *
	 * A booked event therefore says nothing about progress, so the watermarks are what is
	 * checked; trailing past {@see self::STALE_AFTER_SECONDS} is worth a log line an
	 * operator can act on.
	 */
	public static function run_watchdog(): void {
		$next = wp_next_scheduled( self::CRON_HOOK );

		if ( false === $next ) {
			Logger::log_warning( '[traffic_rollup] Chain was missing; restarting it.' );
			self::schedule_next_tick();

			return;
		}

		$behind = self::watermark_lag();
		if ( null === $behind || $behind <= self::STALE_AFTER_SECONDS ) {
			Logger::log_info(
				'[traffic_rollup] Chain looks healthy.',
				array(
					'behind_seconds' => $behind,
					'next_tick_in'   => max( 0, (int) $next - time() ),
				)
			);

			return;
		}

		Logger::log_warning(
			'[traffic_rollup] Behind the request log.',
			array(
				'behind_seconds' => $behind,
				'next_tick_in'   => max( 0, (int) $next - time() ),
			)
		);

		self::advance_next_tick();
	}

	/**
	 * Seconds by which the slowest *raw* watermark trails now, or null before any pass has
	 * recorded one.
	 *
	 * Only the raw marks measure staleness. A fold target parks its mark at the start of the
	 * bucket it is still filling, so `h1` trails by up to an hour and `d1` by up to a day by
	 * design — reading those as lag would report a stall on a healthy site. The mark itself
	 * comes from {@see TrafficRollupService::slowest_raw_watermark()}, which is also what the
	 * tick publishes for the log trim, so the lag this watchdog reports and the protection
	 * that trim grants can never be computed from different values.
	 */
	private static function watermark_lag(): ?int {
		$mark = self::service()->slowest_raw_watermark();

		if ( null === $mark ) {
			return null;
		}

		$timestamp = strtotime( $mark . ' UTC' );

		return false === $timestamp ? null : max( 0, time() - $timestamp );
	}

	/**
	 * Republish this blog's fold horizon for the shared log's trim to respect.
	 *
	 * In the tick's `finally`, so a pass that threw still publishes what it managed to
	 * fold — every window flushes its own watermark, so partial progress is real progress.
	 * The service is rebuilt rather than reused: the state is memoised per instance, and
	 * what has to be published is what the pass left behind.
	 */
	private static function publish_watermark(): void {
		RollupWatermarks::publish( BlogScope::current(), self::service()->slowest_raw_watermark() );
	}

	/**
	 * Daily entry: trim every aggregate tier to its retention.
	 *
	 * Locks too — the purge walks `idx_tdim_purge` while a fold walks the primary key,
	 * the opposite order — but waits rather than gives up: it runs once a day.
	 *
	 * **Once per network**, because the cutoff is: the tiers' retention belongs to the
	 * tables, and the purge indexes carry no `blog_id`
	 * ({@see TrafficAggregatesRepository::delete_older_than()}), so N blogs' daily events
	 * would walk the same rows N times. The window is half the booking interval, which is
	 * what makes it hold across blogs booked hours apart at their own activation.
	 *
	 * The rollup lock is taken **first**, so a blog that cannot get it never stamps the
	 * marker — the day's purge is then still owed, and the next blog's event does it.
	 *
	 * @return array<string,mixed> Rows deleted per "<kind>.<resolution>"; empty when the purge did not run.
	 */
	public static function run_purge(): array {
		if ( ! TrafficAggregatesRepository::acquire_rollup_lock( self::PURGE_LOCK_WAIT_SECONDS ) ) {
			Logger::log_warning( '[traffic_rollup] Aggregate purge skipped: the rollup lock was held.' );

			return array();
		}

		try {
			$deleted = NetworkJobGuard::run_once(
				NetworkJobGuard::JOB_AGGREGATE_PURGE,
				self::PURGE_WINDOW_SECONDS,
				static function (): array {
					return self::guard(
						'[traffic_rollup] Aggregate purge failed.',
						static function ( TrafficRollupService $s ): array {
							return $s->purge_tiers();
						}
					);
				}
			);

			return null === $deleted ? array() : $deleted;
		} finally {
			TrafficAggregatesRepository::release_rollup_lock();
		}
	}

	/**
	 * A refusal is silent — a duplicate within ten minutes, a `pre_schedule_event` /
	 * `schedule_event` filter, or a failed `cron` option write all just return false —
	 * so it is logged rather than assumed away.
	 */
	private static function schedule_next_tick(): void {
		$next = wp_next_scheduled( self::CRON_HOOK );

		if ( false !== $next ) {
			// Read from this request's snapshot of the `cron` option, so on a long tick it
			// can name an event another process has already run.
			Logger::log_info(
				'[traffic_rollup] Tick already booked; not booking another.',
				array(
					'at'      => $next,
					'age_sec' => time() - (int) $next,
				)
			);

			return;
		}

		$at = time() + self::TICK_INTERVAL;

		if ( ! self::book_tick( $at ) ) {
			Logger::log_warning( '[traffic_rollup] Tick could not be booked.', array( 'at' => $at ) );
		}
	}

	/**
	 * Pull the booked tick forward to the next request, for a backlog that is still
	 * being worked off.
	 *
	 * The pending event is dropped first: `wp_schedule_single_event()` refuses a
	 * duplicate of the same hook within ten minutes, so without that the earlier
	 * booking would silently be a no-op.
	 *
	 * Those are two separate writes of the `cron` option, and between them the chain does
	 * not exist — a refused re-booking leaves nothing behind, hence the error.
	 */
	private static function advance_next_tick(): void {
		$next = wp_next_scheduled( self::CRON_HOOK );

		if ( false !== $next ) {
			if ( $next <= time() ) {
				Logger::log_info(
					'[traffic_rollup] Tick is already due; nothing to pull forward.',
					array(
						'at'      => $next,
						'age_sec' => time() - (int) $next,
					)
				);

				return;
			}

			wp_unschedule_event( $next, self::CRON_HOOK );
		}

		$at = time();

		if ( ! self::book_tick( $at ) ) {
			Logger::log_error(
				'[traffic_rollup] Chain dropped: the tick was unscheduled but could not be re-booked.',
				array( 'at' => $at )
			);
		}
	}

	/**
	 * Rows the raw phases wrote: zero means no request reached this blog's log since the
	 * last tick. The fold and unique-IP phases are left out — they rewrite open buckets on a
	 * clock of their own, traffic or not.
	 *
	 * @param array<string,int> $written
	 */
	private static function raw_rows( array $written ): int {
		$rows = 0;
		foreach ( AnalyticsTier::KINDS as $kind ) {
			$rows += (int) ( $written[ $kind ] ?? 0 );
		}

		return $rows;
	}

	/**
	 * Back off after an idle tick, reset after a busy one. Only an idle tick moves the
	 * booking: the one {@see self::run()} made first is {@see self::TICK_INTERVAL} out,
	 * which is what a busy chain wants.
	 */
	private static function pace( bool $idle ): void {
		$current = (int) get_option( self::OPTION_IDLE_INTERVAL, 0 );

		if ( ! $idle ) {
			if ( $current > 0 ) {
				delete_option( self::OPTION_IDLE_INTERVAL );
			}

			return;
		}

		$wait = min( self::IDLE_MAX_INTERVAL, max( self::TICK_INTERVAL, $current ) * 2 );
		if ( $wait !== $current ) {
			update_option( self::OPTION_IDLE_INTERVAL, $wait, false );
		}

		$next = wp_next_scheduled( self::CRON_HOOK );
		$at   = time() + $wait;
		if ( false === $next || $next <= time() || $next >= $at ) {
			return;
		}

		wp_unschedule_event( $next, self::CRON_HOOK );
		if ( ! self::book_tick( $at ) ) {
			Logger::log_error(
				'[traffic_rollup] Chain dropped: the tick was unscheduled but could not be re-booked.',
				array( 'at' => $at )
			);
		}
	}

	/**
	 * Book one tick at `$at`; whether WordPress accepted it.
	 */
	private static function book_tick( int $at ): bool {
		if ( WpVersion::at_least( '5.7' ) ) {
			return true === wp_schedule_single_event( $at, self::CRON_HOOK, array(), true );
		}

		// WordPress < 5.7 has no `$wp_error`: a refusal is `false`, a booking `true` from
		// 5.1 and nothing at all before it.
		return false !== wp_schedule_single_event( $at, self::CRON_HOOK );
	}

	/**
	 * Post-tick chain check, from `run()`'s `finally` so a thrown tick is covered too.
	 *
	 * WP-Cron keeps the whole schedule in one autoloaded `cron` option that every process
	 * reads, mutates and writes back whole, with no locking — so a booking is lost by
	 * being overwritten, silently.
	 */
	private static function log_chain_state( float $started ): void {
		$duration = round( microtime( true ) - $started, 3 );

		self::forget_cached_schedule();

		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			Logger::log_warning(
				'[traffic_rollup] Chain is gone after the tick; a concurrent process overwrote the booking.',
				array( 'duration_sec' => $duration )
			);
		} elseif ( $duration > self::TICK_INTERVAL ) {
			// Past the interval the next tick is already due, and past WP_CRON_LOCK_TIMEOUT
			// (60 s) WP spawns a second runner on top — each one a concurrent writer.
			Logger::log_warning(
				'[traffic_rollup] Tick outlived its interval; concurrent ticks can overwrite the schedule.',
				array( 'duration_sec' => $duration )
			);
		}

		// Nothing re-books these two until activation, so losing them is permanent.
		foreach ( array( self::CRON_WATCHDOG_HOOK, self::CRON_PURGE_HOOK ) as $hook ) {
			if ( false === wp_next_scheduled( $hook ) ) {
				Logger::log_warning( '[traffic_rollup] A cron event is missing.', array( 'event' => $hook ) );
			}
		}
	}

	/**
	 * Drop this request's cached view of the `cron` option, but only where that view can
	 * actually be stale.
	 *
	 * Without a persistent object cache `alloptions` is a per-request array: loaded once and
	 * never re-read, so a booking another process has overwritten since is invisible until
	 * the entry is dropped — and dropping it costs one autoloaded-options read, in this
	 * request only.
	 *
	 * With a persistent cache both halves invert. The view is already current, because
	 * `alloptions` is then a *shared* key that `update_option()` rewrites on every write, so
	 * the process that overwrote the schedule also refreshed what this one reads. And the
	 * delete stops being local: it invalidates that shared key for the whole site, making
	 * every following request re-read every autoloaded option from MySQL — once a minute,
	 * and back-to-back while a tick works off a backlog, since it then re-books itself for
	 * the next request rather than the next minute. That is a site-wide cache flush per tick
	 * bought for no extra freshness.
	 */
	private static function forget_cached_schedule(): void {
		if ( wp_using_ext_object_cache() ) {
			return;
		}

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'cron', 'options' );
	}

	/**
	 * Run a rollup phase, logging and swallowing whatever it throws — a cron callback
	 * must not let an exception escape into the request that triggered it.
	 *
	 * @param callable(TrafficRollupService):array<string,mixed> $phase
	 * @return array<string,mixed>
	 */
	private static function guard( string $message, callable $phase ): array {
		try {
			return $phase( self::service() );
		} catch ( \Throwable $e ) {
			Logger::log_error( $message, array( 'error' => $e->getMessage() ) );
			return array();
		}
	}

	/**
	 * Cron callbacks are static, so the service is built here rather than resolved from
	 * the container — the same trade-off `RequestLogsPurger` makes for its cron entries.
	 */
	private static function service(): TrafficRollupService {
		return new TrafficRollupService( new TrafficAggregatesRepository() );
	}
}
