<?php
namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Scanner\Settings\ScanNotify;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks live scan progress in one option so the polling endpoint and the async
 * scan worker (a separate PHP process) can share state.
 *
 * Network-scoped, like the run it reports on: the worker can be dispatched on any blog
 * while the poll is answered in the network admin, so per blog the two would read and
 * write different rows.
 */
class ScanStatus {

	const STATUS_IDLE      = 'idle';
	const STATUS_RUNNING   = 'running';
	const STATUS_COMPLETED = 'completed';
	const STATUS_FAILED    = 'failed';
	const STATUS_STOPPED   = 'stopped';
	const STATUS_TIMED_OUT = 'timed_out';

	const MALWARE_STATE_DISABLED  = 'disabled';
	const MALWARE_STATE_PREPARING = 'preparing';
	const MALWARE_STATE_RUNNING   = 'running';
	const MALWARE_STATE_COMPLETED = 'completed';
	const MALWARE_STATE_STOPPED   = 'stopped';
	const MALWARE_STATE_TIMED_OUT = 'timed_out';
	const MALWARE_STATE_FAILED    = 'failed';

	const MALWARE_PHASE_LOCAL  = 'local';
	const MALWARE_PHASE_REMOTE = 'remote';

	/** The update feeds `outdated_versions` reads, as named in `update_feeds_unanswered`. */
	const UPDATE_FEED_CORE    = 'core';
	const UPDATE_FEED_PLUGINS = 'plugins';
	const UPDATE_FEED_THEMES  = 'themes';

	const OPTION_KEY = DURABL_PREFIX . 'scan_status';

	/**
	 * The snapshot of the last complete run, kept while a newer run overwrites
	 * {@see self::OPTION_KEY}: what is put back when that run is stopped, times out or
	 * fails, so the page keeps describing the results that are still retained. Born
	 * network-scoped (outside `keys()` and the prime — only a run's start and end read it).
	 */
	const OPTION_RETAINED = DURABL_PREFIX . 'scan_status_retained';

	/**
	 * Network lock serialising the writes that move the snapshot onto a new run
	 * ({@see self::mark_pending()}, {@see self::mark_started()}) against
	 * {@see self::refresh_check_findings()}, the one writer outside the scan: its
	 * read-modify-write would otherwise save a closed run's snapshot over a run that
	 * started between its read and its write.
	 */
	const RUN_LOCK = 'scan_status_run';

	/** Seconds a run switch waits for a refresh in progress (milliseconds of work). */
	const RUN_LOCK_TIMEOUT_SECONDS = 5;

	/**
	 * Seconds a refresh waits for a run switch. It runs inside a password save, so it
	 * gives up quickly: a skipped refresh only leaves the totals until the next scan.
	 */
	const REFRESH_LOCK_TIMEOUT_SECONDS = 1;

	const STALE_LOCK_SECONDS               = 600;
	const PROGRESS_REPORT_INTERVAL_SECONDS = 1;
	const MALWARE_MAX_SAMPLES              = 120;

	/** @var int */
	private $pending_done_delta = 0;
	/** @var int|null */
	private $pending_total;
	/** @var int */
	private $last_progress_report_at = 0;

	/**
	 * The stored scan snapshot, or an empty array before the first scan.
	 *
	 * @return array<string, mixed>
	 */
	public function get(): array {
		$stored = NetworkOptions::get( self::OPTION_KEY, array() );
		return is_array( $stored ) ? $stored : array();
	}

	public function is_running(): bool {
		$data = $this->get();
		if ( ( $data['status'] ?? '' ) !== self::STATUS_RUNNING ) {
			return false;
		}

		// Treat stale locks (> 10 min with no update) as not running.
		$updated_at = $data['updated_at'] ?? 0;
		return ( time() - $updated_at ) < self::STALE_LOCK_SECONDS;
	}

	/**
	 * Starts a new live status and resets file-malware progress for the run.
	 *
	 * @param string[]            $enabled_check_ids Checks selected by CheckRegistry.
	 * @param array<string,bool>  $scan_options      Frozen option->enabled map for the run (the
	 *                                               effective values, which drive the run's stage
	 *                                               list). Empty preserves the existing snapshot, so
	 *                                               the engine's second mark_started on the first
	 *                                               chunk does not clobber what start_scan recorded.
	 * @param array<string,bool>  $scan_intent       Frozen option->stored-intent map for the run
	 *                                               (drives the run's displayed scan type, which
	 *                                               the gate-masked values cannot match on a site
	 *                                               without a subscription). Empty preserves the
	 *                                               existing snapshot, as for $scan_options.
	 */
	public function mark_started( int $total_checks, ?string $run_id = null, array $enabled_check_ids = array(), array $scan_options = array(), array $scan_intent = array() ): void {
		$this->switching_run(
			function () use ( $total_checks, $run_id, $enabled_check_ids, $scan_options, $scan_intent ) {
				$this->write_started( $total_checks, $run_id, $enabled_check_ids, $scan_options, $scan_intent );
			}
		);
	}

