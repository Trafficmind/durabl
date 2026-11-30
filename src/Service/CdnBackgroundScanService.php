<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\CdnFilesRepository;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;

defined( 'ABSPATH' ) || exit;

// The enumerate phase streams paths to plugin-private storage and the hash
// phase reads them back. WP_Filesystem is not bootstrapped in cron.
// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * Resumable background coordinator for CDN filesystem inventory. Owns scan state,
 * checkpoints, scheduling, watchdog recovery and the temporary list's lifecycle;
 * traversal and row construction stay in {@see CdnFileInventoryService}.
 *
 * Two phases, each resuming where its step's wall-clock budget ran out:
 *   - ENUMERATE — walk the tree (no hashing) and stream every static file path to a
 *     plugin-private list file, resuming by path cursor;
 *   - HASH — read the list back, build the rows and upsert them stamped with the run
 *     token, resuming by byte offset;
 *   - RECONCILE — retire the rows not stamped with the token, a bounded batch at a time
 *     ({@see CdnFilesRepository::mark_missing_batch()}), until none is left. Run only
 *     after a complete walk, so a permission blip never prunes live files.
 *
 * The steps follow {@see SteppedJob}: one at a time under the network lock
 * {@see self::LOCK}, sent over the loopback with WP-Cron as the fallback, the attempt
 * counted before the work, and a run abandoned only when no step has advanced it for
 * {@see SteppedJob::STALL_SECONDS} or {@see SteppedJob::MAX_FAILED_STEPS} steps in a row
 * failed — never for being long. A slow scan of a large library that keeps moving runs
 * to the end. The supervisors that re-send a lost step are the open tab's status poll
 * ({@see self::supervise()}), the watchdog event and the auto-sync tick.
 */
class CdnBackgroundScanService extends SteppedJob {

	public const SCAN_STATE_IDLE     = 'idle';
	public const SCAN_STATE_RUNNING  = 'running';
	public const SCAN_STATE_COMPLETE = 'complete';
	/** Drained, but a dir could not be read — deletions were not reconciled. */
	public const SCAN_STATE_PARTIAL = 'completed_with_errors';
	public const SCAN_STATE_ERROR   = 'error';

	/**
	 * Fires after a complete or partial scan is finalised and its changeset is ready.
	 */
	public const SCAN_COMPLETE_HOOK = DURABL_PREFIX . 'cdn_scan_complete';

	/**
	 * Fires after a failed scan is finalised so listeners can unwind pending work.
	 */
	public const SCAN_FAILED_HOOK = DURABL_PREFIX . 'cdn_scan_failed';

	private const SCAN_PHASE_ENUM      = 'enumerate';
	private const SCAN_PHASE_HASH      = 'hash';
	private const SCAN_PHASE_RECONCILE = 'reconcile';
	private const SCAN_PHASE_DONE      = 'done';

	/**
	 * Resume checkpoint `{phase, token, cursor, incomplete}`. Autoload off — read only
	 * while a scan is running, never on an ordinary request.
	 *
	 * **Network-scoped**, like the run it describes. There is one scan for the whole
	 * network — it walks the shared tree *and* every blog's uploads, and only the network
	 * admin starts it — so a per-blog checkpoint would have each blog resuming a private
	 * copy of the same run over the same shared table. Public because
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()} has to list it.
	 */
	public const OPTION_SCAN_CHECKPOINT = DURABL_PREFIX . 'cdn_scan_checkpoint';

	/**
	 * Live scan progress for the UI — a **site** transient for the same reason: one run,
	 * one progress payload, whichever blog's admin is looking at it.
	 */
	private const TRANSIENT_SCAN_STATUS = DURABL_PREFIX . 'cdn_scan_status';

	/** How long a settled scan's status stays on screen. */
	private const SCAN_STATUS_TTL = HOUR_IN_SECONDS;

	/**
	 * How long a running scan's status lives without a write. Past
	 * {@see SteppedJob::STALL_SECONDS}, so the status cannot expire under a run that is
	 * only waiting for its next step: a step that finds no running status ends the run.
	 */
	private const RUNNING_STATUS_TTL = DAY_IN_SECONDS;

	/** Network lock serialising the start of a scan and every step. */
	private const LOCK = 'cdn_scan';

