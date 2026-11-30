<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\CustomRulesLogsRepository;

defined( 'ABSPATH' ) || exit;

/** Age and row-cap retention of the shared custom-rule hit counters. */
class CustomRulesLogsRetentionService {

	public const PURGE_HOOK = DURABL_PREFIX . 'purge_custom_rules_logs';

	/** The longest window the rules screen charts is 168 hours; a day more covers its first bucket. */
	public const MAX_AGE_DAYS = 8;

	public const MAX_ROWS = 100000;

	private const PURGE_BATCH = 5000;

	private const PURGE_MAX_BATCHES = 20;

	/** @var CustomRulesLogsRepository */
	private $repository;

	public function __construct( CustomRulesLogsRepository $repository ) {
		$this->repository = $repository;
	}

	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::PURGE_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::PURGE_HOOK );
	}

	public function purge(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_CUSTOM_RULES_LOGS_PURGE,
			HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS,
			function (): void {
				$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS );

				for ( $i = 0; $i < self::PURGE_MAX_BATCHES; $i++ ) {
					$deleted = $this->repository->delete_older_than( $cutoff, self::PURGE_BATCH );
					if ( null === $deleted ) {
						Logger::log_error( '[custom_rules_logs] Age retention query failed.' );
					}
					if ( self::PURGE_BATCH !== $deleted ) {
						break;
					}
				}

				for ( $i = 0; $i < self::PURGE_MAX_BATCHES; $i++ ) {
					$deleted = $this->repository->delete_beyond_newest( self::MAX_ROWS, self::PURGE_BATCH );
					if ( null === $deleted ) {
						Logger::log_error( '[custom_rules_logs] Row cap query failed.' );
					}
					if ( self::PURGE_BATCH !== $deleted ) {
						return;
					}
				}
			}
		);
	}
}
