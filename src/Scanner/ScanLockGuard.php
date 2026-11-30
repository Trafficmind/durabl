<?php
namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Repository\ScanRunsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a scan is currently active — live status (with a stale-lock timeout
 * so a crashed scan does not block forever) OR a pending/running ScanRun row
 * OR a step of a stopped run still running.
 * Single source of truth for the start-scan and settings-write guards.
 */
class ScanLockGuard {

	/**
	 * A stopped run whose step was still running when the stop landed: `{run_id, until}`.
	 * Born network-scoped, removed by name on uninstall.
	 */
	const OPTION_STOPPED_STEP = DURABL_PREFIX . 'scan_stopped_step';

	/** @var ScanStatus */
	private $scan_status;
	/** @var ScanRunsRepository */
	private $runs;

	public function __construct(
		ScanStatus $scan_status,
		ScanRunsRepository $runs
	) {
		$this->scan_status = $scan_status;
		$this->runs        = $runs;
	}

	public function is_in_progress(): bool {
		return $this->scan_status->is_running() || $this->runs->has_active_run() || $this->stopped_step_running();
	}

	/**
	 * Whether a step of a stopped run is still running. It writes the live status from the
	 * copy it read before the stop, so a run started meanwhile would have its status
	 * overwritten. Held until the step ends, or until `until` for a step that died.
	 */
	public function stopped_step_running(): bool {
		$held = NetworkOptions::get( self::OPTION_STOPPED_STEP, null );

		return is_array( $held ) && (int) ( $held['until'] ?? 0 ) > time();
	}

	public function hold_for_stopped_step( int $run_id, int $until ): void {
		NetworkOptions::update(
			self::OPTION_STOPPED_STEP,
			array(
				'run_id' => $run_id,
				'until'  => $until,
			),
			false
		);
	}

	/**
	 * Drops the hold `$run_id`'s stop left, read past this request's cached copy: the stop
	 * that wrote it ran in another request.
	 */
	public function release_stopped_step( int $run_id ): void {
		NetworkOptions::unprime( self::OPTION_STOPPED_STEP );
		wp_cache_delete( self::OPTION_STOPPED_STEP, 'options' );

		$held = NetworkOptions::get( self::OPTION_STOPPED_STEP, null );
		if ( is_array( $held ) && (int) ( $held['run_id'] ?? 0 ) === $run_id ) {
			NetworkOptions::delete( self::OPTION_STOPPED_STEP );
		}
	}
}