	/**
	 * Paths whose stored size/mtime are resolved in one query during the hash phase.
	 *
	 * A read-ahead window, not a work unit: files are still processed — and the step
	 * budget still checked — one at a time, and rows flush on
	 * {@see CdnFileInventoryService::BATCH_SIZE}. Small enough that a step ending
	 * mid-chunk has not read far past what it persisted.
	 */
	private const HASH_CHUNK_SIZE = 100;

	/** Watchdog re-check cadence. */
	private const WATCHDOG_INTERVAL = 60;

	/** @var CdnFilesRepository */
	private $repository;
	/** @var CdnFileInventoryService */
	private $inventory;

	public function __construct(
		CdnFilesRepository $repository,
		CdnFileInventoryService $inventory
	) {
		$this->repository = $repository;
		$this->inventory  = $inventory;
	}

	/**
	 * Arm a background scan. Idempotent while one is already running.
	 *
	 * @return array<string,mixed>
	 */
	public function start_scan(): array {
		$started = $this->locked(
			function (): bool {
				NetworkOptions::unprime( self::OPTION_SCAN_CHECKPOINT );
				if ( null !== $this->state() && self::SCAN_STATE_RUNNING === $this->scan_status()['state'] ) {
					return false;
				}

				$this->start();

				return true;
			},
			self::STEP_LOCK_WAIT_SECONDS
		);

		// `null` is a step holding the lock past a supervisor's brief hold — a scan is running.
		if ( true === $started ) {
			static::dispatch_step();
		}

		return $this->scan_status();
	}

	/**
	 * Current scan progress, or an idle payload when none has run.
	 *
	 * @return array<string,mixed>
	 */
	public function scan_status(): array {
		$status = get_site_transient( self::TRANSIENT_SCAN_STATUS );
		return is_array( $status ) ? $status : $this->fresh_scan_status( self::SCAN_STATE_IDLE );
	}

	/**
	 * Run one saved enumerate or hash phase step.
	 */
	public function run_scan_step(): void {
		$this->step();
	}

	/**
	 * Watchdog tick: supervise the run and re-arm itself while one is in progress.
	 */
	public function handle_watchdog(): void {
		$this->supervise();

		if ( null !== $this->state() ) {
			$this->schedule_watchdog();
		}
	}

	/**
	 * Keep a scan in progress moving: abandon one nothing has advanced for
	 * {@see SteppedJob::STALL_SECONDS} and send again a step that was lost
	 * ({@see SteppedJob::keep_running()}). Cheap when idle — one option read.
	 *
	 * Called from the open tab's status poll, the watchdog event and the auto-sync tick,
	 * so a run survives a site whose WP-Cron never fires as well as a loopback that
	 * stopped answering.
	 */
	public function supervise(): void {
		NetworkOptions::unprime( self::OPTION_SCAN_CHECKPOINT );
		if ( null === $this->state() ) {
			return;
		}

		$this->stamp_legacy_state();
		$this->expire_stalled_locked();

		NetworkOptions::unprime( self::OPTION_SCAN_CHECKPOINT );
		if ( null !== $this->state() ) {
			$this->keep_running();
		}
	}

	/** Test seam: the wall-clock budget of one step, in seconds. */
	public function use_step_budget( float $seconds ): void {
		$this->budget_override = $seconds;
	}

	protected static function lock_name(): string {
		return self::LOCK;
	}

	protected static function state_option(): string {
		return self::OPTION_SCAN_CHECKPOINT;
	}

	protected static function step_hook(): string {
		return CronRegistry::CDN_SCAN_STEP;
	}

	protected static function step_action(): string {
		return DURABL_AJAX_CDN_SCAN_STEP;
	}

	protected static function log_tag(): string {
		return 'cdn_scan';
	}

	protected function state(): ?array {
		return $this->load_scan_checkpoint();
	}