	/**
	 * The body of {@see self::mark_started()}, run under {@see self::RUN_LOCK}.
	 *
	 * @param string[]           $enabled_check_ids
	 * @param array<string,bool> $scan_options
	 * @param array<string,bool> $scan_intent
	 */
	private function write_started( int $total_checks, ?string $run_id, array $enabled_check_ids, array $scan_options, array $scan_intent ): void {
		$existing = $this->get();
		$this->reset_progress_buffer();
		$malware_enabled = in_array( ScanSettings::CHECK_FILE_CONTENT_MALWARE, $enabled_check_ids, true )
			|| in_array( ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS, $enabled_check_ids, true );
		$this->save(
			array(
				'status'                  => self::STATUS_RUNNING,
				'run_id'                  => $run_id,
				'started_at'              => time(),
				'completed_at'            => null,
				'total_checks'            => $total_checks,
				'current_index'           => 0,
				'current_label'           => '',
				'current_done'            => 0,
				'current_total'           => null,
				'issues_count'            => 0,
				'completed_check_ids'     => array(),
				'unverified_check_ids'    => array(),
				'hsts_judged'             => false,
				'update_feeds_unanswered' => array(),
				'check_findings'          => array(),
				'check_timings'           => array(),
				'malware_files'           => $this->new_malware_files_state( (int) $run_id, $malware_enabled ),
				'scan_options'            => ! empty( $scan_options )
					? $scan_options
					: ( is_array( $existing['scan_options'] ?? null ) ? $existing['scan_options'] : array() ),
				'scan_intent'             => ! empty( $scan_intent )
					? $scan_intent
					: ( is_array( $existing['scan_intent'] ?? null ) ? $existing['scan_intent'] : array() ),
			)
		);
	}

	/**
	 * Seeds a fresh live-status snapshot the instant a run is created, before its
	 * first chunk executes — so the polling payload exposes the new run_id and a
	 * fresh heartbeat right away. Status stays STATUS_IDLE (NOT running): is_running()
	 * only turns true once the first chunk reaches mark_started(); is_locked already
	 * covers the pending run through has_active_run().
	 *
	 * Without this seed scan_status keeps the *previous* run's run_id until the first
	 * chunk lands, so the browser-drive advance loop can't learn the pending run's id
	 * and can't kickstart a scan whose first loopback was blocked until the 300 s
	 * watchdog re-fires. Seeding lets the open tab take over within a few polls.
	 */
	public function mark_pending( int $run_id ): void {
		$this->switching_run(
			function () use ( $run_id ) {
				$this->write_pending( $run_id );
			}
		);
	}

	/** The body of {@see self::mark_pending()}, run under {@see self::RUN_LOCK}. */
	private function write_pending( int $run_id ): void {
		$this->reset_progress_buffer();
		$this->save(
			array(
				'status'                  => self::STATUS_IDLE,
				'run_id'                  => (string) $run_id,
				'started_at'              => null,
				'completed_at'            => null,
				'total_checks'            => 0,
				'current_index'           => 0,
				'current_label'           => '',
				'current_done'            => 0,
				'current_total'           => null,
				'issues_count'            => 0,
				'completed_check_ids'     => array(),
				'unverified_check_ids'    => array(),
				'hsts_judged'             => false,
				'update_feeds_unanswered' => array(),
				'check_findings'          => array(),
				'check_timings'           => array(),
				'malware_files'           => $this->new_malware_files_state( $run_id, false ),
				'scan_options'            => array(),
				'scan_intent'             => array(),
			)
		);
	}

	/**
	 * Creates the stable denominator after the index/hash preparation phases.
	 * Re-entry for an already initialized run is idempotent.
	 *
	 * @param array<string,mixed>|null $content_rulesets The local pass's rule sets ({@see ContentRulesets::to_array()}), frozen with the plan.
	 * @return array<string,mixed> Public malware-files snapshot.
	 */
	public function initialize_malware_plan( int $run_id, int $total_files, int $baseline_files, bool $local_planned, bool $remote_planned, ?array $content_rulesets = null ): array {
		$data    = $this->get();
		$malware = $this->stored_malware_files( $data );

		if (
			$run_id <= 0
			|| $run_id !== (int) $malware['run_id']
			|| self::MALWARE_STATE_PREPARING !== $malware['state']
		) {
			return $this->public_malware_snapshot( $malware );
		}

		$now                    = $this->timestamp();
		$total                  = max( 0, $total_files );
		$baseline               = max( 0, min( $baseline_files, $total ) );
		$malware['state']       = self::MALWARE_STATE_RUNNING;
		$malware['total_files'] = $total;
		// Unchanged files count as already scanned; the numerator starts at the
		// baseline and grows to the full universe, so a no-change rescan is 100%.
		$malware['baseline_files']    = $baseline;
		$malware['scanned_files']     = $baseline;
		$malware['started_at']        = $now;
		$malware['completed_at']      = null;
		$malware['updated_at']        = $now;
		$malware['samples']           = array();
		$malware['_planned_phases']   = array(
			self::MALWARE_PHASE_LOCAL  => $local_planned,
			self::MALWARE_PHASE_REMOTE => $remote_planned,
		);
		$malware['_completed_phases'] = array(
			self::MALWARE_PHASE_LOCAL  => false,
			self::MALWARE_PHASE_REMOTE => false,
		);
		$malware['_content_rulesets'] = $content_rulesets;
		$malware                      = $this->append_malware_sample( $malware, $baseline, $now );

		if ( ! $local_planned && ! $remote_planned ) {
			$malware = $this->complete_malware_files( $malware, self::MALWARE_STATE_COMPLETED, $now );
		}

		$data['malware_files'] = $malware;
		$this->save( $data );

		return $this->public_malware_snapshot( $malware );
	}

