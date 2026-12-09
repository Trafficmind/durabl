<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Model\ScanLog;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Repository\ScanLogsRepository;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\CheckRegistry;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Notifications\ScanNotificationDispatcher;
use Durabl\Plugin\Scanner\MalwareScanProgress;
use Durabl\Plugin\Scanner\ScanEngine;
use Durabl\Plugin\Scanner\ScanLockGuard;
use Durabl\Plugin\Scanner\ScanLogger;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\ScanTimer;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanPerformance;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Resumable scan lifecycle & execution loop: start/stop, per-chunk
 * processing, watchdog recovery, checkpoint persistence, and live status.
 */
class ScanRunService {

	private const WATCHDOG_INTERVAL      = 300;
	private const LOW_RESOURCE_DELAY_SEC = 3;

	/** How long a handed-out step (loopback or cron event) may wait to be claimed before it counts as lost. */
	private const STEP_DISPATCH_GRACE_SECONDS = 120;

	/** A held step lock younger than this belongs to a live step; floor of the window, see step_lock_window(). */
	private const STEP_LOCK_MIN_SECONDS = 600;

	/** Hard cap on activity-log rows kept per run; oldest non-summary rows are trimmed first. */
	private const MAX_LOGS_PER_RUN = 10000;

	/** How many of an aborted run's summary and error log rows the retained run keeps. */
	private const MAX_KEPT_ABORTED_LOGS = 50;

	/** How many carried log rows the retained run keeps after its own, over every aborted run since it. */
	private const MAX_CARRIED_LOGS = 200;

	/** The last row a complete run writes into its own log; carried rows follow it. */
	private const EVENT_RUN_COMPLETED = 'run_completed';

	/** @var ScanRunsRepository */
	private $runs;
	/** @var ScanIssuesRepository */
	private $issues;
	/** @var ScanStatus */
	private $scan_status;
	/** @var CheckRegistry */
	private $registry;
	/** @var ScanLogsRepository */
	private $logs;
	/** @var ScanIgnoreRuleService */
	private $ignore_rules;
	/** @var ScanLockGuard */
	private $lock_guard;
	/** @var MalwareScanProgress */
	private $malware_progress;
	/** @var ScanHistoryService */
	private $history;
	/** @var AbortedRunFindings|null */
	private $aborted_findings;
	/** @var ScanNotificationDispatcher|null */
	private $notifier;
	/** @var ScanRunRecount|null */
	private $recount;

	public function __construct(
		ScanRunsRepository $runs,
		ScanIssuesRepository $issues,
		ScanStatus $scan_status,
		CheckRegistry $registry,
		ScanLogsRepository $logs,
		ScanIgnoreRuleService $ignore_rules,
		ScanLockGuard $lock_guard,
		MalwareScanProgress $malware_progress,
		ScanHistoryService $history,
		?AbortedRunFindings $aborted_findings = null,
		?ScanNotificationDispatcher $notifier = null,
		?ScanRunRecount $recount = null
	) {
		$this->runs             = $runs;
		$this->issues           = $issues;
		$this->scan_status      = $scan_status;
		$this->registry         = $registry;
		$this->logs             = $logs;
		$this->ignore_rules     = $ignore_rules;
		$this->lock_guard       = $lock_guard;
		$this->malware_progress = $malware_progress;
		$this->history          = $history;
		$this->aborted_findings = $aborted_findings;
		$this->notifier         = $notifier;
		$this->recount          = $recount;
	}

	/**
	 * Builds a run-scoped logger. Cheap to instantiate per call; the logger
	 * itself swallows persistence errors so logging never breaks a scan.
	 */
	private function logger_for( int $run_id ): ScanLogger {
		return new ScanLogger( $this->logs, $run_id );
	}

	/**
	 * Creates a pending run, stores a one-time token, and fires a non-blocking
	 * loopback to admin-ajax.php to begin execution immediately.
	 * Returns the new run (status: pending).
	 *
	 * @return ScanRun|\WP_Error
	 */
	public function start_scan() {
		if ( $this->lock_guard->is_in_progress() ) {
			if ( $this->lock_guard->stopped_step_running() ) {
				return ApiError::precondition( 'scan_running', __( 'The previous scan is still stopping. Try again in a moment.', 'durabl' ) );
			}
			return ApiError::precondition( 'scan_running', __( 'A scan is already in progress', 'durabl' ) );
		}

		$run = $this->runs->create();
		if ( null === $run ) {
			Logger::log_error( 'Failed to create scan run (DB insert returned null).' );
			return ApiError::internal( 'create_failed', __( 'The security scanner could not start a new scan', 'durabl' ) );
		}

		$token = wp_generate_password( 32, false );
		NetworkOptions::update( self::token_key( $run->id ), $token, false );

		// Record the wall-clock start time at the moment of scan initiation so
		// the total-timeout deadline is consistent across all loopback requests.
		$this->save_checkpoint( $run->id, 0, null, microtime( true ), $this->configured_resume_attempts(), time() );

		// Seed live status with the new run_id + a fresh heartbeat immediately (still
		// STATUS_IDLE — the first chunk flips it to running). Without this the polling
		// payload keeps the previous run's run_id until the first chunk lands, so the
		// browser-drive advance loop can't learn the pending run's id and can't
		// kickstart a scan whose first loopback was blocked until the 300 s watchdog.
		// A stopped, timed-out or failed run puts the retained complete run's snapshot back,
		// so it has to be kept before this run overwrites the live one.
		$retained = $this->runs->latest_complete( $run->id );
		$this->scan_status->retain( null !== $retained ? $retained->id : null );
		$this->scan_status->mark_pending( $run->id );

		wp_schedule_single_event( time() + self::WATCHDOG_INTERVAL, CronRegistry::SCAN_WATCHDOG, array( $run->id ) );

		$this->fire_step( $run->id, $token );

		return $run;
	}