	/**
	 * One enumerate or hash step. A checkpoint whose status no longer reads as running
	 * (an object cache evicted it, or it was cleared by hand) fails the run rather than
	 * carrying on unseen: the failure is what unwinds a push armed off it.
	 *
	 * @param array<string,mixed> $state
	 */
	protected function advance( array $state ): bool {
		if ( self::SCAN_STATE_RUNNING !== $this->scan_status()['state'] ) {
			$this->fail_scan( 'CDN scan status was lost while its checkpoint remained.' );

			return false;
		}

		/** @var array{phase:string,token:string,cursor:int|string,incomplete:bool,list_bytes?:int<0,max>} $state */
		if ( self::SCAN_PHASE_RECONCILE === $state['phase'] ) {
			return $this->step_reconcile( $state );
		}
		if ( self::SCAN_PHASE_HASH === $state['phase'] ) {
			return $this->step_hash( $state );
		}

		return $this->step_enumerate( $state );
	}

	/**
	 * A scan that cannot go on is failed like any other: the status shows it, the list is
	 * removed and {@see self::SCAN_FAILED_HOOK} unwinds the push armed off it.
	 *
	 * @param array<string,mixed> $state
	 */
	protected function abandon( array $state, string $reason ): void {
		if ( self::ABANDON_STALLED === $reason ) {
			$this->fail_scan(
				'CDN scan made no progress for ' . self::STALL_SECONDS . ' seconds.',
				__( 'The scan timed out and was stopped. Please try again.', 'durabl' )
			);
			return;
		}

		$this->fail_scan( 'CDN scan step failed ' . self::MAX_FAILED_STEPS . ' times in a row.' );
	}

	/** Record a fresh run. Called under the lock. */
	private function start(): void {
		$this->cleanup_scan_lists();

		$this->save_progress(
			array(
				'phase'      => self::SCAN_PHASE_ENUM,
				'token'      => CdnFileInventoryService::new_token(),
				'cursor'     => '',
				'incomplete' => false,
				'list_bytes' => 0,
			)
		);
		$this->write_scan_status( $this->fresh_scan_status( self::SCAN_STATE_RUNNING ) );
		$this->schedule_watchdog();
	}

	/**
	 * Append deterministic inventory paths until the step budget is exhausted.
	 *
	 * The walk resumes after the cursor without re-walking what lies before it, and the
	 * deadline is asked inside the walk after every handled entry
	 * ({@see CdnFileInventoryService::walk()}), so a subtree with nothing to upload still
	 * ends the step on time.
	 *
	 * The list is cut back to the length the checkpoint recorded before anything is
	 * appended: a step PHP ended mid-write left lines no checkpoint covers, and the retry
	 * walks them again.
	 *
	 * @param array{phase:string,token:string,cursor:int|string,incomplete:bool,list_bytes?:int<0,max>} $checkpoint
	 * @return bool Whether the run needs another step.
	 */
	private function step_enumerate( array $checkpoint ): bool {
		$list = $this->scan_list_path( $checkpoint['token'] );
		$fh   = fopen( $list, 'c' );
		if ( false === $fh ) {
			$this->fail_scan( 'Cannot open the scan list file.', self::storage_failure() );
			return false;
		}
		if ( isset( $checkpoint['list_bytes'] ) ) {
			ftruncate( $fh, $checkpoint['list_bytes'] );
		}
		fseek( $fh, 0, SEEK_END );

		$deadline   = $this->deadline();
		$incomplete = $checkpoint['incomplete'];
		$stopped_at = null;
		$emitted    = 0;
		$paths      = $this->inventory->walk(
			$incomplete,
			(string) $checkpoint['cursor'],
			static function () use ( $deadline ): bool {
				return microtime( true ) >= $deadline;
			},
			$stopped_at
		);

		foreach ( $paths as $abs ) {
			$line    = $abs . "\n";
			$written = fwrite( $fh, $line );
			if ( false === $written || $written < strlen( $line ) ) {
				fclose( $fh );
				$this->fail_scan( 'Could not write the scan list file (out of disk space?).', self::storage_failure() );
				return false;
			}
			++$emitted;
		}
		fflush( $fh );
		$bytes = ftell( $fh );
		fclose( $fh );

		$this->bump_scan( self::SCAN_PHASE_ENUM, $emitted, 0 );
		$this->save_progress(
			null !== $stopped_at
				? array(
					'phase'      => self::SCAN_PHASE_ENUM,
					'token'      => $checkpoint['token'],
					'cursor'     => $stopped_at,
					'incomplete' => $incomplete,
					'list_bytes' => false !== $bytes ? max( 0, $bytes ) : 0,
				)
				: array(
					'phase'      => self::SCAN_PHASE_HASH,
					'token'      => $checkpoint['token'],
					'cursor'     => 0,
					'incomplete' => $incomplete,
				)
		);

		return true;
	}