	/**
	 * Adds newly marked rows to the persisted numerator.
	 *
	 * @return array<string,mixed> Public malware-files snapshot.
	 */
	public function increment_malware_scanned( int $run_id, int $delta ): array {
		if ( $delta <= 0 ) {
			return $this->malware_files_snapshot();
		}

		$data    = $this->get();
		$malware = $this->stored_malware_files( $data );
		if ( $run_id !== (int) $malware['run_id'] || self::MALWARE_STATE_RUNNING !== $malware['state'] ) {
			return $this->public_malware_snapshot( $malware );
		}

		$now                      = $this->timestamp();
		$malware['scanned_files'] = max( 0, (int) $malware['scanned_files'] ) + $delta;
		$malware['updated_at']    = $now;
		$malware                  = $this->append_malware_sample( $malware, (int) $malware['scanned_files'], $now );
		$data['malware_files']    = $malware;
		$this->save( $data );

		return $this->public_malware_snapshot( $malware );
	}

	/**
	 * Raises the numerator to baseline + the DB-marker count after a crash
	 * window. `$processed_files` is the rows processed this run (the per-run
	 * marker count); the displayed numerator adds the pre-counted baseline.
	 *
	 * @return array<string,mixed> Public malware-files snapshot.
	 */
	public function reconcile_malware_scanned( int $run_id, int $processed_files ): array {
		$data    = $this->get();
		$malware = $this->stored_malware_files( $data );
		$current = max( 0, (int) $malware['scanned_files'] );
		$scanned = max( 0, (int) $malware['baseline_files'] ) + max( 0, $processed_files );

		if (
			$run_id !== (int) $malware['run_id']
			|| self::MALWARE_STATE_RUNNING !== $malware['state']
			|| $scanned <= $current
		) {
			return $this->public_malware_snapshot( $malware );
		}

		$now                      = $this->timestamp();
		$malware['scanned_files'] = $scanned;
		$malware['updated_at']    = $now;
		$malware                  = $this->append_malware_sample( $malware, (int) $malware['scanned_files'], $now );
		$data['malware_files']    = $malware;
		$this->save( $data );

		return $this->public_malware_snapshot( $malware );
	}

	/**
	 * Returns a DB-reconciled snapshot without writing the shared status option.
	 *
	 * Scanner status is polled from a separate request while the worker updates
	 * the same option. A read-side save would race those worker updates, so the
	 * REST path overlays the authoritative per-run marker count in memory only.
	 * Terminal snapshots are included because a stop/failure may happen after a
	 * marker UPDATE but before the worker persisted its throttled counter.
	 *
	 * @return array<string,mixed> Public malware-files snapshot.
	 */
	public function preview_malware_reconciliation( int $run_id, int $processed_files ): array {
		$malware = $this->stored_malware_files( $this->get() );
		$current = max( 0, (int) $malware['scanned_files'] );
		$scanned = max( 0, (int) $malware['baseline_files'] ) + max( 0, $processed_files );

		if (
			$run_id <= 0
			|| $run_id !== (int) $malware['run_id']
			|| in_array( $malware['state'], array( self::MALWARE_STATE_DISABLED, self::MALWARE_STATE_PREPARING ), true )
			|| $scanned <= $current
		) {
			return $this->public_malware_snapshot( $malware );
		}

		$total                    = max( 0, (int) $malware['total_files'] );
		$malware['scanned_files'] = $total > 0 ? min( $scanned, $total ) : 0;
		$sample_at                = self::MALWARE_STATE_RUNNING === $malware['state']
			? $this->timestamp()
			: max( 0, (int) ( $malware['completed_at'] ?? $malware['updated_at'] ?? $this->timestamp() ) );
		$malware['updated_at']    = $sample_at;
		$malware['samples']       = $this->append_malware_sample(
			$malware,
			(int) $malware['scanned_files'],
			$sample_at
		)['samples'];

		return $this->public_malware_snapshot( $malware );
	}

	/**
	 * Marks one malware engine phase complete and freezes the chart after the
	 * last planned phase finishes.
	 *
	 * @return array<string,mixed> Public malware-files snapshot.
	 */
	public function mark_malware_phase_completed( int $run_id, string $phase ): array {
		$data    = $this->get();
		$malware = $this->stored_malware_files( $data );
		$planned = is_array( $malware['_planned_phases'] ?? null ) ? $malware['_planned_phases'] : array();
		$done    = is_array( $malware['_completed_phases'] ?? null ) ? $malware['_completed_phases'] : array();

		if (
			$run_id !== (int) $malware['run_id']
			|| self::MALWARE_STATE_RUNNING !== $malware['state']
			|| ! in_array( $phase, array( self::MALWARE_PHASE_LOCAL, self::MALWARE_PHASE_REMOTE ), true )
		) {
			return $this->public_malware_snapshot( $malware );
		}

		$done[ $phase ]                   = true;
		$malware['_completed_phases']     = $done;
		$malware['updated_at']            = $this->timestamp();
		$all_planned_phases_are_completed = ( ! empty( $done[ self::MALWARE_PHASE_LOCAL ] ) || empty( $planned[ self::MALWARE_PHASE_LOCAL ] ) )
			&& ( ! empty( $done[ self::MALWARE_PHASE_REMOTE ] ) || empty( $planned[ self::MALWARE_PHASE_REMOTE ] ) );

		if ( $all_planned_phases_are_completed ) {
			$malware = $this->complete_malware_files( $malware, self::MALWARE_STATE_COMPLETED, $this->timestamp() );
		}

		$data['malware_files'] = $malware;
		$this->save( $data );

		return $this->public_malware_snapshot( $malware );
	}

