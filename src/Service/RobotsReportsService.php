<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\RobotsSnapshotFetcher;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\RobotsEventsRepository;
use Durabl\Plugin\Tools\Analytics\Rollup\TrafficRollupCron;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/** Local report evaluation runs separately from HTTP snapshot collection. */
class RobotsReportsService {
	public static function register_hooks(): void {
		add_action( TrafficRollupCron::CRON_HOOK, array( __CLASS__, 'run' ), 5 );
	}

	public static function run(): void {
		self::process( 2.0 );
	}

	/**
	 * Decide pending events against the snapshot that was in force when each was
	 * observed. Background only; one compiled snapshot at a time bounds memory under
	 * policy churn, and an event no snapshot can answer is settled as `unknown`.
	 */
	public static function evaluate_pending( RobotsEventsRepository $events, int $limit = 1000, float $seconds = 2.0 ): int {
		$deadline       = microtime( true ) + max( 0.01, min( 2.0, $seconds ) );
		$current_origin = RobotsSnapshotFetcher::configured_origin();
		$snapshot_id    = -1;
		$policy         = null;
		$processed      = 0;
		foreach ( $events->pending( $limit ) as $event ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			$result = array(
				'decision'  => 'unknown',
				'directive' => '',
			);
			if ( $event['origin'] === $current_origin && ! (bool) $event['uncertain'] && '' !== $event['product'] ) {
				$id = $events->snapshot_in_force( $event['origin'], $event['created_at'] );
				if ( $id !== $snapshot_id ) {
					$snapshot_id = $id;
					$body        = $id > 0 ? $events->snapshot_body( $id ) : null;
					$policy      = null !== $body ? new RobotsPolicy( $body['body'], $body['content_type'] ) : null;
				}
				if ( null !== $policy ) {
					$result = $policy->evaluate( $event['product'], $event['path'] );
				}
			}
			$events->store_decision( (int) $event['id'], $result['decision'], $result['directive'] );
			++$processed;
		}
		return $processed;
	}

	/** Switched-blog sweeps share the same lock and honor their remaining budget. */
	public static function process( float $seconds ): void {
		if ( $seconds <= 0 ) {
			return;
		}
		try {
			NamedLock::with(
				'robots_reports',
				0,
				static function () use ( $seconds ): void {
					$events = new RobotsEventsRepository();
					self::evaluate_pending( $events, 1000, $seconds );
					$events->purge();
				}
			);
		} catch ( \Throwable $error ) {
			Logger::log_warning( 'Durabl: local robots report evaluation failed.' );
		}
	}
}