	/**
	 * Hash and persist enumerated files until the step budget is exhausted.
	 *
	 * @param array{phase:string,token:string,cursor:int|string,incomplete:bool,list_bytes?:int<0,max>} $checkpoint
	 * @return bool Whether the run needs another step.
	 */
	private function step_hash( array $checkpoint ): bool {
		$list = $this->scan_list_path( $checkpoint['token'] );
		$fh   = fopen( $list, 'r' );
		if ( false === $fh ) {
			$this->fail_scan( 'The scan list file is missing.', self::storage_failure() );
			return false;
		}

		$start = (int) $checkpoint['cursor'];
		if ( $start > 0 ) {
			fseek( $fh, $start );
		}

		$deadline  = $this->deadline();
		$buffer    = array();
		$hashed    = 0;
		$consumed  = 0;
		$eof       = false;
		$exhausted = false;

		// Read a chunk at a time so the changed-file check is answered for the whole chunk
		// in one query ({@see CdnFileInventoryService::known_stats()}), but processed one
		// file at a time — hashing a file can cost seconds, so the budget is checked per
		// file. `$consumed` counts the bytes of the lines actually processed; the cursor
		// cannot be `ftell()`, since the read runs ahead of the processing.
		while ( ! $exhausted ) {
			// Each entry keeps its line's byte length beside the path: that length is what
			// advances the cursor, so it has to survive the read.
			$chunk = array();
			$read  = 0;
			while ( $read < self::HASH_CHUNK_SIZE ) {
				$line = fgets( $fh );
				if ( false === $line ) {
					$eof = true;
					break;
				}

				$chunk[] = array(
					'bytes' => strlen( $line ),
					'abs'   => trim( $line ),
				);
				++$read;
			}

			if ( empty( $chunk ) ) {
				break;
			}

			$known    = $this->inventory->known_stats(
				array_values(
					array_filter(
						array_column( $chunk, 'abs' ),
						static function ( $abs ) {
							return '' !== $abs;
						}
					)
				)
			);
			$buffered = count( $buffer );

			foreach ( $chunk as $entry ) {
				$consumed += $entry['bytes'];

				if ( '' !== $entry['abs'] ) {
					$row = $this->inventory->build_row( $entry['abs'], $known[ $entry['abs'] ] ?? null );
					if ( null !== $row ) {
						$buffer[] = $row;
						++$buffered;
					}
					++$hashed;
				}

				if ( $buffered >= CdnFileInventoryService::BATCH_SIZE ) {
					$this->repository->upsert_batch( $checkpoint['token'], $buffer );
					$buffer   = array();
					$buffered = 0;
				}

				if ( microtime( true ) >= $deadline ) {
					$exhausted = true;
					break;
				}
			}

			if ( $eof ) {
				break;
			}
		}

		fclose( $fh );

		if ( ! empty( $buffer ) ) {
			$this->repository->upsert_batch( $checkpoint['token'], $buffer );
		}
		$this->bump_scan( self::SCAN_PHASE_HASH, 0, $hashed );

		// EOF counts only once every line read has been processed: a step that ran out of
		// budget mid-chunk read past what it persisted, and finishing there would
		// reconcile deletions against a token the tail never got.
		$eof = $eof && ! $exhausted;

		if ( $eof ) {
			$this->delete_scan_list( $checkpoint['token'] );
			if ( $checkpoint['incomplete'] ) {
				$this->finish_scan( true );
				return false;
			}

			$this->bump_scan( self::SCAN_PHASE_RECONCILE, 0, 0 );
			$this->save_progress(
				array(
					'phase'      => self::SCAN_PHASE_RECONCILE,
					'token'      => $checkpoint['token'],
					'cursor'     => 0,
					'incomplete' => false,
				)
			);
			return true;
		}

		$this->save_progress(
			array(
				'phase'      => self::SCAN_PHASE_HASH,
				'token'      => $checkpoint['token'],
				'cursor'     => $start + $consumed,
				'incomplete' => $checkpoint['incomplete'],
			)
		);

		return true;
	}

