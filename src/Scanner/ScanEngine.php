<?php
namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Scanner\Checks\AbstractCheck;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Checks\CheckInterface;
use Durabl\Plugin\Scanner\Checks\CheckRunResult;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

class ScanEngine {

	/**
	 * Ordered list of checks to execute.
	 *
	 * @var CheckInterface[]
	 */
	private $checks;

	/** @var ScanStatus */
	private $status;

	/** @var int|null */
	private $run_id;

	/**
	 * Active scan timer, injected into each check before run() is called.
	 * Null disables time-limit enforcement (useful in unit tests).
	 *
	 * @var ScanTimer|null
	 */
	private $timer;

	/**
	 * Run-scoped activity logger. Null disables structured logging (e.g. tests).
	 *
	 * @var ScanLogger|null
	 */
	private $logger;

	/**
	 * Constructs the engine with an ordered list of checks to execute.
	 *
	 * @param CheckInterface[] $checks Ordered list of checks to run.
	 * @param ScanStatus       $status Tracks live progress for polling.
	 * @param int|null         $run_id Optional DB run ID stored in ScanStatus for the frontend.
	 * @param ScanTimer|null   $timer  Timer injected into each check; null = no time limit.
	 * @param ScanLogger|null  $logger Run-scoped logger injected into each check; null = no logging.
	 */
	public function __construct( array $checks, ScanStatus $status, ?int $run_id = null, ?ScanTimer $timer = null, ?ScanLogger $logger = null ) {
		$this->checks = $checks;
		$this->status = $status;
		$this->run_id = $run_id;
		$this->timer  = $timer;
		$this->logger = $logger;
	}

	/**
	 * Execute one step of the scan — either the first call to a check or a
	 * continuation of a paused one — and return the next checkpoint.
	 *
	 * Returns null when the scan is complete (last check finished).
	 * Returns ['index' => N, 'state' => S] to indicate what should be passed
	 * to the next run_chunk() call: same index if the check needs more steps,
	 * or next index with null state when advancing to the following check.
	 *
	 * @param int                                          $index       Zero-based index into the checks array.
	 * @param array<string, mixed>|null                    $state       Null on a check's first call; opaque array on resume.
	 * @param (callable(CheckFinding[], string): void)|null $on_findings Called after each step with the step's
	 *                                                                  findings and the check id.
	 * @return array{index:int,state:array<string, mixed>|null}|null
	 */
	public function run_chunk( int $index, ?array $state, ?callable $on_findings = null ): ?array {
		if ( 0 === $index && null === $state ) {
			$this->status->mark_started(
				count( $this->checks ),
				null !== $this->run_id ? (string) $this->run_id : null,
				array_map(
					static function ( CheckInterface $check ): string {
						return $check->id();
					},
					$this->checks
				)
			);
		}

		if ( ! isset( $this->checks[ $index ] ) ) {
			$this->status->mark_completed();
			return null;
		}

		$check        = $this->checks[ $index ];
		$check_logger = null !== $this->logger ? $this->logger->for_check( $check->id() ) : null;

		// Inject runtime context so checks can enforce time limits, access the
		// file index, and emit run-scoped activity logs.
		if ( $check instanceof AbstractCheck ) {
			$check->set_timer( $this->timer );
			if ( null !== $this->run_id ) {
				$check->set_run_id( $this->run_id );
			}
			$check->set_logger( $check_logger );
			$check->set_status( $this->status );
		}

		if ( null === $state ) {
			$this->status->mark_check_started( $index, $check->id(), $check->label() );
			if ( null !== $check_logger ) {
				$check_logger->info(
					'check_started',
					/* translators: %s: check label */
					sprintf( __( 'Started: %s', 'durabl' ), $check->label() ),
					array( 'index' => $index )
				);
			}
		}

		$result = $this->invoke_check( $check, $state, $check_logger );

		if ( null !== $on_findings && ! empty( $result->findings ) ) {
			$on_findings( $result->findings, $check->id() );
		}

		if ( $result->is_unverified() ) {
			$this->status->mark_check_unverified( $check->id() );
		}

		if ( null !== $result->next_state ) {
			return array(
				'index' => $index,
				'state' => $result->next_state,
			);
		}

		$this->status->mark_check_done( $check->id() );

		$found = $this->status->findings_for_check( $check->id() );
		if ( null !== $check_logger ) {
			$check_logger->info(
				'check_completed',
				$found > 0
					? sprintf(
						/* translators: 1: check label, 2: number of issues found by the check */
						_n( 'Completed: %1$s — Findings: %2$d', 'Completed: %1$s — Findings: %2$d', $found, 'durabl' ),
						$check->label(),
						$found
					)
					: sprintf(
						/* translators: %s: check label */
						__( 'Completed: %s — no issues', 'durabl' ),
						$check->label()
					),
				array( 'issues' => $found )
			);
		}

		if ( ! isset( $this->checks[ $index + 1 ] ) ) {
			$this->status->mark_completed();
			return null;
		}

		return array(
			'index' => $index + 1,
			'state' => null,
		);
	}

	/**
	 * Invoke a single check, catching any exceptions so one broken check
	 * cannot abort the rest of the scan.
	 *
	 * @param array<string, mixed>|null $state
	 */
	private function invoke_check( CheckInterface $check, ?array $state, ?ScanLogger $check_logger = null ): CheckRunResult {
		try {
			$result   = $check->run( $state );
			$findings = array_values(
				array_filter(
					$result->findings,
					static function ( $f ) {
						return $f instanceof CheckFinding;
					}
				)
			);
			return new CheckRunResult( $findings, $result->next_state, $result->unverified );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Scanner check failed: ' . $check->id(),
				array(
					'check'     => $check->id(),
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
					'at'        => $e->getFile() . ':' . $e->getLine(),
				)
			);
			if ( null !== $check_logger ) {
				$check_logger->error(
					'check_failed',
					/* translators: %s: check label */
					sprintf( __( 'The security check %s could not be completed', 'durabl' ), $check->label() ),
					array(
						'exception' => get_class( $e ),
						'message'   => $e->getMessage(),
					)
				);
			}
			// A check that threw looked at nothing: it completes, without a verdict.
			return new CheckRunResult( array(), null, true );
		}
	}
}