	/**
	 * Returns the additive REST payload without private phase bookkeeping.
	 *
	 * @return array<string,mixed>
	 */
	public function malware_files_snapshot(): array {
		return $this->public_malware_snapshot( $this->stored_malware_files( $this->get() ) );
	}

	/**
	 * Returns whether a malware phase belongs to the persisted run plan.
	 *
	 * Runtime consent/credentials can change between resumable HTTP steps. Checks
	 * use this stored decision after initialization so their ownership cannot
	 * diverge from the already frozen denominator. Null means no compatible plan
	 * exists (legacy/direct-call fallback should consult the live policy).
	 */
	public function malware_phase_planned( int $run_id, string $phase ): ?bool {
		if ( ! in_array( $phase, array( self::MALWARE_PHASE_LOCAL, self::MALWARE_PHASE_REMOTE ), true ) ) {
			return null;
		}

		$malware = $this->stored_malware_files( $this->get() );
		$planned = is_array( $malware['_planned_phases'] ?? null ) ? $malware['_planned_phases'] : array();
		if ( $run_id <= 0 || $run_id !== (int) $malware['run_id'] || ! array_key_exists( $phase, $planned ) ) {
			return null;
		}

		return (bool) $planned[ $phase ];
	}

	/**
	 * Returns the local content pass's rule sets frozen with the run's plan, or null
	 * when no compatible plan holds any (the live rule sets apply then).
	 *
	 * @return array<string,mixed>|null
	 */
	public function malware_content_rulesets( int $run_id ): ?array {
		$malware = $this->stored_malware_files( $this->get() );
		if ( $run_id <= 0 || $run_id !== (int) $malware['run_id'] || ! is_array( $malware['_content_rulesets'] ?? null ) ) {
			return null;
		}

		return $malware['_content_rulesets'];
	}

	public function mark_check_started( int $index, string $check_id, string $label ): void {
		// Reset the within-check progress counter so the new stage starts from zero;
		// report_progress() accumulates onto it as the check works through its items.
		$this->reset_progress_buffer();

		$existing = $this->get()['check_timings'] ?? null;
		$timings  = is_array( $existing ) ? $existing : array();
		$timing   = $timings[ $check_id ] ?? null;

		// A watchdog retry can re-enter a check with its original null state.
		// Preserve the first wall-clock timestamp so the interval spans every chunk.
		if ( ! self::is_valid_timing( $timing ) ) {
			$timings[ $check_id ] = array(
				'started_at'  => $this->now(),
				'finished_at' => null,
				'elapsed_sec' => null,
			);
		}

		$this->patch(
			array(
				'current_index'    => $index,
				'current_check_id' => $check_id,
				'current_label'    => $label,
				'current_done'     => 0,
				'current_total'    => null,
				'check_timings'    => $timings,
			)
		);
	}

	/**
	 * Accumulates within-check progress for the active check so the polling UI can
	 * show a live item counter for long-running stages instead of a frozen line.
	 *
	 * @param int      $done_delta Items processed since the last report (added to the
	 *                             running tally that mark_check_started() reset to 0).
	 * @param int|null $total      Expected grand total for the active check when cheaply
	 *                             known; null leaves it unset (UI shows a bare counter).
	 * @param bool     $force      Persist immediately, used on pause/completion paths so
	 *                             buffered progress is not lost before the next check reset.
	 */
	public function report_progress( int $done_delta, ?int $total = null, bool $force = false ): void {
		if (
			$done_delta <= 0
			&& null === $total
			&& ( ! $force || ( 0 === $this->pending_done_delta && null === $this->pending_total ) )
		) {
			return;
		}

		$this->pending_done_delta += max( 0, $done_delta );
		if ( null !== $total ) {
			$this->pending_total = max( 0, $total );
		}

		$now = time();
		if (
			! $force
			&& 0 !== $this->last_progress_report_at
			&& ( $now - $this->last_progress_report_at ) < self::PROGRESS_REPORT_INTERVAL_SECONDS
		) {
			return;
		}

		$data = $this->apply_progress_buffer( $this->get() );
		$this->save( $data );
	}

	/**
	 * Records that a check produced a step result. Tracks only stage completion
	 * (drives the progress dots). Finding counts are recorded separately by
	 * add_findings() from the persist path, so they reflect what was actually
	 * stored (after the already-ignored filter) rather than the raw findings the
	 * check produced.
	 */
	public function mark_check_done( string $check_id ): void {
		$data      = $this->get();
		$completed = is_array( $data['completed_check_ids'] ?? null ) ? $data['completed_check_ids'] : array();
		if ( ! in_array( $check_id, $completed, true ) ) {
			$completed[] = $check_id;
		}
		$data['completed_check_ids'] = $completed;

		$timings = is_array( $data['check_timings'] ?? null ) ? $data['check_timings'] : array();
		$timing  = $timings[ $check_id ] ?? null;
		if ( self::is_valid_timing( $timing ) && null === $timing['finished_at'] ) {
			$finished_at           = $this->now();
			$timing['finished_at'] = $finished_at;
			$timing['elapsed_sec'] = max( 0.0, $finished_at - (float) $timing['started_at'] );
			$timings[ $check_id ]  = $timing;
		}
		$data['check_timings'] = $timings;

		$this->save( $data );
	}

	/**
	 * Record that a check of this run finished a step without looking, so its absence
	 * of findings is no verdict. Kept beside `completed_check_ids`, which the stage
	 * cards read and which stay unchanged.
	 */
	public function mark_check_unverified( string $check_id ): void {
		$data       = $this->get();
		$unverified = is_array( $data['unverified_check_ids'] ?? null ) ? $data['unverified_check_ids'] : array();
		if ( in_array( $check_id, $unverified, true ) ) {
			return;
		}
		$unverified[]                 = $check_id;
		$data['unverified_check_ids'] = $unverified;
		$this->save( $data );
	}