	/**
	 * Retire the rows a complete walk did not stamp, a batch at a time until the step
	 * budget is spent or nothing missing is left; then settle the scan.
	 *
	 * The cursor counts the rows retired so far, for the progress line only: a batch is
	 * complete on its own and the next one finds whatever is still unstamped, so a step
	 * PHP kills between two batches resumes without a position to restore.
	 *
	 * @param array{phase:string,token:string,cursor:int|string,incomplete:bool,list_bytes?:int<0,max>} $checkpoint
	 * @return bool Whether the run needs another step.
	 */
	private function step_reconcile( array $checkpoint ): bool {
		$deadline = $this->deadline();
		$retired  = (int) $checkpoint['cursor'];

		do {
			$touched  = $this->repository->mark_missing_batch( $checkpoint['token'], CdnFilesRepository::RECONCILE_BATCH_SIZE );
			$retired += $touched;
		} while ( $touched > 0 && microtime( true ) < $deadline );

		if ( 0 === $touched ) {
			$this->finish_scan( false );
			return false;
		}

		$this->bump_scan( self::SCAN_PHASE_RECONCILE, 0, 0 );
		$this->save_progress(
			array(
				'phase'      => self::SCAN_PHASE_RECONCILE,
				'token'      => $checkpoint['token'],
				'cursor'     => $retired,
				'incomplete' => false,
			)
		);

		return true;
	}

