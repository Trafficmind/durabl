<?php

namespace Durabl\Plugin\Logging;

use Durabl\Plugin\Compat\Cron;
use FilesystemIterator;
use SplFileInfo;
use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron retention for the file-based logs produced by {@see Logger}.
 *
 * Two reaping passes run on the weekly cron (see {@see self::run()}):
 *   - {@see self::prune_old_months()} deletes whole `YYYY-MM` month buckets older
 *     than the current month across every channel; the current month and the
 *     shipping spool dirs (`.outbox` / `.dead_letter`, which are not month
 *     buckets) survive it.
 *   - {@see self::prune_dead_letter()} ages out exhausted shipping batches so the
 *     dead-letter folder can't grow without bound under sustained delivery
 *     failure. `.outbox` is deliberately left alone — it self-drains (batches
 *     deliver or graduate to dead-letter), so trimming it would drop logs still
 *     mid-retry.
 *
 * The whole tree is removed on uninstall by {@see PrivateStorage::purge()}.
 * Logger writes; this class reaps — mirroring
 * {@see \Durabl\Plugin\RequestLog\RequestLogsPurger} for the DB request log.
 */
class LogsPurger {

	public const CRON_PRUNE_HOOK = DURABL_PREFIX . 'prune_logs';

	/**
	 * Retention for dead-lettered shipping batches, in days. Longer than the
	 * monthly log window on purpose: a dead-letter file flags a persistent
	 * delivery failure worth investigating before it's reaped.
	 */
	public const DEAD_LETTER_MAX_AGE_DAYS = 30;

	/** How long one network-wide prune suppresses another blog's weekly event. */
	private const PRUNE_WINDOW_SECONDS = 6 * DAY_IN_SECONDS;

	/**
	 * Wire the prune action. Call once from Plugin::init(). Uses WP's built-in
	 * schedules ({@see self::recurrence()}), so no cron_schedules filter is needed.
	 */
	public static function register_hooks(): void {
		add_action( self::CRON_PRUNE_HOOK, array( __CLASS__, 'run' ) );
	}

	/**
	 * Activation entry: book the weekly prune job if it isn't already
	 * scheduled. First run fires after one day so we don't compete with
	 * the activation request. The interval only governs how often stale
	 * buckets are reaped — the retention window itself is fixed by
	 * {@see self::prune_old_months()} (keep the current month, drop older).
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::CRON_PRUNE_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, self::recurrence(), self::CRON_PRUNE_HOOK );
		}
	}

	/**
	 * `weekly` from WordPress 5.4, which added it to the built-in schedules. Before it the
	 * name is unknown and `wp_schedule_event()` books nothing, so the prune would never
	 * run: there it is booked `daily`. The passes are idempotent and cheap, and on a
	 * network {@see self::PRUNE_WINDOW_SECONDS} still lets one run through per week.
	 */
	public static function recurrence(): string {
		return WpVersion::at_least( '5.4' ) ? 'weekly' : 'daily';
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::CRON_PRUNE_HOOK );
	}

	/**
	 * Cron entry point: run both retention passes. Each is independent and
	 * idempotent, so a failure in one cannot block the other.
	 *
	 * Once per network ({@see NetworkJobGuard}): the log tree lives under
	 * `wp-content`, so it is one tree for the whole network while the weekly event is
	 * booked in every blog's `cron` option. The window is wide because those bookings
	 * are not aligned — each blog books `weekly` from its own activation, so two blogs
	 * can be days apart — and still short enough that next week's pass always runs.
	 */
	public static function run(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_LOGS_PRUNE,
			self::PRUNE_WINDOW_SECONDS,
			static function (): void {
				self::prune_old_months();
				self::prune_dead_letter();
			}
		);
	}

	/**
	 * Delete every month-bucket directory whose name is older than the
	 * current month, across all channel dirs (including the merged
	 * `shippable` dir warning/error/fatal share — see
	 * {@see Logger::channel_dir()}). The `YYYY-MM` directory names are
	 * zero-padded, so a string comparison against the current month works
	 * without parsing.
	 *
	 * Idempotent: missing dirs are silently skipped. Safe to invoke
	 * manually (WP-CLI) in addition to the scheduled monthly run.
	 */
	public static function prune_old_months(): void {
		$base = Logger::logs_root();
		if ( ! is_dir( $base ) ) {
			return;
		}

		// UTC ($gmt = true) to match the basis Logger buckets day files on.
		$current_month = current_time( 'Y-m', true );

		foreach ( new FilesystemIterator( $base, FilesystemIterator::SKIP_DOTS ) as $channel_entry ) {
			if ( ! $channel_entry instanceof SplFileInfo || ! $channel_entry->isDir() ) {
				continue;
			}
			foreach ( new FilesystemIterator( $channel_entry->getPathname(), FilesystemIterator::SKIP_DOTS ) as $month_entry ) {
				if ( ! $month_entry instanceof SplFileInfo || ! $month_entry->isDir() ) {
					continue;
				}
				$month_name = $month_entry->getFilename();
				// Skip names that don't look like YYYY-MM — leave foreign content alone.
				if ( 1 !== preg_match( '/^\d{4}-\d{2}$/', $month_name ) ) {
					continue;
				}
				if ( $month_name >= $current_month ) {
					continue;
				}
				PrivateStorage::delete_tree( $month_entry->getPathname() );
			}
		}
	}

	/**
	 * Delete dead-lettered shipping batches older than
	 * {@see self::DEAD_LETTER_MAX_AGE_DAYS}, by file mtime. Bounds the dead-letter
	 * folder under sustained delivery failure (it is otherwise only reaped on
	 * uninstall). `.outbox` is intentionally left untouched.
	 *
	 * Idempotent: a missing folder is a no-op.
	 */
	public static function prune_dead_letter(): void {
		$dir = LogShipper::dead_letter_dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$cutoff = time() - ( self::DEAD_LETTER_MAX_AGE_DAYS * DAY_IN_SECONDS );

		foreach ( new FilesystemIterator( $dir, FilesystemIterator::SKIP_DOTS ) as $entry ) {
			if ( ! $entry instanceof SplFileInfo || ! $entry->isFile() || $entry->getMTime() > $cutoff ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $entry->getPathname() );
		}
	}
}