	/**
	 * Record that this run read the home page over HTTPS, so the absence of an HSTS
	 * finding is a verdict. A loopback answered over plain HTTP judges nothing.
	 */
	public function mark_hsts_judged(): void {
		$data = $this->get();
		if ( ! empty( $data['hsts_judged'] ) ) {
			return;
		}
		$data['hsts_judged'] = true;
		$this->save( $data );
	}

	/**
	 * Record the update feeds WordPress.org did not answer in this run, so only the
	 * update tasks reading those feeds lose their verdict.
	 *
	 * @param string[] $feeds {@see self::UPDATE_FEED_CORE} and its siblings
	 */
	public function mark_update_feeds_unanswered( array $feeds ): void {
		$data                            = $this->get();
		$data['update_feeds_unanswered'] = array_values( array_unique( array_map( 'strval', $feeds ) ) );
		$this->save( $data );
	}

	/**
	 * Accumulates findings actually persisted for a check (after the already-ignored
	 * filter). Each entry in `check_findings` is an object: `{count, max_severity}`.
	 * Called from the persist callback so counts and severity reflect stored rows only.
	 */
	public function add_findings( string $check_id, int $count, ?string $batch_max_severity = null ): void {
		if ( $count <= 0 ) {
			return;
		}
		$data                 = $this->get();
		$data['issues_count'] = (int) ( $data['issues_count'] ?? 0 ) + $count;
		$findings             = is_array( $data['check_findings'] ?? null ) ? $data['check_findings'] : array();
		$entry                = is_array( $findings[ $check_id ] ?? null )
			? $findings[ $check_id ]
			: array(
				'count'        => 0,
				'max_severity' => null,
			);
		$entry['count']      += $count;
		if ( null !== $batch_max_severity ) {
			$entry['max_severity'] = self::higher_severity( $entry['max_severity'], $batch_max_severity );
		}
		$findings[ $check_id ]  = $entry;
		$data['check_findings'] = $findings;
		$this->save( $data );
	}

	/**
	 * Re-derives one check's totals (`check_findings[ $check_id ]`) and `issues_count`
	 * from the run's stored rows after they changed outside a scan — a finding recorded
	 * or resolved as a password was set — so the stage cards and the Dashboard agree
	 * with the issue list. Applied only while this snapshot still describes `$run_id`:
	 * once a newer run has started, the snapshot is that run's and is left alone.
	 *
	 * The check and the write happen under {@see self::RUN_LOCK}, reading the stored
	 * value rather than this request's cached copy, so a run that starts meanwhile is
	 * either seen (and left alone) or waits for the write. A lock that cannot be had
	 * skips the refresh: the totals stay as they were until the next scan.
	 *
	 * @param array<string,int> $check_counts Severity → count for the check's rows, every status.
	 * @return bool Whether the snapshot described the run and was updated.
	 */
	public function refresh_check_findings( int $run_id, string $check_id, array $check_counts, int $issues_count ): bool {
		if ( $run_id <= 0 ) {
			return false;
		}

		$applied = NamedLock::with_network(
			self::RUN_LOCK,
			self::REFRESH_LOCK_TIMEOUT_SECONDS,
			function () use ( $run_id, $check_id, $check_counts, $issues_count ): bool {
				return $this->write_check_findings( $run_id, $check_id, $check_counts, $issues_count );
			}
		);

		return true === $applied;
	}

	/**
	 * {@see self::refresh_check_findings()} for several checks at once: one lock, one write,
	 * and the totals counted under that lock. Finding actions arrive in parallel (a component's
	 * "Don't show again" ignores each finding in its own request), so counts read before the
	 * lock could be saved after a newer request's: the last to take the lock counts last and
	 * sees every committed change. It waits as long as a run switch does — an admin's
	 * request, not a password save — and `$count` is not called for a run the snapshot no
	 * longer describes.
	 *
	 * @param callable(): array{0: array<string, array<string,int>>, 1: int} $count Check id → severity → count, and the run's issue count.
	 * @return bool Whether the snapshot (live, or the kept copy of the retained run) described the run and was counted.
	 */
	public function refresh_checks( int $run_id, callable $count ): bool {
		if ( $run_id <= 0 ) {
			return false;
		}

		$applied = NamedLock::with_network(
			self::RUN_LOCK,
			self::RUN_LOCK_TIMEOUT_SECONDS,
			function () use ( $run_id, $count ): bool {
				$this->forget_cached();
				$data = $this->get();
				$live = (string) ( $data['run_id'] ?? '' ) === (string) $run_id;
				if ( ! $live ) {
					$data = self::retained( $run_id );
					if ( null === $data ) {
						return false;
					}
				}

				list( $by_check, $issues_count ) = $count();
				foreach ( $by_check as $check_id => $check_counts ) {
					$data = $this->with_check_findings( $data, (string) $check_id, $check_counts, $issues_count );
				}

				if ( $live ) {
					$this->save( $data );
				} else {
					NetworkOptions::update( self::OPTION_RETAINED, $data, false );
				}

				return true;
			}
		);

		return true === $applied;
	}

