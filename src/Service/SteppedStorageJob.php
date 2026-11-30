<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * The job contract the two Tools → Database storage measurements share (TM-3009):
 * Files on disk ({@see DiskUsageService}) and Database storage
 * ({@see DatabaseStorageService}).
 *
 * **Measured in the background only.** Neither the REST request that asks for a
 * measurement nor a visitor's request measures: {@see self::request()} records a run
 * (its checkpoint, {@see self::state_option()}) and dispatches its first step; the steps,
 * their lock, their transport and their self-healing are {@see SteppedJob}'s. An
 * abandoned run keeps the last finished result.
 *
 * **One run per network.** The start of a run and every step serialise on a network
 * lock ({@see self::lock_name()}); a second request while a run is in progress is
 * refused with 409.
 */
abstract class SteppedStorageJob extends SteppedJob {

	public const STATUS_IDLE    = 'idle';
	public const STATUS_RUNNING = 'running';

	/** Record a fresh run. Called under the lock with no run in progress. */
	abstract protected function start(): void;

	/**
	 * Start a run and dispatch its first step.
	 *
	 * @return true|\WP_Error `precondition` (409) while a run is in progress.
	 */
	public function request() {
		$started = $this->locked(
			function (): bool {
				NetworkOptions::unprime( static::state_option() );
				$this->expire_stalled();

				if ( null !== $this->state() ) {
					return false;
				}

				$this->start();

				return true;
			}
		);

		if ( true !== $started ) {
			return ApiError::precondition(
				'durabl_calculation_running',
				__( 'The storage calculation is already running', 'durabl' )
			);
		}

		static::dispatch_step();

		return true;
	}
}
