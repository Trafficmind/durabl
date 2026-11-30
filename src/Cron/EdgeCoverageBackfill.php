<?php

namespace Durabl\Plugin\Cron;

use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\EdgeCoverage;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Lifecycle\NetworkSites;

defined( 'ABSPATH' ) || exit;

/**
 * One-off fill of {@see EdgeCoverage} from every blog's stored assignment status, for
 * a network whose blogs computed their verdicts before the index existed.
 *
 * A background event rather than an upgrade step: `Upgrader::run()` runs on `init` of
 * any request, a visitor's included, and the walk switches into every blog of the
 * network. It is booked from the one screen that reads the index
 * ({@see \Durabl\Plugin\Admin\Admin}), in the blog serving that screen, so the
 * event is due on a blog that is being visited.
 */
final class EdgeCoverageBackfill {

	public const CRON_HOOK = DURABL_PREFIX . 'edge_index_backfill';

	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Book the fill unless the index is complete, the network is too large to walk, or
	 * it is already queued.
	 */
	public static function schedule_if_needed(): void {
		if ( ! is_multisite() || EdgeCoverage::built() || NetworkSites::too_large() ) {
			return;
		}

		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time(), self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::CRON_HOOK );
	}

	/**
	 * Walk the network once and stamp the index complete.
	 *
	 * Reads the raw stored status, not {@see DomainState::status()}: the index mirrors
	 * the option, and the gate is applied when it is read. A blog that recomputes while
	 * the walk runs may be written back with the status read a moment earlier; its next
	 * recompute corrects that, because {@see EdgeCoverage::mark()} compares against the
	 * index.
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			return;
		}

		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_EDGE_INDEX_BACKFILL,
			0,
			static function (): void {
				// Another request may have finished the fill while this one waited to run.
				NetworkOptions::unprime( EdgeCoverage::OPTION_BUILT );
				if ( EdgeCoverage::built() ) {
					return;
				}

				$verdicts = array();
				$visited  = NetworkSites::each_blog(
					static function ( int $blog_id ) use ( &$verdicts ): void {
						$verdicts[ $blog_id ] = DomainState::STATUS_ASSIGNED === (string) get_option( DomainState::OPTION_STATUS, '' );
					},
					'edge-index-backfill'
				);

				if ( null === $visited ) {
					return;
				}

				EdgeCoverage::apply( $verdicts );
				EdgeCoverage::mark_built();
			}
		);
	}
}