	/**
	 * The body of {@see self::refresh_check_findings()}, run under {@see self::RUN_LOCK}.
	 *
	 * @param array<string,int> $check_counts
	 */
	private function write_check_findings( int $run_id, string $check_id, array $check_counts, int $issues_count ): bool {
		$this->forget_cached();
		$data = $this->get();
		if ( (string) ( $data['run_id'] ?? '' ) !== (string) $run_id ) {
			// A newer run owns the live snapshot; the kept copy of this run is what changes.
			$kept = self::retained( $run_id );
			if ( null === $kept ) {
				return false;
			}
			NetworkOptions::update( self::OPTION_RETAINED, $this->with_check_findings( $kept, $check_id, $check_counts, $issues_count ), false );

			return true;
		}

		$this->save( $this->with_check_findings( $data, $check_id, $check_counts, $issues_count ) );

		return true;
	}

	/**
	 * A snapshot with one check's findings and the run total replaced.
	 *
	 * @param array<string, mixed> $data
	 * @param array<string,int>    $check_counts
	 * @return array<string, mixed>
	 */
	private function with_check_findings( array $data, string $check_id, array $check_counts, int $issues_count ): array {
		$max = null;
		foreach ( $check_counts as $severity => $count ) {
			if ( (int) $count > 0 ) {
				$max = self::higher_severity( $max, (string) $severity );
			}
		}

		$findings               = is_array( $data['check_findings'] ?? null ) ? $data['check_findings'] : array();
		$findings[ $check_id ]  = array(
			'count'        => (int) array_sum( $check_counts ),
			'max_severity' => $max,
		);
		$data['check_findings'] = $findings;
		$data['issues_count']   = $issues_count;

		return $data;
	}

	/**
	 * Returns the more severe of two severity strings (critical > high > medium > low).
	 */
	public static function higher_severity( ?string $current, string $candidate ): string {
		$rank = ScanNotify::SEVERITY_RANK;
		if ( null === $current || ( $rank[ $candidate ] ?? -1 ) > ( $rank[ $current ] ?? -1 ) ) {
			return $candidate;
		}
		return $current;
	}

	/**
	 * Cumulative number of findings persisted by a single check across all its
	 * resume steps. Used to annotate the check's completion log line.
	 */
	public function findings_for_check( string $check_id ): int {
		$data     = $this->get();
		$findings = is_array( $data['check_findings'] ?? null ) ? $data['check_findings'] : array();
		$entry    = $findings[ $check_id ] ?? null;
		return (int) ( is_array( $entry ) ? ( $entry['count'] ?? 0 ) : $entry );
	}

	/**
	 * Cumulative items processed by the active check so far (files indexed, rows
	 * scanned, …), accumulated by report_progress() and reset at each check start.
	 * Long checks read it to log an accurate, cumulative coverage line on completion.
	 */
	public function current_done(): int {
		return max( 0, (int) ( $this->get()['current_done'] ?? 0 ) ) + $this->pending_done_delta;
	}

	public function mark_completed(): void {
		$this->patch(
			array(
				'status'        => self::STATUS_COMPLETED,
				'current_label' => '',
				'completed_at'  => time(),
			),
			true,
			self::MALWARE_STATE_COMPLETED
		);
	}

	public function mark_failed( string $error ): void {
		$this->patch(
			array(
				'status'        => self::STATUS_FAILED,
				'current_label' => '',
				'completed_at'  => time(),
				'error'         => $error,
			),
			true,
			self::MALWARE_STATE_FAILED
		);
	}

	/**
	 * Keeps the snapshot of the retained complete run before a new run replaces it.
	 * The live snapshot is copied while it still describes `$run_id`; a copy of that run
	 * already held stays (a run that was aborted put it back), and any other is dropped.
	 *
	 * @param int|null $run_id The newest complete run, null when there is none.
	 */
	public function retain( ?int $run_id ): void {
		if ( null !== $run_id ) {
			$data = $this->get();
			if ( (string) ( $data['run_id'] ?? '' ) === (string) $run_id ) {
				NetworkOptions::update( self::OPTION_RETAINED, $data, false );
				return;
			}
			if ( null !== self::retained( $run_id ) ) {
				return;
			}
		}

		NetworkOptions::delete( self::OPTION_RETAINED );
	}

	/**
	 * Puts the retained run's snapshot back as the live one after a run ended without
	 * completing, marked with how that run ended. False when no copy of `$run_id` exists.
	 */
	public function restore_retained( int $run_id, string $status, ?string $error = null ): bool {
		$data = self::retained( $run_id );
		if ( null === $data ) {
			return false;
		}

		$this->reset_progress_buffer();
		$this->save(
			array_merge(
				$data,
				array(
					'status'        => $status,
					'current_label' => '',
					'completed_at'  => time(),
					'error'         => $error,
				)
			)
		);

		return true;
	}

	/**
	 * Runs `$write` under {@see self::RUN_LOCK} while the live snapshot, read past this
	 * request's cached copy, describes one of `$run_ids`. For a step of a stopped run: once a
	 * newer run owns the snapshot, nothing that step would write belongs there. A lock that
	 * cannot be had still checks, unserialised, as {@see self::switching_run()} still writes.
	 *
	 * @param int[]            $run_ids
	 * @param callable(): void $write
	 * @return bool Whether the snapshot described one of the runs and `$write` ran.
	 */
	public function while_describing( array $run_ids, callable $write ): bool {
		$owners = array_map( 'strval', $run_ids );
		$guard  = function () use ( $owners, $write ): bool {
			$this->forget_cached();
			if ( ! in_array( (string) ( $this->get()['run_id'] ?? '' ), $owners, true ) ) {
				return false;
			}
			$write();

			return true;
		};

		$applied = NamedLock::with_network( self::RUN_LOCK, self::RUN_LOCK_TIMEOUT_SECONDS, $guard );
		if ( null === $applied ) {
			$applied = $guard();
		}

		return true === $applied;
	}

