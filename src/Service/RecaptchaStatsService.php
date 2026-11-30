<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaResult;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\RecaptchaScoresRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The reCAPTCHA score chart: counts scored submissions, reads every stored one back as
 * an 11-bucket histogram, resets them, and ages them out.
 */
class RecaptchaStatsService {

	public const PURGE_HOOK = DURABL_PREFIX . 'purge_recaptcha_scores';

	public const MAX_AGE_DAYS = 30;

	private const PURGE_BATCH = 5000;

	private const PURGE_MAX_BATCHES = 20;

	/** @var RecaptchaScoresRepository */
	private $repository;

	public function __construct( RecaptchaScoresRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Count a scored submission on today's UTC row; a submission without a score is not
	 * counted. A failed write is logged by the repository and never reaches the sign-in.
	 */
	public function record( string $form, RecaptchaResult $result ): void {
		if ( RecaptchaResult::OUTCOME_SCORED !== $result->outcome() ) {
			return;
		}

		$this->repository->increment( gmdate( 'Y-m-d' ), $form, $result->bucket() );
	}

	/**
	 * The chart's payload: every stored score of this network — retention keeps at most
	 * {@see self::MAX_AGE_DAYS} days — in 11 buckets from 0.0 to 1.0. `null` when the query
	 * failed, so the screen does not read it as "no traffic".
	 *
	 * @return array{buckets: array<int, array{score: string, hits: int}>}|null
	 */
	public function histogram(): ?array {
		$hits = $this->repository->hits_by_bucket();
		if ( null === $hits ) {
			return null;
		}

		$buckets = array();
		for ( $bucket = 0; $bucket <= 10; $bucket++ ) {
			$buckets[] = array(
				'score' => number_format( $bucket / 10, 1, '.', '' ),
				'hits'  => $hits[ $bucket ] ?? 0,
			);
		}

		return array( 'buckets' => $buckets );
	}

	/**
	 * Forget this network's counters. False when the statement failed; the repository logs it.
	 */
	public function reset(): bool {
		$deleted = $this->repository->delete_for_network();
		if ( null === $deleted ) {
			return false;
		}

		Logger::log_info(
			'[recaptcha_scores] Score statistics reset.',
			array(
				'count'  => $deleted,
				'source' => 'settings',
			)
		);

		return true;
	}

	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::PURGE_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::PURGE_HOOK );
	}

	/**
	 * Hourly, once per network: drop the days past {@see self::MAX_AGE_DAYS}, in bounded
	 * batches, so a backlog drains over the next runs instead of one long statement.
	 */
	public function purge_expired(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_RECAPTCHA_SCORES_PURGE,
			HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS,
			function (): void {
				$cutoff = gmdate( 'Y-m-d', time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS );

				for ( $i = 0; $i < self::PURGE_MAX_BATCHES; $i++ ) {
					$deleted = $this->repository->delete_older_than( $cutoff, self::PURGE_BATCH );
					if ( self::PURGE_BATCH !== $deleted ) {
						return;
					}
				}
			}
		);
	}
}
