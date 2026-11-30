<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * How one step of a background chain is timed and sent — shared by the Tools → Database
 * jobs (TM-3009): the two storage measurements ({@see \Durabl\Plugin\Service\SteppedStorageJob})
 * and the database operations ({@see \Durabl\Plugin\Service\DatabaseOperationsService}).
 *
 * A step travels like the CDN scan's ({@see LoopbackDetector::dispatch_ajax()}): a signed,
 * fire-and-forget self-request to `admin-ajax.php`, aimed at the webserver directly before
 * the public domain, so the chain does not depend on `spawn_cron()` reaching the site
 * through a CDN, an edge WAF or hairpin NAT. Where no loopback works, the step is a WP-Cron
 * event booked without arguments, so a pending one is never doubled.
 */
final class BackgroundStep {

	/** Wall-clock bounds of one step, in seconds — see {@see self::budget()}. */
	public const MIN_SECONDS = 8;
	public const MAX_SECONDS = 20;

	/**
	 * Wall-clock budget of one step: half of `max_execution_time`, within
	 * [{@see self::MIN_SECONDS}, {@see self::MAX_SECONDS}]; the upper bound where PHP sets
	 * no limit (CLI, `0`, an unreadable value).
	 */
	public static function budget(): float {
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit <= 0 ) {
			return (float) self::MAX_SECONDS;
		}

		return (float) max( self::MIN_SECONDS, min( self::MAX_SECONDS, intdiv( $limit, 2 ) ) );
	}

	/**
	 * Send the next step: over the loopback when a strategy works here, else as the WP-Cron
	 * event `$hook` nudged to run now.
	 */
	public static function dispatch( string $action, string $hook ): void {
		if ( LoopbackDetector::dispatch_ajax( $action ) ) {
			return;
		}

		if ( false === wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( time(), $hook );
		}
		self::nudge_cron();
	}

	/**
	 * Ask WP-Cron to run now rather than on the next visit, so a quiet site does not wait
	 * for traffic. Skipped where the site runs cron by other means.
	 */
	public static function nudge_cron(): void {
		if ( ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
			return;
		}

		spawn_cron();
	}
}