	/**
	 * Whether a kept copy of `$run_id` exists — what {@see self::restore_retained()} needs, so
	 * whether a run ending without completing gives way to that run.
	 */
	public static function holds_retained( int $run_id ): bool {
		return null !== self::retained( $run_id );
	}

	/**
	 * The kept copy, when it describes `$run_id`.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function retained( int $run_id ): ?array {
		$stored = NetworkOptions::get( self::OPTION_RETAINED, null );
		if ( is_array( $stored ) && (string) ( $stored['run_id'] ?? '' ) === (string) $run_id ) {
			return $stored;
		}

		return null;
	}

	public function mark_stopped( ?int $issues_count = null, ?string $run_id = null ): void {
		$fields = array(
			'status'        => self::STATUS_STOPPED,
			'current_label' => '',
			'completed_at'  => time(),
			'error'         => null,
		);

		if ( null !== $run_id ) {
			$fields['run_id'] = $run_id;
		}
		if ( null !== $issues_count ) {
			$fields['issues_count'] = $issues_count;
		}

		$this->patch( $fields, true, self::MALWARE_STATE_STOPPED );
	}

	public function mark_timed_out( ?int $issues_count = null, ?string $run_id = null ): void {
		$fields = array(
			'status'        => self::STATUS_TIMED_OUT,
			'current_label' => '',
			'completed_at'  => time(),
			'error'         => null,
		);

		if ( null !== $run_id ) {
			$fields['run_id'] = $run_id;
		}
		if ( null !== $issues_count ) {
			$fields['issues_count'] = $issues_count;
		}

		$this->patch( $fields, true, self::MALWARE_STATE_TIMED_OUT );
	}

	/**
	 * Wall-clock now in Unix seconds with microsecond precision.
	 *
	 * Kept as a method so timing lifecycle tests can use a deterministic clock.
	 */
	protected function now(): float {
		return microtime( true );
	}

	/**
	 * Merges fields into the stored snapshot.
	 *
	 * @param array<string, mixed> $fields
	 */
	private function patch( array $fields, bool $flush_progress = false, ?string $malware_terminal_state = null ): void {
		$data = $this->get();
		if ( $flush_progress ) {
			$data = $this->apply_progress_buffer( $data );
		}
		if ( null !== $malware_terminal_state && isset( $data['malware_files'] ) ) {
			$malware = $this->stored_malware_files( $data );
			if ( ! in_array( $malware['state'], array( self::MALWARE_STATE_DISABLED, self::MALWARE_STATE_COMPLETED ), true ) ) {
				$data['malware_files'] = $this->complete_malware_files( $malware, $malware_terminal_state, $this->timestamp() );
			}
		}
		$this->save( array_merge( $data, $fields ) );
	}

	/**
	 * Initial file-malware state written at the start of every run.
	 *
	 * @return array<string,mixed>
	 */
	private function new_malware_files_state( int $run_id, bool $enabled ): array {
		return array(
			'run_id'         => max( 0, $run_id ),
			'state'          => $enabled ? self::MALWARE_STATE_PREPARING : self::MALWARE_STATE_DISABLED,
			'total_files'    => 0,
			'scanned_files'  => 0,
			// Already-scanned files (unchanged since the last content scan) the
			// plan pre-counts; the numerator is always baseline + rows processed
			// this run. Tracker-only — stripped from the public snapshot.
			'baseline_files' => 0,
			'started_at'     => null,
			'completed_at'   => null,
			'updated_at'     => $this->timestamp(),
			'samples'        => array(),
		);
	}

	/**
	 * Returns normalized stored state while retaining private phase fields.
	 *
	 * @param array<string,mixed> $status Full scan status.
	 * @return array<string,mixed>
	 */
	private function stored_malware_files( array $status ): array {
		$stored = is_array( $status['malware_files'] ?? null ) ? $status['malware_files'] : array();
		$state  = (string) ( $stored['state'] ?? self::MALWARE_STATE_DISABLED );
		if ( ! in_array( $state, self::malware_states(), true ) ) {
			$state = self::MALWARE_STATE_DISABLED;
		}

		return array_merge(
			$this->new_malware_files_state( (int) ( $stored['run_id'] ?? 0 ), false ),
			$stored,
			array(
				'state'          => $state,
				'total_files'    => max( 0, (int) ( $stored['total_files'] ?? 0 ) ),
				'scanned_files'  => max( 0, (int) ( $stored['scanned_files'] ?? 0 ) ),
				'baseline_files' => max( 0, (int) ( $stored['baseline_files'] ?? 0 ) ),
				'samples'        => is_array( $stored['samples'] ?? null ) ? $stored['samples'] : array(),
			)
		);
	}

	/**
	 * Removes tracker-only phase flags from the public payload.
	 *
	 * @param array<string,mixed> $malware
	 * @return array<string,mixed>
	 */
	private function public_malware_snapshot( array $malware ): array {
		unset( $malware['_planned_phases'], $malware['_completed_phases'], $malware['_content_rulesets'], $malware['baseline_files'] );
		return $malware;
	}