	/**
	 * Settle the status once nothing is left to do. Deletions were reconciled by the
	 * RECONCILE phase, which a partial walk skips.
	 */
	private function finish_scan( bool $incomplete ): void {
		$status               = $this->scan_status();
		$status['state']      = $incomplete ? self::SCAN_STATE_PARTIAL : self::SCAN_STATE_COMPLETE;
		$status['phase']      = self::SCAN_PHASE_DONE;
		$status['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->write_scan_status( $status );
		$this->clear_scan_checkpoint();
		$this->clear_watchdog();

		do_action( self::SCAN_COMPLETE_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * Abort the run: log the technical detail, show the operator a curated line. Same
	 * split as {@see CdnSyncService::fail()} — `$detail` is developer-facing and only ever
	 * reaches the log, `$message` is always one of this class's translated strings.
	 */
	private function fail_scan( string $detail, string $message = '' ): void {
		$checkpoint           = $this->load_scan_checkpoint();
		$status               = $this->scan_status();
		$status['state']      = self::SCAN_STATE_ERROR;
		$status['message']    = '' !== $message ? $message : self::generic_failure();
		$status['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->write_scan_status( $status );
		$this->clear_scan_checkpoint();
		if ( null !== $checkpoint ) {
			$this->delete_scan_list( $checkpoint['token'] );
		}
		$this->clear_watchdog();
		Logger::log_warning( 'Durabl CDN scan failed.', array( 'error' => $detail ) );

		do_action( self::SCAN_FAILED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * The only message shown for a failure the run cannot describe in the
	 * operator's terms. A method rather than a constant because `__()` cannot
	 * run at constant-definition time.
	 */
	private static function generic_failure(): string {
		return __( 'The scan could not be completed. Please try again.', 'durabl' );
	}

	/**
	 * Shown when the scan cannot use its temporary file list — the one failure
	 * class the operator can actually act on, phrased without naming the plugin's
	 * private storage path.
	 */
	private static function storage_failure(): string {
		return __( 'The scan could not use its temporary file. Check the file permissions and free disk space on the server.', 'durabl' );
	}

	private function bump_scan( string $phase, int $found, int $hashed ): void {
		$status               = $this->scan_status();
		$status['phase']      = $phase;
		$status['found']     += $found;
		$status['hashed']    += $hashed;
		$status['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->write_scan_status( $status );
	}

	/**
	 * Persist the live status transient.
	 *
	 * @param array<string,mixed> $status
	 * @return array<string,mixed>
	 */
	private function write_scan_status( array $status ): array {
		$ttl = self::SCAN_STATE_RUNNING === $status['state'] ? self::RUNNING_STATUS_TTL : self::SCAN_STATUS_TTL;
		set_site_transient( self::TRANSIENT_SCAN_STATUS, $status, $ttl );
		return $status;
	}

	/**
	 * Build a zeroed status payload for the requested state.
	 *
	 * @return array<string,mixed>
	 */
	private function fresh_scan_status( string $state, string $message = '' ): array {
		$now = gmdate( 'Y-m-d H:i:s' );
		return array(
			'state'      => $state,
			'phase'      => self::SCAN_STATE_RUNNING === $state ? self::SCAN_PHASE_ENUM : self::SCAN_PHASE_DONE,
			'found'      => 0,
			'hashed'     => 0,
			'message'    => $message,
			'started_at' => $now,
			'updated_at' => $now,
		);
	}

	private function schedule_watchdog(): void {
		wp_clear_scheduled_hook( CronRegistry::CDN_SCAN_WATCHDOG );
		wp_schedule_single_event( time() + self::WATCHDOG_INTERVAL, CronRegistry::CDN_SCAN_WATCHDOG );
	}

	private function clear_watchdog(): void {
		wp_clear_scheduled_hook( CronRegistry::CDN_SCAN_WATCHDOG );
	}

	/**
	 * Persist the resume checkpoint of a step that moved the run: stamped as progress,
	 * its failure counter and dispatch stamp reset ({@see SteppedJob::advance()}).
	 * Autoload off.
	 *
	 * @param array{phase:string,token:string,cursor:int|string,incomplete:bool,list_bytes?:int<0,max>} $checkpoint
	 */
	private function save_progress( array $checkpoint ): void {
		$checkpoint['progressed_at'] = time();
		$checkpoint['failures']      = 0;
		NetworkOptions::update( self::OPTION_SCAN_CHECKPOINT, $checkpoint, false );
	}

	/**
	 * Load and normalise the saved resume checkpoint.
	 *
	 * A checkpoint written before `progressed_at` existed reads as progress made now, so
	 * an upgrade mid-run resumes it instead of abandoning it; the first supervisor stores
	 * that stamp ({@see SteppedJob::stamp_legacy_state()}) so the clocks start.
	 *
	 * @return array{phase:string,token:string,cursor:int|string,incomplete:bool,progressed_at:int,failures:int,dispatched_at?:int,list_bytes?:int<0,max>}|null
	 */
	private function load_scan_checkpoint(): ?array {
		$checkpoint = NetworkOptions::get( self::OPTION_SCAN_CHECKPOINT, null );
		if ( ! is_array( $checkpoint ) || ! isset( $checkpoint['phase'], $checkpoint['token'], $checkpoint['cursor'] ) ) {
			return null;
		}

		$state = array(
			'phase'         => (string) $checkpoint['phase'],
			'token'         => (string) $checkpoint['token'],
			'cursor'        => is_int( $checkpoint['cursor'] ) ? $checkpoint['cursor'] : (string) $checkpoint['cursor'],
			'incomplete'    => ! empty( $checkpoint['incomplete'] ),
			'progressed_at' => isset( $checkpoint['progressed_at'] ) ? (int) $checkpoint['progressed_at'] : time(),
			'failures'      => (int) ( $checkpoint['failures'] ?? 0 ),
		);
		if ( isset( $checkpoint['dispatched_at'] ) ) {
			$state['dispatched_at'] = (int) $checkpoint['dispatched_at'];
		}
		if ( isset( $checkpoint['list_bytes'] ) ) {
			$state['list_bytes'] = max( 0, (int) $checkpoint['list_bytes'] );
		}

		return $state;
	}

	private function clear_scan_checkpoint(): void {
		NetworkOptions::delete( self::OPTION_SCAN_CHECKPOINT );
	}

	private function scan_list_path( string $token ): string {
		return PrivateStorage::ensure_dir( 'cdn' ) . '/scan-' . $token . '.list';
	}

	private function delete_scan_list( string $token ): void {
		$path = $this->scan_list_path( $token );
		if ( is_file( $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $path );
		}
	}

	private function cleanup_scan_lists(): void {
		$lists = glob( PrivateStorage::ensure_dir( 'cdn' ) . '/scan-*.list' );
		foreach ( is_array( $lists ) ? $lists : array() as $list ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $list );
		}
	}
}

// phpcs:enable WordPress.WP.AlternativeFunctions
