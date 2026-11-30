<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Service\ScanRunService;

defined( 'ABSPATH' ) || exit;

/**
 * Starts a security scan, the same run the Vulnerability Scanner's own button starts.
 */
class RunScan implements QuickAction {

	public const KEY = 'run_scan';

	/** @var ScanRunService */
	private $runs;

	public function __construct( ScanRunService $runs ) {
		$this->runs = $runs;
	}

	public function key(): string {
		return self::KEY;
	}

	/**
	 * Start the run; a scan already running is the service's refusal.
	 *
	 * @param array<string, mixed> $args  Unused.
	 * @param \WP_User             $actor Unused.
	 * @return array{status: string, report: array<string, mixed>}|\WP_Error
	 */
	public function run( array $args, \WP_User $actor ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed
		$run = $this->runs->start_scan();
		if ( is_wp_error( $run ) ) {
			return $run;
		}

		return array(
			'status' => ActionJournal::STATUS_SUCCESS,
			'report' => array( 'run_id' => (int) $run->id ),
		);
	}
}