	/**
	 * Appends/coalesces a monotonic cumulative sample and bounds option growth.
	 *
	 * @param array<string,mixed> $malware
	 * @return array<string,mixed>
	 */
	private function append_malware_sample( array $malware, int $scanned, int $at ): array {
		$samples = is_array( $malware['samples'] ?? null ) ? $malware['samples'] : array();
		$last    = end( $samples );
		$floor   = is_array( $last ) ? max( 0, (int) ( $last['scanned'] ?? 0 ) ) : 0;
		$total   = max( 0, (int) ( $malware['total_files'] ?? 0 ) );
		$value   = max( $floor, max( 0, $scanned ) );
		$value   = $total > 0 ? min( $value, $total ) : 0;
		$sample  = array(
			'at'      => max( 0, $at ),
			'scanned' => $value,
		);

		if ( is_array( $last ) && (int) ( $last['at'] ?? -1 ) === $sample['at'] ) {
			end( $samples );
			$samples[ key( $samples ) ] = $sample;
			reset( $samples );
		} else {
			$samples[] = $sample;
		}

		if ( count( $samples ) > self::MALWARE_MAX_SAMPLES ) {
			$first    = reset( $samples );
			$last     = end( $samples );
			$interior = array_slice( $samples, 1, -1 );
			$interior = array_values(
				array_filter(
					$interior,
					static function ( array $sample, int $index ): bool {
						return 0 === $index % 2;
					},
					ARRAY_FILTER_USE_BOTH
				)
			);
			$samples  = array_merge( array( $first ), $interior, array( $last ) );
		}

		$malware['samples'] = $samples;
		return $malware;
	}

	/**
	 * Freezes a non-disabled malware snapshot and guarantees its final sample.
	 *
	 * @param array<string,mixed> $malware
	 * @return array<string,mixed>
	 */
	private function complete_malware_files( array $malware, string $state, int $at ): array {
		$malware['state']        = $state;
		$malware['completed_at'] = max( 0, $at );
		$malware['updated_at']   = max( 0, $at );
		return $this->append_malware_sample( $malware, (int) $malware['scanned_files'], $at );
	}

	/**
	 * Returns every supported file-malware state.
	 *
	 * @return string[]
	 */
	private static function malware_states(): array {
		return array(
			self::MALWARE_STATE_DISABLED,
			self::MALWARE_STATE_PREPARING,
			self::MALWARE_STATE_RUNNING,
			self::MALWARE_STATE_COMPLETED,
			self::MALWARE_STATE_STOPPED,
			self::MALWARE_STATE_TIMED_OUT,
			self::MALWARE_STATE_FAILED,
		);
	}

	private function timestamp(): int {
		return max( 0, (int) floor( $this->now() ) );
	}

	/**
	 * Run a write that moves the snapshot onto a new run under {@see self::RUN_LOCK}.
	 * Starting a scan outranks the race the lock closes, so a lock that cannot be had
	 * — held past the timeout, or a server without advisory locks — writes anyway.
	 *
	 * @param callable(): void $write
	 */
	private function switching_run( callable $write ): void {
		$written = NamedLock::with_network(
			self::RUN_LOCK,
			self::RUN_LOCK_TIMEOUT_SECONDS,
			static function () use ( $write ): bool {
				$write();

				return true;
			}
		);

		if ( null === $written ) {
			$write();
		}
	}

	/**
	 * Drop this request's cached copy of the snapshot, so a read made after waiting
	 * for {@see self::RUN_LOCK} sees what the other side committed: the network
	 * cache on multisite, the option's own `options` entry on a single site (it is
	 * not autoloaded, so it is not in `alloptions`).
	 */
	private function forget_cached(): void {
		NetworkOptions::unprime( self::OPTION_KEY );
		wp_cache_delete( self::OPTION_KEY, 'options' );
	}

	/**
	 * Stores the snapshot, stamped with the time of the write.
	 *
	 * @param array<string, mixed> $data
	 */
	private function save( array $data ): void {
		$data['updated_at'] = time();
		NetworkOptions::update( self::OPTION_KEY, $data, false );
	}

	/**
	 * Whether a stored timing has the complete shape written by this class.
	 *
	 * @param mixed $timing Candidate timing entry.
	 */
	private static function is_valid_timing( $timing ): bool {
		return is_array( $timing )
			&& isset( $timing['started_at'] )
			&& ( is_int( $timing['started_at'] ) || is_float( $timing['started_at'] ) )
			&& array_key_exists( 'finished_at', $timing )
			&& array_key_exists( 'elapsed_sec', $timing )
			&& (
				( null === $timing['finished_at'] && null === $timing['elapsed_sec'] )
				|| (
					( is_int( $timing['finished_at'] ) || is_float( $timing['finished_at'] ) )
					&& ( is_int( $timing['elapsed_sec'] ) || is_float( $timing['elapsed_sec'] ) )
				)
			);
	}

	private function reset_progress_buffer(): void {
		$this->pending_done_delta      = 0;
		$this->pending_total           = null;
		$this->last_progress_report_at = 0;
	}

	/**
	 * Adds this request's buffered progress to a snapshot.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function apply_progress_buffer( array $data ): array {
		if ( 0 === $this->pending_done_delta && null === $this->pending_total ) {
			return $data;
		}

		$data['current_done'] = max( 0, (int) ( $data['current_done'] ?? 0 ) ) + $this->pending_done_delta;
		if ( null !== $this->pending_total ) {
			$data['current_total'] = $this->pending_total;
		}

		$this->pending_done_delta      = 0;
		$this->pending_total           = null;
		$this->last_progress_report_at = time();

		return $data;
	}
}