	/**
	 * Stops a pending/running scan on explicit user request.
	 * Findings already persisted for the run are preserved and counted.
	 *
	 * @return ScanRun|\WP_Error
	 */
	public function stop_scan( int $run_id ) {
		if ( null === $this->runs->find( $run_id ) ) {
			return ApiError::not_found( 'not_found', __( 'The requested security scan run could not be found', 'durabl' ) );
		}

		if ( ! $this->runs->mark_stopped_if_active( $run_id ) ) {
			return ApiError::precondition( 'scan_not_running', __( 'Scan is not running', 'durabl' ) );
		}
		// Before close_run() clears the step lock this reads.
		$this->hold_while_step_runs( $run_id );

		$issues_count = $this->close_run(
			$run_id,
			ScanRun::STATUS_STOPPED,
			__( 'Scan was stopped by the user.', 'durabl' )
		);
		$this->logger_for( $run_id )->summary(
			'run_stopped',
			sprintf(
				/* translators: %d: number of issues found before the scan was stopped */
				__( 'Scan stopped — Issues found so far: %d', 'durabl' ),
				$issues_count
			),
			array( 'issues' => $issues_count )
		);
		// Read before the run may give way to the retained complete run and be deleted:
		// the answer describes the run that was stopped, never another one.
		$stopped = $this->runs->find( $run_id );
		$this->conclude_aborted_run( $run_id, ScanRun::STATUS_STOPPED, null, $issues_count );

		return null !== $stopped ? $stopped : ApiError::internal( 'stop_failed', __( 'The active security scan could not be stopped', 'durabl' ) );
	}

	/**
	 * Executed by the admin-ajax handler in the background process.
	 * Validates the token, runs one check step, persists findings, and fires
	 * the loopback for the next step.  Finalises or times-out the run when all
	 * checks are done or when the total scan budget is exhausted.
	 *
	 * @param int    $run_id DB run ID.
	 * @param string $token  One-time scan token generated in start_scan().
	 */
	public function process_step( int $run_id, string $token, bool $self_fire = true ): void {
		// This method is the authentication boundary: handle_ajax_run_check() passes
		// $_GET/header input straight through from an unauthenticated endpoint. Nothing
		// above the token check may cost a query, or a bare admin-ajax hit would buy a
		// 40-name option read.
		if ( $run_id <= 0 || '' === $token ) {
			return;
		}

		$stored_token = (string) NetworkOptions::get( self::token_key( $run_id ), '' );
		if ( '' === $stored_token || ! hash_equals( $stored_token, $token ) ) {
			return;
		}

		$run = $this->runs->find( $run_id );
		if ( null === $run ) {
			return;
		}

		// Serialize chunk execution across drivers: the background loopback/cron chain and
		// the browser-driven advance_step() share this claim, so two of them can never run
		// the same checkpoint concurrently. A failed claim means another driver is mid-step
		// and will continue the chain.
		if ( ! $this->try_claim_step( $run_id ) ) {
			return;
		}

		// Each chunk re-reads the budget, the enabled check set, and the checks' own
		// options. Below the claim: priming rewrites the shared `notoptions` entry the
		// claim's existence check is decided by, so it must not race another claim.
		ScanSettings::prime();

		$performance = ScanPerformance::get();
		$this->apply_memory_limit( $performance );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- ScanTimer enforces our own deadlines; disable PHP's max_execution_time so the loopback step is not killed mid-chunk before we can pause cleanly.
		@set_time_limit( 0 );
		@ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$has_next = false;
		try {
			$has_next = $this->run_step_locked( $run_id, $run, $performance );
		} finally {
			$this->release_step( $run_id );
			// After the lock: hold_while_step_runs() reads the lock after writing the hold. Every
			// step, not only a chain's last: a stop landing after the step read its run as active
			// still ends with it, and the next step's token is gone by then.
			$this->lock_guard->release_stopped_step( $run_id );
		}

		// Fire the next step only after releasing the lock (so the next driver can claim it) and
		// only when self-firing — the browser path drives the next advance itself. Terminal
		// outcomes (finish/timeout/stop/failure) return false and end the chain.
		if ( $has_next && $self_fire ) {
			$this->queue_next_step( $run_id, $token, $performance );
		}
	}

	/**
	 * Browser-driven single step: runs exactly one chunk in this authenticated request and does
	 * NOT self-fire the next loopback — the open admin tab drives the next advance. Shares the
	 * atomic step lock with the background loopback/cron chain, so the two never run a chunk
	 * concurrently. Reuses the stored one-time token as the internal gate (the caller is already
	 * authorized via the REST controller's manage_options check). Returns the fresh live status.
	 *
	 * @return array<string, mixed>
	 */
	public function advance_step( int $run_id ): array {
		if ( $run_id > 0 ) {
			$token = (string) NetworkOptions::get( self::token_key( $run_id ), '' );
			if ( '' !== $token ) {
				$this->process_step( $run_id, $token, false );
			}
		}

		return $this->get_status();
	}

	/**
	 * Runs one check chunk from the saved checkpoint while holding the step lock, persisting
	 * findings and the new checkpoint. Returns true when a further step should be dispatched,
	 * false on any terminal outcome (finish/timeout/stop/failure). Never self-fires — the caller
	 * dispatches the next step after releasing the lock.
	 *
	 * @param array<string, mixed> $performance Output of ScanPerformance::get().
	 */
	private function run_step_locked( int $run_id, ScanRun $run, array $performance ): bool {
		$checkpoint = $this->load_checkpoint( $run_id );
		$logger     = $this->logger_for( $run_id );

		$checks = $this->registry->enabled();

		if ( 0 === $checkpoint['index'] && null === $checkpoint['state'] ) {
			if ( ScanRun::STATUS_PENDING !== $run->status ) {
				return false;
			}
			$run = $this->runs->mark_started_if_pending( $run_id );
			if ( null === $run ) {
				return false;
			}
			// Update scan_status immediately after the DB transition so the watchdog's
			// is_running() check sees an alive chain before the first run_chunk() call.
			// This eliminates the narrow window where status=RUNNING in the DB but
			// scan_status still reflects the previous (completed/failed) scan.
			$states = ScanGeneral::all_states();

			$this->scan_status->mark_started(
				count( $checks ),
				(string) $run_id,
				array_map(
					static function ( $check ): string {
						return $check->id();
					},
					$checks
				),
				// Freeze the option->enabled map so the overview lists this run's
				// checks, not whatever the settings say at poll time.
				array_map(
					static function ( array $state ): bool {
						return (bool) $state['enabled'];
					},
					$states
				),
				// And the stored intent beside it, which is what the scan type is
				// detected from: the effective map masks the locked options, so no
				// preset matches it on a site without a subscription.
				array_map(
					static function ( array $state ): bool {
						return (bool) $state['intent'];
					},
					$states
				)
			);
			$logger->info(
				'run_started',
				__( 'Scan started', 'durabl' ),
				array( 'total_checks' => count( $checks ) )
			);
		} elseif ( ScanRun::STATUS_RUNNING !== $run->status ) {
			return false;
		}

		$timer  = ScanTimer::from_options(
			$checkpoint['started_at'],
			(int) ( $performance['stage_max_exec_sec'] ?? 0 ),
			(int) ( $performance['max_duration_sec'] ?? 0 )
		);
		$engine = new ScanEngine( $checks, $this->scan_status, $run_id, $timer, $logger );

		try {
			$next = $engine->run_chunk(
				$checkpoint['index'],
				$checkpoint['state'],
				function ( array $findings, string $check_id ) use ( $run_id ): void {
					$this->persist_findings( $run_id, $findings, $check_id );
				}
			);
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Scan step failed unexpectedly.',
				array(
					'run_id'    => $run_id,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
					'at'        => $e->getFile() . ':' . $e->getLine(),
				)
			);
			$logger->error(
				'run_failed',
				__( 'The security scan ended because of an unexpected error', 'durabl' ),
				array(
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			$this->fail_run( $run_id, $e->getMessage() );
			return false;
		}

		// Keep the per-run log table bounded (trims oldest non-summary rows).
		$this->logs->delete_oldest_for_run( $run_id, self::MAX_LOGS_PER_RUN );

		$current_run = $this->runs->find( $run_id );
		if ( null === $current_run || ScanRun::STATUS_STOPPED === $current_run->status ) {
			$this->settle_stopped_step( $run_id, $current_run );
			return false;
		}

		if ( null === $next ) {
			$this->finalize_run( $run_id );
			return false;
		}

		// Total budget exhausted: the active check paused cleanly but there is
		// no time left to continue.  Mark the scan as timed-out rather than
		// scheduling another loopback that would immediately pause again.
		if ( $timer->total_exceeded() ) {
			$this->timeout_run( $run_id );
			return false;
		}

		// A finished step is progress, so the resume budget is restored: it bounds the watchdog's
		// re-dispatches in a row that bring none, not those over one check — a long check
		// interrupted now and then must not run out of them.
		$this->save_checkpoint( $run_id, $next['index'], $next['state'], $checkpoint['started_at'], $this->configured_resume_attempts(), time() );

		return true;
	}

	/**
	 * Stores a step's findings for the check that raised them, minus those an ignore rule
	 * already covers, and adds what was stored to the check's live totals.
	 *
	 * @param CheckFinding[] $findings
	 */
	private function persist_findings( int $run_id, array $findings, string $check_id ): void {
		if ( empty( $findings ) ) {
			return;
		}

		// Before the ignore filter, so an ignored row it refreshes carries it too.
		foreach ( $findings as $finding ) {
			$finding->with_check( $check_id );
		}

		$to_insert = $this->ignore_rules->filter_already_ignored( $findings );
		if ( empty( $to_insert ) ) {
			return;
		}

		$this->issues->insert_batch( $this->issue_rows( $run_id, $to_insert ) );

		// Count only what was actually stored (post ignore-filter), so the
		// per-check completion line and the live counter match the Issues
		// tab. No per-batch log line — that was noise in the user feed.
		$batch_max_severity = array_reduce(
			$to_insert,
			function ( $max, CheckFinding $f ) {
				return ScanStatus::higher_severity( $max, $f->severity );
			},
			null
		);
		$this->scan_status->add_findings( $check_id, count( $to_insert ), $batch_max_severity );
	}

	/**
	 * Ends a step whose run was stopped while the step ran. The step wrote its progress into
	 * the live status from the copy it read before the stop, so it may have put the stopped
	 * run back over the retained run's snapshot that {@see self::conclude_aborted_run()}
	 * restored. A run that gives way to the retained complete run therefore restores that
	 * snapshot again and recounts it from the stored rows (the copy predates the findings the
	 * stop carried over); whichever of the stop and this step writes last, the result is the
	 * same. A run that stays is recounted and shown as stopped, as before.
	 *
	 * The live status is written only while it still describes this run or the retained one:
	 * a run started since owns it ({@see self::hold_while_step_runs()} keeps one from starting,
	 * up to the step lock's window).
	 */
	private function settle_stopped_step( int $run_id, ?ScanRun $current_run ): void {
		$retained    = $this->runs->latest_complete( $run_id );
		$retained_id = null !== $retained ? (int) $retained->id : 0;
		$owners      = $retained_id > 0 ? array( $run_id, $retained_id ) : array( $run_id );
		$gives_way   = false;
		$described   = $this->scan_status->while_describing(
			$owners,
			function () use ( $retained_id, &$gives_way ): void {
				$gives_way = $retained_id > 0 && $this->scan_status->restore_retained( $retained_id, ScanStatus::STATUS_STOPPED );
			}
		);
		if ( ! $described ) {
			$gives_way = $retained_id > 0 && ScanStatus::holds_retained( $retained_id );
		}

		if ( $gives_way ) {
			if ( null !== $this->recount ) {
				$this->recount->recount_run( $retained_id );
			}
			if ( null === $current_run ) {
				// The stop already deleted the run; what this step wrote since belongs to nothing.
				$this->issues->delete_by_run_ids( array( $run_id ) );
				$this->logs->delete_by_run_ids( array( $run_id ) );
			}
			$this->cleanup_options( $run_id );
			return;
		}

		if ( null !== $current_run ) {
			// Re-count to include findings inserted during this chunk after
			// stop_scan() called close_run() with a stale count.
			$counts = $this->issues->count_by_severity( $run_id );
			$total  = array_sum( $counts );
			$this->runs->update(
				$run_id,
				array(
					'issue_count'    => $total,
					'count_critical' => $counts['critical'],
					'count_high'     => $counts['high'],
					'count_medium'   => $counts['medium'],
					'count_low'      => $counts['low'],
				)
			);
			$this->scan_status->while_describing(
				array( $run_id ),
				function () use ( $total, $run_id ): void {
					$this->scan_status->mark_stopped( $total, (string) $run_id );
				}
			);
		} else {
			$this->issues->delete_by_run_ids( array( $run_id ) );
			$this->logs->delete_by_run_ids( array( $run_id ) );
		}
		$this->cleanup_options( $run_id );
		$this->delete_old_finished_runs( $run_id );
	}

	/**
	 * WP-Cron continuation point used by low-resource scan mode.
	 *
	 * @param int $run_id
	 */
	public function handle_scheduled_step( int $run_id ): void {
		if ( $run_id <= 0 ) {
			return;
		}

		$token = (string) NetworkOptions::get( self::token_key( $run_id ), '' );
		if ( '' === $token ) {
			return;
		}

		$this->process_step( $run_id, $token );
	}

	/**
	 * WP-Cron watchdog: recovers a chain that stopped, in three cases —
	 *  - the very first loopback never reached admin-ajax.php and the run is stuck on `pending`;
	 *  - a step was handed out (loopback or cron event) and nobody claimed it;
	 *  - a step ended without handing out the next one, or crashed holding the step lock.
	 * It re-fires from the last saved checkpoint after self-healing the transport (below).
	 *
	 * What it never does is touch a step that is alive: a held lock younger than
	 * {@see self::step_lock_window()} is a running step, and a step handed out less than
	 * STEP_DISPATCH_GRACE_SECONDS ago (or a cron event not yet that overdue) has not had its chance.
	 *
	 * The time limit is the Scan timeout setting ({@see ScanTimer::total_seconds()}), from the run's
	 * start — the total deadline {@see self::run_step_locked()} enforces on a scan that keeps moving.
	 * A chain that stalled for good is closed here once that deadline passes, as timed out, so
	 * has_active_run() does not block scans and settings past the run's own budget.
	 *
	 * Re-dispatches are bounded by the resume budget, restored by every finished step, so it
	 * counts re-dispatches in a row that brought no progress. Once it is spent and the last one
	 * brought none within {@see self::step_lock_window()}, the run is failed as stalled.
	 *
	 * Transport self-heal: a stall usually means the dispatch never landed — the prime suspect is
	 * the cached loopback strategy being silently 403'd by an edge WAF/reverse proxy in front of the
	 * public domain (e.g. Really Simple SSL's auto_prepend firewall). So before re-firing we drop the
	 * cached strategy (when one is in use) so fire_step() re-detects — preferring a direct-to-webserver
	 * hit and falling back to WP-Cron (WAF-immune) when no loopback survives.
	 *
	 * @param int $run_id
	 */
	public function handle_watchdog( int $run_id ): void {
		$run = $this->runs->find( $run_id );
		if ( null === $run ) {
			return;
		}
		if ( ScanRun::STATUS_PENDING !== $run->status && ScanRun::STATUS_RUNNING !== $run->status ) {
			return;
		}

		$logger      = $this->logger_for( $run_id );
		$performance = ScanPerformance::get();
		$checkpoint  = $this->load_checkpoint( $run_id );
		$now         = time();

		// A live step runs its own deadlines; leave it (and its lock) alone.
		$lock_age = $this->step_lock_age( $run_id );
		if ( null !== $lock_age && $lock_age < $this->step_lock_window( $performance ) ) {
			$this->book_watchdog( $run_id );
			return;
		}

		$last_progress = max( $checkpoint['progress_at'], (int) strtotime( $run->created_at . ' UTC' ) );
		$last_handoff  = max( $last_progress, $checkpoint['dispatched_at'] );

		$scheduled_step = wp_next_scheduled( CronRegistry::SCAN_STEP, array( $run_id ) );
		if ( false !== $scheduled_step ) {
			// Queued, or due and waiting for WP-Cron to be triggered: give it the grace period
			// after its due time before declaring it lost.
			if ( $scheduled_step + self::STEP_DISPATCH_GRACE_SECONDS > $now ) {
				$this->book_watchdog( $run_id );
				return;
			}
			wp_clear_scheduled_hook( CronRegistry::SCAN_STEP, array( $run_id ) );
		} elseif ( null === $lock_age && $now - $last_handoff < self::STEP_DISPATCH_GRACE_SECONDS ) {
			// Just handed out (or just finished): the next driver has not had time to claim it.
			$this->book_watchdog( $run_id );
			return;
		}

		// Nothing runs and nothing waits: past the Scan timeout the run ends as the engine would
		// have ended it, timed out, rather than holding has_active_run() for longer.
		$age   = $now - (int) min( $checkpoint['started_at'], (float) strtotime( $run->created_at . ' UTC' ) );
		$limit = ScanTimer::total_seconds( (int) ( $performance['max_duration_sec'] ?? 0 ) );
		if ( $age > $limit ) {
			Logger::log_warning(
				'Scan watchdog: run did not finish within the time limit, marking timed out.',
				array(
					'run_id'       => $run_id,
					'age_sec'      => $age,
					'idle_sec'     => $now - $last_progress,
					'duration_sec' => $limit,
				)
			);
			$logger->error(
				'watchdog_timeout',
				__( 'Watchdog gave up: the scan stalled and did not finish within its time limit', 'durabl' ),
				array(
					'age_sec'      => $age,
					'duration_sec' => $limit,
				)
			);
			$this->timeout_run( $run_id );
			return;
		}

		$token = (string) NetworkOptions::get( self::token_key( $run_id ), '' );
		if ( '' === $token ) {
			Logger::log_error(
				'Scan watchdog: one-time token missing, marking run failed.',
				array( 'run_id' => $run_id )
			);
			$logger->error( 'watchdog_missing_token', __( 'Watchdog could not resume: scan token missing', 'durabl' ) );
			$this->fail_run( $run_id, 'Scan watchdog: missing token' );
			return;
		}

		if ( $checkpoint['resume_attempts_remaining'] <= 0 ) {
			// Resume budget exhausted: every re-dispatch in a row brought no progress. Once the
			// last one has had a live step's window and nothing moved, the chain is dead — close
			// it rather than holding has_active_run() until the Scan timeout. Progress (an open
			// scan page drives the scan) moves the hand-out time and keeps it open.
			if ( $now - $last_handoff >= $this->step_lock_window( $performance ) ) {
				Logger::log_warning(
					'Scan watchdog: run stalled and could not be resumed, marking failed.',
					array(
						'run_id'   => $run_id,
						'idle_sec' => $now - $last_progress,
					)
				);
				$logger->error(
					'watchdog_stalled',
					__( 'Watchdog gave up: the scan stalled and could not be resumed', 'durabl' ),
					array( 'idle_sec' => $now - $last_progress )
				);
				$this->fail_run( $run_id, 'Scan watchdog: stalled' );
				return;
			}

			// The last re-dispatch may still bring progress: check back later.
			// Diagnostic only (file log) — not surfaced in the user activity feed.
			Logger::log_warning(
				'Scan watchdog: resume budget exhausted, stopped re-firing.',
				array( 'run_id' => $run_id )
			);
			$this->book_watchdog( $run_id );
			return;
		}

		// Self-heal the transport: if a loopback strategy is currently in use, it is the prime
		// suspect for the stall, so drop it and let fire_step() re-detect a transport that actually
		// works (direct-to-webserver first, WP-Cron fallback last). Skip when already on the cron
		// fallback (get() === null) — the stall is elsewhere and re-detection won't help.
		$transport_reset = false;
		if ( null !== LoopbackDetector::get( ScanAdvanced::force_ipv4_start() ) ) {
			LoopbackDetector::invalidate();
			$transport_reset = true;
		}

		// Reaching here means nothing is running and nothing is waiting to run, so any step
		// lock still held (older than the live window) is from a crashed step — force-release
		// it so the re-dispatched step can claim it.
		$this->release_step( $run_id );

		$this->save_checkpoint(
			$run_id,
			$checkpoint['index'],
			$checkpoint['state'],
			$checkpoint['started_at'],
			$checkpoint['resume_attempts_remaining'] - 1
		);
		$logger->info(
			'watchdog_retry',
			$transport_reset
				? __( 'Watchdog reset the loopback transport and re-dispatched a stalled scan step', 'durabl' )
				: __( 'Watchdog re-dispatched a stalled scan step', 'durabl' ),
			array( 'check_index' => $checkpoint['index'] )
		);
		$this->fire_step( $run_id, $token );
		$this->book_watchdog( $run_id );
	}

	/**
	 * Keeps a new scan from starting while a step of the run being stopped still runs
	 * ({@see ScanLockGuard::stopped_step_running()}). The hold is written before the step lock
	 * is read and the step drops it after releasing that lock, so a step ending in between
	 * never leaves it behind; one that died with it lets go after the lock's live window.
	 */
	private function hold_while_step_runs( int $run_id ): void {
		$window = $this->step_lock_window( ScanPerformance::get() );
		$this->lock_guard->hold_for_stopped_step( $run_id, time() + $window );

		NetworkOptions::unprime( self::step_lock_key( $run_id ) );
		$lock_age = $this->step_lock_age( $run_id );
		if ( null === $lock_age || $lock_age >= $window ) {
			$this->lock_guard->release_stopped_step( $run_id );
		}
	}

	private function book_watchdog( int $run_id ): void {
		wp_schedule_single_event( time() + self::WATCHDOG_INTERVAL, CronRegistry::SCAN_WATCHDOG, array( $run_id ) );
	}

	/**
	 * Seconds the step lock has been held, or null when no step holds it. A lock written
	 * before the claim carried its time is read as live while the status heartbeat is fresh,
	 * and as crashed otherwise.
	 */
	private function step_lock_age( int $run_id ): ?int {
		$mark = (string) NetworkOptions::get( self::step_lock_key( $run_id ), '' );
		if ( '' === $mark ) {
			return null;
		}

		if ( 1 === preg_match( '/^(\d{9,})-/', $mark, $m ) ) {
			return max( 0, time() - (int) $m[1] );
		}

		return $this->scan_status->is_running() ? 0 : PHP_INT_MAX;
	}

	/**
	 * How long a held step lock may be before it counts as a crashed step: a step may legitimately
	 * run a couple of stage budgets (the timer pauses cooperatively, a slow file can overrun it).
	 *
	 * @param array<string, mixed> $performance Output of ScanPerformance::get().
	 */
	private function step_lock_window( array $performance ): int {
		return max( self::STEP_LOCK_MIN_SECONDS, 2 * (int) ( $performance['stage_max_exec_sec'] ?? 0 ) );
	}

	/**
	 * Live scan status for the UI (used for frontend polling). The raw
	 * scan_status option only reflects the heartbeat lock, which goes stale after
	 * STALE_LOCK_SECONDS while a pending/running ScanRun row can still linger in
	 * the DB. The settings-write and start guards lock on ScanLockGuard::is_in_progress(), so
	 * the payload exposes the same computed state via the same predicate
	 * (is_running + has_active_run) — otherwise the UI would show "idle" while
	 * writes are refused.
	 *
	 * @return array<string, mixed>
	 */
	public function get_status(): array {
		$status                  = $this->scan_status->get();
		$status['malware_files'] = $this->malware_progress->snapshot();

		$status['is_running'] = $this->scan_status->is_running();
		$status['is_locked']  = $status['is_running'] || $this->runs->has_active_run();
		// A stopped run's step still running: a start is refused until it ends, but nothing runs.
		$status['is_stopping'] = $this->lock_guard->stopped_step_running();
		// Scan root for the malware card's "Scan Path" footer (the install root).
		$status['scan_root'] = rtrim( ABSPATH, '/\\' );

		return $status;
	}

	/**
	 * Triggers the next scan step via loopback (if available) or WP-Cron fallback.
	 *
	 * On the first call the working loopback strategy is auto-detected and cached in
	 * wp_options.  If no loopback works, steps are driven by wp_schedule_single_event()
	 * and executed on the next WP-Cron tick — which the frontend polling (every 2 s)
	 * provides reliably without any extra configuration.
	 */
	private function fire_step( int $run_id, string $token ): void {
		$this->mark_dispatched( $run_id );

		$force_ipv4 = ScanAdvanced::force_ipv4_start();
		$loopback   = LoopbackDetector::get( $force_ipv4 );

		if ( null !== $loopback ) {
			$url = add_query_arg(
				array(
					'action' => DURABL_AJAX_RUN_CHECK,
					'run_id' => $run_id,
				),
				$loopback['url']
			);

			// Same bypass as LoopbackDetector::test() — the loopback URL may be a
			// private IP (127.x, 172.16-31.x) that WordPress blocks by default.
			$allow = static function () {
				return true;
			};
			add_filter( 'http_request_host_is_external', $allow );
			$force = LoopbackDetector::add_ipv4_curl_filter( $force_ipv4 );
			// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- intentional fire-and-forget
			wp_remote_get(
				$url,
				array(
					'timeout'   => 0.01,
					'blocking'  => false,
					'sslverify' => false,
					'cookies'   => array(),
					'headers'   => array_merge(
						$loopback['headers'],
						array( DURABL_SCAN_TOKEN_HEADER => $token ),
						LoopbackDetector::loopback_header( $url )
					),
				)
			);
			LoopbackDetector::remove_ipv4_curl_filter( $force );
			remove_filter( 'http_request_host_is_external', $allow );
			return;
		}

		// Loopback unavailable — schedule via WP-Cron.  The frontend polls
		// /scanner/status every 2 s, which triggers wp_cron() on each request
		// and executes the scheduled step without any additional configuration.
		wp_schedule_single_event( time(), CronRegistry::SCAN_STEP, array( $run_id ) );
	}

	/**
	 * Marks the run as complete, records final counts, cleans up options, and
	 * deletes old completed runs.
	 */
	private function finalize_run( int $run_id ): void {
		// Before close_run(): its completion listeners run synchronously and may be slow or throw.
		$this->history->record_completed_run( $run_id );
		$issues_count = $this->close_run( $run_id, ScanRun::STATUS_COMPLETE );
		$this->logger_for( $run_id )->summary(
			self::EVENT_RUN_COMPLETED,
			sprintf(
				/* translators: %d: total number of issues found */
				_n( 'Scan completed — %d issue found', 'Scan completed — %d issues found', $issues_count, 'durabl' ),
				$issues_count
			),
			array( 'issues' => $issues_count )
		);
		$this->delete_old_finished_runs( $run_id );
	}

	/**
	 * Marks the run as timed-out.  Called when the total scan budget is
	 * exhausted before all checks complete.  Any findings collected up to this
	 * point are already persisted; the run is closed with whatever counts exist.
	 */
	private function timeout_run( int $run_id ): void {
		$issues_count = $this->close_run(
			$run_id,
			ScanRun::STATUS_TIMED_OUT,
			__( 'Scan did not finish within the configured total time limit.', 'durabl' )
		);
		$this->logger_for( $run_id )->summary(
			'run_timed_out',
			sprintf(
				/* translators: %d: number of issues found before the scan timed out */
				__( 'Scan timed out — Issues found so far: %d', 'durabl' ),
				$issues_count
			),
			array( 'issues' => $issues_count )
		);
		$this->conclude_aborted_run( $run_id, ScanRun::STATUS_TIMED_OUT, null, $issues_count );
	}

	/**
	 * Keeps only the newest closed scan run, and the last complete run beside it unless
	 * the kept run is itself complete. Issues with status
	 * `ignored` / `ignored_until` survive the per-run cleanup (filtered
	 * inside `delete_by_run_ids`) so the skip-during-scan logic can match
	 * them by `ignore_hash` on future runs. The frontend lists them
	 * across all runs, so the dangling `scan_run_id` doesn't matter.
	 */
	private function delete_old_finished_runs( int $keep_id ): void {
		$old_ids = $this->runs->get_old_finished_ids( $keep_id );

		// Only a run that completes replaces the last complete one: stopping, a timeout or a
		// failure keeps it, whichever of those runs is the one being kept.
		$kept = $this->runs->find( $keep_id );
		if ( ! empty( $old_ids ) && ( null === $kept || ScanRun::STATUS_COMPLETE !== $kept->status ) ) {
			$spared = $this->runs->latest_complete( $keep_id );
			if ( null !== $spared ) {
				$old_ids = array_values( array_diff( $old_ids, array( $spared->id ) ) );
			}
		}

		if ( empty( $old_ids ) ) {
			return;
		}

		$this->issues->delete_by_run_ids( $old_ids );
		$this->logs->delete_by_run_ids( $old_ids );
		$this->runs->delete_by_ids( $old_ids );
	}

	/**
	 * Closes a run that ended in failure (a step exception, or the watchdog giving up).
	 * Closed like any other run, so it carries a finish time and its counts, and
	 * {@see ScanRunsRepository::latest_closed()} answers with the run the scan page shows
	 * ({@see ScanStatus} keeps its `run_id`). The completion hook fires with
	 * `failed`: the report and the incremental re-queue ignore that status, while the
	 * weak-password verdicts queued during the run are applied to it.
	 */
	private function fail_run( int $run_id, string $error ): void {
		if ( null === $this->runs->find( $run_id ) ) {
			$this->scan_status->mark_failed( $error );
			$this->cleanup_options( $run_id );
			return;
		}

		$issues_count = $this->close_run( $run_id, ScanRun::STATUS_FAILED, $error );
		$this->conclude_aborted_run( $run_id, ScanRun::STATUS_FAILED, $error, $issues_count );
	}

	/**
	 * What a run that did not complete leaves behind. A run that stopped, timed out or
	 * failed never takes the place of the last complete run: while one exists its results
	 * stay retained and shown, the live snapshot goes back to describing it (marked with how
	 * this run ended), the aborted run's open findings that run does not hold and the log rows
	 * saying how it ended are carried onto it ({@see self::keep_aborted_run()}), and the rest of
	 * the aborted run is dropped. With no complete run the aborted one is what the page
	 * shows, as before. A complete run with no snapshot to put back (kept from before the
	 * snapshot existed) stays in the database next to the aborted run, which is then the one
	 * shown.
	 */
	private function conclude_aborted_run( int $run_id, string $status, ?string $error, int $issues_count ): void {
		$retained = $this->runs->latest_complete( $run_id );
		if ( null !== $retained && $this->scan_status->restore_retained( (int) $retained->id, $this->status_for( $status ), $error ) ) {
			$this->keep_aborted_run( $run_id, (int) $retained->id );
			// Carried rows pile up over a series of aborted runs; only they are trimmed.
			$this->logs->delete_oldest_after_event( (int) $retained->id, self::EVENT_RUN_COMPLETED, self::MAX_CARRIED_LOGS );
			$this->delete_old_finished_runs( (int) $retained->id );
			return;
		}

		if ( ScanRun::STATUS_STOPPED === $status ) {
			$this->scan_status->mark_stopped( $issues_count, (string) $run_id );
		} elseif ( ScanRun::STATUS_TIMED_OUT === $status ) {
			$this->scan_status->mark_timed_out( $issues_count, (string) $run_id );
		} else {
			$this->scan_status->mark_failed( (string) $error );
		}
		$this->delete_old_finished_runs( $run_id );
	}

	/**
	 * What of an aborted run outlives it in the retained run: how it ended (its summary and
	 * error log rows, which the retained run's Activity Log then ends with) and the findings
	 * that run lacks. The completion report skips a run that gives way
	 * ({@see ScanNotificationDispatcher::on_scan_complete()}), so what was carried is reported
	 * here, by the rules of a finding added outside a scan.
	 */
	private function keep_aborted_run( int $run_id, int $retained_id ): void {
		$this->logs->move_levels( $run_id, $retained_id, array( ScanLog::LEVEL_SUMMARY, ScanLog::LEVEL_ERROR ), self::MAX_KEPT_ABORTED_LOGS );

		if ( null === $this->aborted_findings ) {
			return;
		}

		$carried = $this->aborted_findings->carry( $run_id, $retained_id );
		if ( 0 === $carried['count'] ) {
			return;
		}

		$this->logger_for( $retained_id )->summary(
			'findings_carried',
			sprintf(
				/* translators: %d: number of findings a scan that did not complete added to the last complete scan's results */
				_n( 'A later scan that did not complete added %d new finding to these results', 'A later scan that did not complete added %d new findings to these results', $carried['count'], 'durabl' ),
				$carried['count']
			),
			array( 'issues' => $carried['count'] )
		);
		if ( null !== $this->notifier ) {
			$this->notifier->on_out_of_scan_finding( $retained_id, $carried['severity'] );
		}
	}

	/**
	 * The live-status value for a run status that ended without completing.
	 */
	private function status_for( string $run_status ): string {
		if ( ScanRun::STATUS_STOPPED === $run_status ) {
			return ScanStatus::STATUS_STOPPED;
		}

		return ScanRun::STATUS_TIMED_OUT === $run_status ? ScanStatus::STATUS_TIMED_OUT : ScanStatus::STATUS_FAILED;
	}

	/**
	 * Persists final run counts and status, then cleans up options. Shared by every
	 * path that ends a run: finalize_run(), timeout_run(), stop_scan() and fail_run().
	 *
	 * Returns the run's issue count after the completion hook, whose listeners may add
	 * findings to the run (the weak-password verdicts queued while it ran).
	 */
	private function close_run( int $run_id, string $status, ?string $error = null ): int {
		$run = $this->runs->find( $run_id );
		if ( null === $run ) {
			return 0;
		}

		$now      = gmdate( 'Y-m-d H:i:s' );
		$duration = null !== $run->started_at
			? max( 0, time() - (int) strtotime( $run->started_at ) )
			: 0;
		$counts   = $this->issues->count_by_severity( $run_id );

		$fields = array(
			'status'         => $status,
			'finished_at'    => $now,
			'duration'       => $duration,
			'issue_count'    => array_sum( $counts ),
			'count_critical' => $counts['critical'],
			'count_high'     => $counts['high'],
			'count_medium'   => $counts['medium'],
			'count_low'      => $counts['low'],
		);
		if ( null !== $error ) {
			$fields['error'] = $error;
		}

		$this->runs->update( $run_id, $fields );
		$this->cleanup_options( $run_id );

		/**
		 * Fires once a scan run has been closed and its final results committed.
		 * The single integration point for scan-completion notifications —
		 * {@see \Durabl\Plugin\Scanner\Notifications\ScanNotificationDispatcher}
		 * subscribes and decides (by status and frequency) whether to send.
		 *
		 * @param int    $run_id The closed run's id.
		 * @param string $status One of the ScanRun::STATUS_* values.
		 */
		do_action( ScanNotificationDispatcher::SCAN_COMPLETE_HOOK, $run_id, $status ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		$closed = $this->runs->find( $run_id );

		return null !== $closed ? (int) $closed->issue_count : (int) $fields['issue_count'];
	}

	/**
	 * Raises the PHP memory limit to at least $perf['memory_mb'] MB.
	 * Only raises, never lowers: compares against the configured PHP limit
	 * (ini_get), not current usage. A value of 0 leaves the limit unchanged.
	 * PHP unlimited mode (memory_limit = -1) is left untouched.
	 *
	 * @param array{memory_mb?:int} $perf Output of ScanPerformance::get().
	 */
	private function apply_memory_limit( array $perf ): void {
		$memory_mb = (int) ( $perf['memory_mb'] ?? 0 );
		if ( $memory_mb <= 0 ) {
			return;
		}

		$target_bytes  = $memory_mb * 1024 * 1024;
		$current_limit = wp_convert_hr_to_bytes( (string) @ini_get( 'memory_limit' ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		// -1 = PHP unlimited — no cap to raise against.
		// >= target — already sufficient, nothing to do.
		if ( $current_limit < 0 || $current_limit >= $target_bytes ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed, WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
		@ini_set( 'memory_limit', $memory_mb . 'M' );
	}

	/**
	 * Queue the next scan chunk. Low-resource mode releases the PHP worker and
	 * lets WP-Cron resume later; normal mode keeps the existing loopback chain.
	 *
	 * @param array{low_resource?:bool,low_resource_delay_sec?:int} $perf Output of ScanPerformance::get().
	 */
	private function queue_next_step( int $run_id, string $token, array $perf ): void {
		if ( empty( $perf['low_resource'] ) ) {
			$this->fire_step( $run_id, $token );
			return;
		}

		if ( false !== wp_next_scheduled( CronRegistry::SCAN_STEP, array( $run_id ) ) ) {
			return;
		}

		$this->mark_dispatched( $run_id );
		$scheduled = wp_schedule_single_event( time() + self::LOW_RESOURCE_DELAY_SEC, CronRegistry::SCAN_STEP, array( $run_id ) );
		// wp_schedule_single_event() returns false both on genuine failure and when a
		// duplicate event already exists (WP 5.1+). Re-check after failure: if another
		// process won the race and the event now exists, don't also fire a loopback.
		if ( false === $scheduled && false === wp_next_scheduled( CronRegistry::SCAN_STEP, array( $run_id ) ) ) {
			$this->fire_step( $run_id, $token );
			return;
		}
	}

	/**
	 * Deletes the per-run token, checkpoint, step-lock and dispatch-time options and cancels the watchdog.
	 */
	private function cleanup_options( int $run_id ): void {
		NetworkOptions::delete( self::token_key( $run_id ) );
		NetworkOptions::delete( self::checkpoint_key( $run_id ) );
		NetworkOptions::delete( self::step_lock_key( $run_id ) );
		NetworkOptions::delete( self::dispatched_key( $run_id ) );
		wp_clear_scheduled_hook( CronRegistry::SCAN_WATCHDOG, array( $run_id ) );
		wp_clear_scheduled_hook( CronRegistry::SCAN_STEP, array( $run_id ) );
	}

	/**
	 * Rows for `scan_issues`. A finding offering Repair or Delete carries its file's
	 * hash, which those actions compare against before touching the file.
	 *
	 * @param CheckFinding[] $findings
	 * @return array<int, array<string, mixed>>
	 */
	private function issue_rows( int $run_id, array $findings ): array {
		return array_map(
			function ( CheckFinding $f ) use ( $run_id ) {
				return array(
					'scan_run_id'   => $run_id,
					'type'          => $f->type,
					'severity'      => $f->severity,
					'short_message' => $f->title,
					'long_message'  => $f->description,
					'context'       => $f->with_file_md5()->data,
					'rel_path_hash' => isset( $f->data['file'] ) ? md5( $f->data['file'] ) : '',
				);
			},
			$findings
		);
	}

	/**
	 * Per-run step claim shared by every driver (loopback, cron, browser advance) so a
	 * single checkpoint is never executed concurrently. It returns true only for the
	 * caller that created the row, false when a claim already exists.
	 *
	 * Goes through {@see NetworkOptions::claim()}, because the create alone is atomic only
	 * on single-site: `wp_sitemeta` has no unique index on `site_id + meta_key`.
	 *
	 * **The stored value settles it, not `claimed`** — past its lock timeout `claim()`
	 * falls back to an unserialised claim where both racers insert and both are told they
	 * created the row, which is right for a mint and wrong for a mutex. So each driver
	 * writes a value only it could have written and holds the lock only when the row
	 * answers with it.
	 *
	 * A crashed step can leak the claim; the watchdog force-releases it on a stall and
	 * {@see self::cleanup_options()} clears it when the run closes.
	 */
	private function try_claim_step( int $run_id ): bool {
		// The time prefix is how the watchdog tells a live step from a crashed one.
		$mark  = time() . '-' . wp_generate_password( 20, false );
		$claim = NetworkOptions::claim( self::step_lock_key( $run_id ), $mark, false );

		return $claim['claimed'] && (string) $claim['value'] === $mark;
	}

	private function release_step( int $run_id ): void {
		NetworkOptions::delete( self::step_lock_key( $run_id ) );
	}

	/**
	 * Persists the current scan position and (on the first call) the scan start
	 * time.  On subsequent calls, $started_at must be passed through unchanged
	 * from the value read by load_checkpoint() so the total-timeout deadline
	 * stays consistent across all loopback requests.
	 *
	 * `progress_at` (a step finished) is what the watchdog judges a stall by, with the time a
	 * step was handed out ({@see self::mark_dispatched()}); null keeps the stored value.
	 *
	 * @param array<mixed>|null $state
	 */
	private function save_checkpoint( int $run_id, int $index, ?array $state, float $started_at, ?int $resume_attempts_remaining = null, ?int $progress_at = null ): void {
		if ( null === $resume_attempts_remaining ) {
			$resume_attempts_remaining = $this->configured_resume_attempts();
		}
		if ( null === $progress_at ) {
			$progress_at = $this->load_checkpoint( $run_id )['progress_at'];
		}

		NetworkOptions::update(
			self::checkpoint_key( $run_id ),
			array(
				'index'                     => $index,
				'state'                     => $state,
				'started_at'                => $started_at,
				'resume_attempts_remaining' => ScanAdvanced::clamp_resume_attempts( $resume_attempts_remaining ),
				'progress_at'               => $progress_at,
			),
			false
		);
	}

	/**
	 * Records that a step is being handed to a driver now, so the watchdog gives it time to be
	 * claimed instead of reading the gap as a stall. Nothing to record once the run is closed.
	 *
	 * An option of its own, never a rewrite of the checkpoint: this runs after the step lock is
	 * released, so a read-modify-write of the checkpoint could put back the position another
	 * driver had just saved, and that chunk would run again with its findings stored twice.
	 */
	private function mark_dispatched( int $run_id ): void {
		if ( ! is_array( NetworkOptions::get( self::checkpoint_key( $run_id ), null ) ) ) {
			return;
		}

		NetworkOptions::update( self::dispatched_key( $run_id ), time(), false );
	}

	/**
	 * Loads the saved checkpoint for a run, defaulting to index 0 with no state.
	 * started_at defaults to now if somehow absent (defensive fallback only).
	 *
	 * `dispatched_at` is read from {@see self::mark_dispatched()}'s option; a checkpoint saved by
	 * an earlier build carries it inline, and the later of the two counts.
	 *
	 * @return array{index:int,state:array<mixed>|null,started_at:float,resume_attempts_remaining:int,progress_at:int,dispatched_at:int}
	 */
	private function load_checkpoint( int $run_id ): array {
		$stored     = NetworkOptions::get( self::checkpoint_key( $run_id ), null );
		$dispatched = (int) NetworkOptions::get( self::dispatched_key( $run_id ), 0 );
		if ( is_array( $stored ) && isset( $stored['index'] ) ) {
			return array(
				'index'                     => (int) $stored['index'],
				'state'                     => $stored['state'] ?? null,
				'started_at'                => isset( $stored['started_at'] ) ? (float) $stored['started_at'] : microtime( true ),
				'resume_attempts_remaining' => isset( $stored['resume_attempts_remaining'] )
					? ScanAdvanced::clamp_resume_attempts( (int) $stored['resume_attempts_remaining'] )
					: $this->configured_resume_attempts(),
				'progress_at'               => (int) ( $stored['progress_at'] ?? 0 ),
				'dispatched_at'             => max( $dispatched, (int) ( $stored['dispatched_at'] ?? 0 ) ),
			);
		}
		return array(
			'index'                     => 0,
			'state'                     => null,
			'started_at'                => microtime( true ),
			'resume_attempts_remaining' => $this->configured_resume_attempts(),
			'progress_at'               => 0,
			'dispatched_at'             => $dispatched,
		);
	}

	private function configured_resume_attempts(): int {
		return ScanAdvanced::max_resume_attempts();
	}

	private static function token_key( int $run_id ): string {
		return DURABL_PREFIX . 'scan_token_' . $run_id;
	}

	private static function checkpoint_key( int $run_id ): string {
		return DURABL_PREFIX . 'scan_checkpoint_' . $run_id;
	}

	private static function step_lock_key( int $run_id ): string {
		return DURABL_PREFIX . 'scan_step_lock_' . $run_id;
	}

	private static function dispatched_key( int $run_id ): string {
		return DURABL_PREFIX . 'scan_dispatched_' . $run_id;
	}
}
