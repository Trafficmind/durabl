<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\SFTPConnection;
use Durabl\Plugin\Client\SftpAuthException;
use Durabl\Plugin\Client\SftpConnectException;
use Durabl\Plugin\Client\SftpException;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\CdnFile;
use Durabl\Plugin\Model\CdnRetiredObject;
use Durabl\Plugin\Repository\CdnFilesRepository;
use Durabl\Plugin\Repository\CdnRetiredObjectsRepository;
use Durabl\Plugin\Tools\Cdn\CdnObjectKey;

defined( 'ABSPATH' ) || exit;

/**
 * Pushes the local CDN changeset to the SFTP server in the background.
 *
 * `refresh` (the button) calls {@see self::start()}, which arms the first step; each
 * step opens one {@see SFTPConnection}, works its phase (uploads, then deletes, then the
 * purge of expired objects) via keyset pagination until either the phase is drained or
 * the step's wall-clock budget is spent, then sends the next one. Progress is persisted every
 * {@see self::FLUSH_EVERY} files (synced/deleted rows committed + the resume cursor
 * advanced), so a step killed by `max_execution_time` mid-run keeps its progress and
 * the next step resumes from the cursor. Nothing runs in the request that pressed the
 * button, so a large first sync never times out.
 *
 * The steps follow {@see SteppedJob}, like the scan's: one at a time under the network
 * lock {@see self::LOCK}, sent over the loopback with WP-Cron as the fallback, the
 * attempt counted before the work, and a run abandoned only when no step has advanced it
 * for {@see SteppedJob::STALL_SECONDS} or {@see SteppedJob::MAX_FAILED_STEPS} steps in a
 * row failed. A lost step is sent again by the tab's status poll ({@see self::supervise()}),
 * the watchdog event and the auto-sync tick.
 *
 * **A file whose transfer kills PHP does not block the queue.** A step that follows one
 * that did not complete — its attempt counted and never settled, or its checkpoint still
 * marked `open` by a flush made before it died — is careful: before each transfer it stores the file's id in the
 * checkpoint (`inflight`), so if that step dies too, the next one finds the file named
 * there and records it `failed`, and a file that failed during a run is not picked again
 * by that run ({@see CdnFilesRepository::page_pending_uploads()}'s `$failed_since`). The
 * attempt cap then applies to it like to any other failure. An ordinary step writes no
 * marker: it would be a database commit per file — measured at a third to half of the
 * transfer's own cost — to name a file that is almost never there. The two dead steps
 * this takes stay inside {@see SteppedJob::MAX_FAILED_STEPS}.
 *
 * A step works through pages until its budget is spent rather than one page per step,
 * so the SSH handshake and the request bootstrap are paid per step, not per page.
 *
 * **Nothing a page may still name is deleted at once.** An upload leaves its file
 * `uploaded`, served from the origin until the data centers confirm a refresh
 * ({@see CdnEdgeConfirmation}); the object it supersedes, and the object of a file
 * deleted from disk, are recorded as retired ({@see CdnRetiredObjectsRepository}) and
 * removed from the storage by the purge phase only after
 * {@see self::RETIRED_GRACE_SECONDS}, so a page served from a page cache before the
 * change keeps loading its assets. A copy of the site records and removes nothing: the
 * storage is the original's.
 *
 * Progress is exposed to the CDN screen through {@see self::status()} (REST
 * `GET /cdn/files/sync-status`).
 */
class CdnSyncService extends SteppedJob {

	/** Rows pulled from the DB per keyset page within a step. */
	public const BATCH_SIZE = 200;

	/**
	 * Commit synced/deleted rows and advance the resume cursor every this many
	 * processed files. Bounds how much transfer progress a killed step can lose.
	 */
	private const FLUSH_EVERY = 25;

	/** What the storage server answers an upload that would take the storage over its quota. */
	private const STORAGE_FULL = 'storage quota exceeded';

	/** Why an upload stopped the step ({@see self::$abort}). */
	private const ABORT_FULL    = 'full';
	private const ABORT_CONNECT = 'connect';
	private const ABORT_AUTH    = 'auth';

	public const STATE_IDLE     = 'idle';
	public const STATE_RUNNING  = 'running';
	public const STATE_COMPLETE = 'complete';
	/** Drained, but one or more files failed to transfer (see the `failed` count). */
	public const STATE_PARTIAL = 'completed_with_errors';
	public const STATE_ERROR   = 'error';
	/** Ended before it drained because the CDN is unavailable or switched off ({@see self::gate_open()}). */
	public const STATE_STOPPED = 'stopped';

	private const PHASE_UPLOADS = 'uploads';
	private const PHASE_DELETES = 'deletes';
	private const PHASE_PURGE   = 'purge';
	private const PHASE_DONE    = 'done';

	/**
	 * How long a superseded or deleted object stays on the storage before the purge
	 * removes it: longer than a page cache keeps the HTML that names it.
	 */
	public const RETIRED_GRACE_SECONDS = 7 * DAY_IN_SECONDS;

	/**
	 * The pause after a retired object's first, second and every later failed delete. Until
	 * it is over the object is not due, so a storage that keeps refusing it does not arm a
	 * full run on every auto-sync tick. No limit on attempts: the object is still in the quota.
	 */
	private const PURGE_BACKOFF = array( HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS, DAY_IN_SECONDS );

	/**
	 * Sync mode carried in the checkpoint.
	 *   - `full`       — uploads (pending/modified/failed), then deletes, then the purge of
	 *                    expired retired objects ({@see self::start()}).
	 *   - `retransfer` — `failed` uploads only, capped at a file budget, no delete phase
	 *                    ({@see self::start_retransfer()}).
	 */
	private const MODE_FULL       = 'full';
	private const MODE_RETRANSFER = 'retransfer';

	/**
	 * Resume cursor: `{phase, cursor, mode, remaining, retry_exhausted, run, started}`
	 * plus the {@see SteppedJob} bookkeeping (`progressed_at`, `failures`,
	 * `dispatched_at`), `auth_waits` (deferred SFTP login attempts, see {@see self::open_session()}), `inflight`, the id of the file being transferred right now, and
	 * `open`, set by the flushes of a step that has not ended yet.
	 * `remaining` is the file budget left in a `retransfer` run (unused in `full`);
	 * `retry_exhausted` is false on the automatic full push so it skips `failed` files
	 * past the attempt cap (true for a manual refresh); `started` is the run's start, the
	 * bound of "failed during this run". Autoload off — only touched during a sync.
	 */
	public const OPTION_CHECKPOINT = DURABL_PREFIX . 'cdn_sync_checkpoint';

	/** Live progress for the UI; refreshed every step. */
	private const TRANSIENT_STATUS = DURABL_PREFIX . 'cdn_sync_status';

	/** How long a settled run's status stays on screen. */
	private const STATUS_TTL = HOUR_IN_SECONDS;

	/**
	 * How long a running push's status lives without a write. Past
	 * {@see SteppedJob::STALL_SECONDS}, so the status cannot expire under a run that is
	 * only waiting for its next step: a step that finds no running status ends the run.
	 */
	private const RUNNING_STATUS_TTL = DAY_IN_SECONDS;

	/**
	 * Seconds the push waits before each new attempt once the storage refuses its SFTP
	 * credentials even after they were re-read: the panel hands out rotated credentials
	 * before the storage service has applied them. After the last attempt fails the run
	 * ends ({@see self::open_session()}).
	 */
	private const AUTH_BACKOFF = array( 15, 30, 60, 120, 240 );

	/** Network lock serialising the start of a push and every step. */
	private const LOCK = 'cdn_sync';

	/** Watchdog re-check cadence. */
	private const WATCHDOG_INTERVAL = 60;

	/**
	 * Fires once a sync run (full or retransfer) finishes, after the status is finalised.
	 * Lets a decoupled listener react to the *outcome* — {@see \Durabl\Plugin\Cron\CdnAutoSync}
	 * wakes its re-transfer cycle here, but only when the run left files in `failed`.
	 */
	public const SYNC_COMPLETE_HOOK = DURABL_PREFIX . 'cdn_sync_complete';

	/** @var CdnFilesRepository */
	private $repository;
	/** @var SFTPConnection */
	private $sftp;
	/** @var CdnEdgeConfirmation */
	private $confirmation;
	/** @var CdnCssRewriter */
	private $css;
	/** @var CdnRetiredObjectsRepository */
	private $retired;
	/** @var CdnCssOrigins */
	private $origins;
	/** @var CdnService */
	private $cdn;

	/**
	 * The checkpoint as stored, while a step runs; every write of it goes through here so
	 * the in-flight marker and the flushed cursor never overwrite each other.
	 *
	 * @var array<string,mixed>
	 */
	private $live = array();

	/**
	 * Whether the step running now marks each file in flight: the step before it did not
	 * complete ({@see self::advance()}).
	 *
	 * @var bool
	 */
	private $careful = false;

	/**
	 * The wall-clock deadline of the step running now, shared by every page it works.
	 *
	 * @var float
	 */
	private $step_deadline = 0.0;

	/**
	 * Whether a step is running now: its flushes mark the checkpoint `open` until it ends.
	 *
	 * @var bool
	 */
	private $in_step = false;

	/**
	 * Whether the step running now runs on a copy of the connected site
	 * ({@see InstallationTokenState::may_be_copy()}), which shares the original's
	 * storage: it uploads but removes nothing from it, neither a deleted file nor the
	 * object a changed file supersedes.
	 *
	 * @var bool
	 */
	private $copy = false;

	/**
	 * Why an upload of this step stopped it, '' while none did. Every later upload would
	 * meet the same answer, so the step stops instead of spending an attempt of each file
	 * left, and the file that met it is not at fault: it keeps its status and attempts (a
	 * file past the attempt cap would never be picked again by the automatic push).
	 *
	 * - {@see self::ABORT_FULL}: the storage refused the upload for being full
	 *   ({@see self::STORAGE_FULL});
	 * - {@see self::ABORT_CONNECT}: the SFTP session was lost and could not be opened again;
	 * - {@see self::ABORT_AUTH}: the same, because the login was refused: the credentials
	 *   changed while the step ran, which is answered like a refusal at the step's start
	 *   ({@see self::defer_auth()}) instead of failing the run.
	 *
	 * See {@see self::end_aborted_step()}.
	 *
	 * @var string
	 */
	private $abort = '';

	/**
	 * The error of a lost SFTP session ({@see self::ABORT_CONNECT}), for the log.
	 *
	 * @var string
	 */
	private $abort_error = '';

	/**
	 * Tells a deleted file that the site still has but now keeps private
	 * ({@see CdnAssetPolicyService::withholds()}); null (tests only) retires every one.
	 *
	 * @var CdnAssetPolicyService|null
	 */
	private $policy;

	/**
	 * Takes back a file an open malware finding reached while its upload was in flight; null
	 * (tests only) skips the purge, the row is still quarantined.
	 *
	 * @var CdnPurgeTaskService|null
	 */
	private $purge;

	/**
	 * Tells the files the push keeps on the origin instead of uploading them.
	 *
	 * @var CdnOriginScripts
	 */
	private $scripts;

	public function __construct(
		CdnFilesRepository $repository,
		SFTPConnection $sftp,
		CdnEdgeConfirmation $confirmation,
		CdnCssRewriter $css,
		CdnRetiredObjectsRepository $retired,
		CdnCssOrigins $origins,
		CdnService $cdn,
		?CdnPurgeTaskService $purge = null,
		?CdnAssetPolicyService $policy = null,
		?CdnOriginScripts $scripts = null
	) {
		$this->repository   = $repository;
		$this->sftp         = $sftp;
		$this->confirmation = $confirmation;
		$this->css          = $css;
		$this->retired      = $retired;
		$this->origins      = $origins;
		$this->cdn          = $cdn;
		$this->purge        = $purge;
		$this->policy       = $policy;
		$this->scripts      = $scripts ?? new CdnOriginScripts( $repository );
	}

	/**
	 * Arm a full sync (uploads → deletes) in the background. Idempotent while one is
	 * running (returns the live status without re-arming); refuses when the CDN gate is
	 * closed ({@see self::gate_open()}), when nothing has been indexed yet or when SFTP
	 * is unconfigured.
	 *
	 * `$retry_exhausted` controls how `failed` files are treated: the manual "Refresh"
	 * button leaves it true so every stuck file gets another shot, while the automatic
	 * tick passes false so a file past {@see CdnFilesRepository::MAX_SYNC_ATTEMPTS} is
	 * skipped instead of being re-uploaded every interval forever.
	 *
	 * @return array<string,mixed> the current status
	 */
	public function start( bool $retry_exhausted = true ): array {
		$outcome = $this->locked(
			function () use ( $retry_exhausted ): array {
				return $this->arm_full( $retry_exhausted );
			},
			self::STEP_LOCK_WAIT_SECONDS
		);

		return $this->armed( $outcome );
	}

	/**
	 * {@see self::start()} under the lock: the checks, then the fresh run.
	 *
	 * @return array{armed:bool,status:array<string,mixed>}
	 */
	private function arm_full( bool $retry_exhausted ): array {
		if ( ! self::gate_open() ) {
			return $this->outcome( false, $this->status() );
		}

		if ( $this->in_progress() ) {
			return $this->outcome( false, $this->status() );
		}

		// Before counting: a stylesheet uploaded against an origin the site no longer
		// answers on is work for this run, and no hook reports every way that happens.
		$this->origins->reconcile();

		// A scan must populate the file table first — nothing indexed means nothing to
		// push, so refuse with a message the CDN screen shows in the progress area.
		// Network-wide on purpose: there is one storage for the installation and this
		// push fills it for every blog, so scoping the changeset to the blog that pressed
		// the button would report "nothing to do" while another blog's files sit pending.
		$counts = $this->repository->count_by_status();
		if ( 0 === array_sum( $counts ) ) {
			return $this->outcome(
				false,
				$this->write_status( $this->fresh_status( self::STATE_ERROR, __( 'Scan files before refreshing.', 'durabl' ) ) )
			);
		}

		// Nothing left to act on. Skip rather than arm an empty run (mirrors
		// start_retransfer()) and leave the last status alone so the UI keeps the previous
		// result. The Control tab greys out "Refresh CDN" on the same condition, so this
		// really guards the auto-sync path.
		if ( 0 === $this->changeset_size( $counts, $retry_exhausted ) && ! $this->has_expired_objects() ) {
			return $this->outcome( false, $this->status() );
		}

		if ( ! $this->sftp->is_configured() ) {
			return $this->outcome( false, $this->write_status( $this->fresh_status( self::STATE_ERROR, __( 'SFTP is not configured.', 'durabl' ) ) ) );
		}

		return $this->outcome( true, $this->arm( self::MODE_FULL, 0, $retry_exhausted ) );
	}

	/**
	 * Whether a retired object is past its grace period. Only a push removes it, so a site
	 * with no file changes would otherwise keep it on the storage, and in its quota, for
	 * good. A copy of the site never removes anything from the original's storage.
	 */
	private function has_expired_objects(): bool {
		return ! InstallationTokenState::may_be_copy()
			&& array() !== $this->retired->page_expired( gmdate( 'Y-m-d H:i:s', time() - self::RETIRED_GRACE_SECONDS ), 0, 1 );
	}

	/**
	 * The number of rows a full sync would act on: the upload set (`pending` + `modified`
	 * + `failed`) plus the delete set (`deleted`). Zero means the sync would be a no-op.
	 *
	 * With `$retry_exhausted` false (the automatic path) `failed` rows past the attempt
	 * cap drop out too, so a table whose only outstanding work is permanently-stuck files
	 * reads as a no-op and the tick skips it.
	 *
	 * @param array<string,int> $counts per-status row counts from the repository.
	 */
	private function changeset_size( array $counts, bool $retry_exhausted = true ): int {
		$failed = $retry_exhausted
			? ( $counts[ CdnFile::STATUS_FAILED ] ?? 0 )
			: $this->repository->count_failed();

		return ( $counts[ CdnFile::STATUS_PENDING ] ?? 0 )
			+ ( $counts[ CdnFile::STATUS_MODIFIED ] ?? 0 )
			+ $failed
			+ ( $counts[ CdnFile::STATUS_DELETED ] ?? 0 );
	}

	/**
	 * Arm a bounded re-transfer cycle: re-upload up to `$limit` files that are
	 * stuck in `failed`, in the background, with no delete phase and no re-scan.
	 * The unattended, throttled retry the interval "Re-transfer cycle" settings
	 * drive ({@see \Durabl\Plugin\Cron\CdnAutoSync}). Idempotent while a sync
	 * (full or retransfer) is running; a no-op when nothing is `failed`; refuses
	 * when SFTP is unconfigured. `$limit` is the max files processed this cycle.
	 *
	 * @return array<string,mixed> the current status
	 */
	public function start_retransfer( int $limit ): array {
		$outcome = $this->locked(
			function () use ( $limit ): array {
				if ( ! self::gate_open() ) {
					return $this->outcome( false, $this->status() );
				}

				if ( $this->in_progress() ) {
					return $this->outcome( false, $this->status() );
				}

				// Nothing stuck → nothing to retry; leave the last status untouched so the
				// UI keeps showing the previous run rather than flashing a no-op cycle.
				if ( 0 === $this->repository->count_failed() ) {
					return $this->outcome( false, $this->status() );
				}

				if ( ! $this->sftp->is_configured() ) {
					return $this->outcome( false, $this->write_status( $this->fresh_status( self::STATE_ERROR, __( 'SFTP is not configured.', 'durabl' ) ) ) );
				}

				return $this->outcome( true, $this->arm( self::MODE_RETRANSFER, max( 1, $limit ), false ) );
			},
			self::STEP_LOCK_WAIT_SECONDS
		);

		return $this->armed( $outcome );
	}

	/**
	 * Whether a start armed a run, and the status it answers with.
	 *
	 * @param array<string,mixed> $status
	 * @return array{armed:bool,status:array<string,mixed>}
	 */
	private function outcome( bool $armed, array $status ): array {
		return array(
			'armed'  => $armed,
			'status' => $status,
		);
	}

	/**
	 * Send the first step of a run just armed, outside the lock, and answer with the status
	 * the start left. `null` is a step holding the lock past a supervisor's brief hold — a
	 * push is running, and its live status is the answer.
	 *
	 * @param array{armed:bool,status:array<string,mixed>}|null $outcome
	 * @return array<string,mixed>
	 */
	private function armed( ?array $outcome ): array {
		if ( null === $outcome ) {
			return $this->status();
		}
		if ( $outcome['armed'] ) {
			static::dispatch_step();
		}

		return $outcome['status'];
	}

	/**
	 * Whether a run is in progress: a checkpoint **and** a running status. Either alone is
	 * a run that ended badly — a status left behind by a step PHP killed under an earlier
	 * build, or a checkpoint whose status an object cache evicted — and is replaced.
	 * Called under the lock.
	 */
	private function in_progress(): bool {
		NetworkOptions::unprime( self::OPTION_CHECKPOINT );

		return null !== $this->state() && self::STATE_RUNNING === $this->status()['state'];
	}

	/**
	 * Record a fresh run. Called under the lock.
	 *
	 * @return array<string,mixed> The running status.
	 */
	private function arm( string $mode, int $remaining, bool $retry_exhausted ): array {
		$this->live = array();
		$this->save_progress(
			array(
				'phase'           => self::PHASE_UPLOADS,
				'cursor'          => 0,
				'mode'            => $mode,
				'remaining'       => $remaining,
				'retry_exhausted' => $retry_exhausted,
				'run'             => wp_generate_uuid4(),
				'started'         => time(),
			)
		);
		$this->schedule_watchdog();

		return $this->write_status( $this->fresh_status( self::STATE_RUNNING ) );
	}

	/**
	 * Current sync progress for the CDN screen (idle when none has run).
	 *
	 * @return array<string,mixed>
	 */
	public function status(): array {
		$status = get_site_transient( self::TRANSIENT_STATUS );
		return is_array( $status ) ? $status : $this->fresh_status( self::STATE_IDLE );
	}

	/**
	 * One background step (the loopback action and its WP-Cron fallback).
	 */
	public function run_step(): void {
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
	 * Keep a push in progress moving: abandon one nothing has advanced for
	 * {@see SteppedJob::STALL_SECONDS} and send again a step that was lost
	 * ({@see SteppedJob::keep_running()}). Cheap when idle — one option read.
	 *
	 * Called from the open tab's status poll, the watchdog event and the auto-sync tick,
	 * so a run survives a site whose WP-Cron never fires as well as a loopback that
	 * stopped answering. The same callers check the edge for files still `uploaded`
	 * ({@see CdnEdgeConfirmation::maybe_confirm()}, throttled), for the same reason.
	 */
	public function supervise(): void {
		$this->confirmation->maybe_confirm();

		NetworkOptions::unprime( self::OPTION_CHECKPOINT );
		if ( null === $this->state() ) {
			return;
		}

		$this->stamp_legacy_state();
		$this->expire_stalled_locked();

		NetworkOptions::unprime( self::OPTION_CHECKPOINT );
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
		return self::OPTION_CHECKPOINT;
	}

	protected static function step_hook(): string {
		return CronRegistry::CDN_SYNC_STEP;
	}

	protected static function step_action(): string {
		return DURABL_AJAX_CDN_SYNC_STEP;
	}

	protected static function log_tag(): string {
		return 'cdn_sync';
	}

	protected function state(): ?array {
		return $this->load_checkpoint();
	}

	/**
	 * One step: settle the file a dead step left in flight, open the SFTP session once,
	 * work the current phase until the step's budget is spent, then close the session.
	 *
	 * A step the one before did not end is careful ({@see self::$careful}): `failures`
	 * above 1 is an attempt that stored nothing before PHP ended it, and `open` one that
	 * stored progress first — each flush marks the checkpoint `open`, and only a step
	 * that ends clears it, so a death after a flush is not mistaken for a clean end. Once a
	 * file in flight is settled, the culprit is known and the step goes back to ordinary.
	 *
	 * A checkpoint whose status no longer reads as running (an object cache evicted it,
	 * or it was cleared by hand) fails the run rather than carrying on unseen. A refused
	 * connection fails it too, with a line the operator can act on; any other throw is a
	 * failed step, retried by {@see SteppedJob::step()} up to its limit.
	 *
	 * @param array<string,mixed> $state
	 */
	protected function advance( array $state ): bool {
		if ( ! self::gate_open() ) {
			$this->stop();
			return false;
		}

		$this->live          = $state;
		$this->careful       = (int) $state['failures'] > 1 || ! empty( $state['open'] );
		$this->step_deadline = $this->deadline();
		$this->in_step       = true;

		try {
			$more = $this->run_phase();
		} finally {
			$this->in_step = false;
		}

		if ( $more && ! empty( $this->live['open'] ) ) {
			// The step ended: the next one starts ordinary. One write per step, not per flush.
			unset( $this->live['open'] );
			NetworkOptions::update( self::OPTION_CHECKPOINT, $this->live, false );
		}

		return $more;
	}

	/**
	 * Whether a push may transfer files: the installation is connected and holds the
	 * `cdn` capability ({@see CdnService::available()}) and CDN delivery is switched on
	 * ({@see CdnSettingsService::OPTION_ENABLED}). The network's answer, whichever blog
	 * runs the step. Closed, no start arms a run and a run in progress ends at its next
	 * step. Server-side removal of quarantined files does not depend on this gate.
	 */
	private static function gate_open(): bool {
		return CdnService::available() && (bool) NetworkOptions::get( CdnSettingsService::OPTION_ENABLED, false );
	}

	/**
	 * End the run as {@see self::STATE_STOPPED}: no SFTP session is opened and no file is
	 * marked failed, so the files keep their status and the next run, once the gate is
	 * open again, picks them up. Not an error — the CDN was withdrawn, not broken.
	 */
	private function stop(): void {
		$status               = $this->status();
		$status['state']      = self::STATE_STOPPED;
		$status['phase']      = self::PHASE_DONE;
		$status['message']    = __( 'The refresh was stopped because the CDN is turned off or not available.', 'durabl' );
		$status['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->write_status( $status );
		$this->clear_checkpoint();
		$this->clear_watchdog();
		Logger::log_warning( '[' . static::log_tag() . '] CDN is unavailable or off; run stopped.' );
	}

	/** The body of {@see self::advance()}, while the step runs. */
	private function run_phase(): bool {
		if ( self::STATE_RUNNING !== $this->status()['state'] ) {
			$this->fail( 'CDN push status was lost while its checkpoint remained.' );
			return false;
		}

		if ( $this->settle_inflight() ) {
			$this->careful = false;
			$this->save_progress( array() );
		}

		$ended = $this->open_session();
		if ( null !== $ended ) {
			return $ended;
		}

		$this->copy        = InstallationTokenState::may_be_copy();
		$this->abort       = '';
		$this->abort_error = '';

		try {
			if ( self::MODE_RETRANSFER === $this->live['mode'] ) {
				return $this->step_retransfer();
			}
			if ( self::PHASE_DELETES === $this->live['phase'] ) {
				return $this->step_deletes();
			}
			if ( self::PHASE_PURGE === $this->live['phase'] ) {
				return $this->step_purge();
			}

			return $this->step_uploads();
		} finally {
			$this->sftp->disconnect();
		}
	}

	/**
	 * Open the SFTP session of the step. A refused login is first answered by re-reading the
	 * credentials from the panel and trying once more (they may have been rotated there).
	 * If the storage still refuses them it has not applied the new ones yet, so the step
	 * is deferred by one WP-Cron event on {@see self::AUTH_BACKOFF}, without sleeping and
	 * with the credentials re-read before each attempt. The checkpoint stays, so the run
	 * counts as busy and the watchdog sees fresh progress; after the last attempt the run
	 * fails, its files keep their status and the next tick starts a new pass.
	 *
	 * @return bool|null Null when the session is open; else {@see self::run_phase()}'s result.
	 */
	private function open_session(): ?bool {
		$waits = (int) ( $this->live['auth_waits'] ?? 0 );
		$tries = $waits > 0 ? 1 : 2;

		for ( $try = 0; $try < $tries; $try++ ) {
			if ( $waits > 0 || $try > 0 ) {
				$this->cdn->storage();
				$this->sftp->disconnect();
			}

			try {
				$this->sftp->open();
				unset( $this->live['auth_waits'] );

				return null;
			} catch ( SftpAuthException $e ) {
				continue;
			} catch ( SftpException $e ) {
				$this->fail( $e->getMessage(), __( 'Could not connect to the CDN storage. Check the SFTP credentials and try again.', 'durabl' ) );

				return false;
			}
		}

		return $this->defer_auth();
	}

	/**
	 * Defer the step by the next {@see self::AUTH_BACKOFF} wait after the storage refused the
	 * login, or fail the run after the last one.
	 *
	 * @return bool Always false: the run needs no step until the deferred one.
	 */
	private function defer_auth(): bool {
		$waits = (int) ( $this->live['auth_waits'] ?? 0 );
		$delay = self::AUTH_BACKOFF[ $waits ] ?? null;
		if ( null === $delay ) {
			$this->fail( 'SFTP credentials were not accepted.', __( 'SFTP credentials were not accepted.', 'durabl' ) );

			return false;
		}

		$this->live['auth_waits']    = $waits + 1;
		$this->live['progressed_at'] = time();
		$this->live['failures']      = 0;
		unset( $this->live['open'] );
		NetworkOptions::update( self::OPTION_CHECKPOINT, $this->live, false );
		Cron::unschedule_hook( static::step_hook() );
		wp_schedule_single_event( time() + $delay, static::step_hook() );

		return false;
	}

	/**
	 * A push that cannot go on is failed like any other, after the file in flight is
	 * recorded `failed` — it is the likeliest reason the run stopped moving.
	 *
	 * @param array<string,mixed> $state
	 */
	protected function abandon( array $state, string $reason ): void {
		$this->live = $state;
		$this->settle_inflight();

		if ( self::ABANDON_STALLED === $reason ) {
			$this->fail(
				'CDN push made no progress for ' . self::STALL_SECONDS . ' seconds.',
				__( 'The refresh timed out and was stopped. Please try again.', 'durabl' )
			);
			return;
		}

		$this->fail( 'CDN push step failed ' . self::MAX_FAILED_STEPS . ' times in a row.' );
	}

	/**
	 * Record `failed` the file a step was transferring when PHP ended it (a time or memory
	 * limit reaches no `catch`). The run does not pick it again — it failed after the run
	 * started — and the attempt it cost counts toward the cap like any other failure.
	 *
	 * @return bool Whether there was such a file; the caller stores the checkpoint.
	 */
	private function settle_inflight(): bool {
		$id = (int) ( $this->live['inflight'] ?? 0 );
		if ( $id <= 0 ) {
			return false;
		}

		$this->repository->mark_failed_batch( array( $id ) );
		$this->bump( self::PHASE_UPLOADS, 0, 0, 1 );
		unset( $this->live['inflight'] );
		Logger::log_warning( 'Durabl CDN push: a file ended its step and was marked failed.', array( 'id' => $id ) );

		return true;
	}

	/**
	 * Upload pages of pending/modified/failed files until the step's budget is spent,
	 * committing progress every {@see self::FLUSH_EVERY} files; advance to the delete phase
	 * once the uploads are drained, or finish there on a copy of the site, which deletes
	 * nothing from the original's storage. `retry_exhausted` from the checkpoint makes the
	 * automatic path skip permanently-stuck `failed` files while a manual refresh still
	 * re-attempts them.
	 *
	 * @return bool Whether the run needs another step.
	 */
	private function step_uploads(): bool {
		do {
			$files = $this->repository->page_pending_uploads(
				(int) $this->live['cursor'],
				self::BATCH_SIZE,
				! (bool) $this->live['retry_exhausted'],
				$this->failed_since()
			);

			if ( empty( $files ) && $this->copy ) {
				$this->finish();
				return false;
			}
			if ( empty( $files ) ) {
				$this->save_progress(
					array(
						'phase'  => self::PHASE_DELETES,
						'cursor' => 0,
					)
				);
				return true;
			}

			$this->drain_uploads( $files );
			if ( '' !== $this->abort ) {
				return $this->end_aborted_step();
			}
		} while ( ! $this->out_of_time() );

		return true;
	}

	/**
	 * End the step an upload stopped ({@see self::$abort}). A full storage sends a push on
	 * to the deletions and the purge, which are what free space, and the run reports the
	 * full storage when it ends ({@see self::finish()}); a copy of the site, which deletes
	 * nothing, and a re-transfer, which has no delete phase, fail at once. A refused login
	 * defers the step, and a lost session fails the run.
	 *
	 * The file that met the stop is no longer in flight: a careful step named it in the
	 * checkpoint, and a deferred step that kept the name would have the next one record
	 * the file `failed` ({@see self::settle_inflight()}), spending an attempt it is not at
	 * fault for.
	 *
	 * @return bool Whether the run needs another step.
	 */
	private function end_aborted_step(): bool {
		unset( $this->live['inflight'] );
		if ( self::ABORT_AUTH === $this->abort ) {
			return $this->defer_auth();
		}
		if ( self::ABORT_CONNECT === $this->abort ) {
			$this->fail( $this->abort_error, __( 'Could not connect to the CDN storage. Check the SFTP credentials and try again.', 'durabl' ) );
			return false;
		}
		if ( $this->copy || self::MODE_RETRANSFER === $this->live['mode'] ) {
			$this->fail_storage_full();
			return false;
		}

		$this->save_progress(
			array(
				'phase'        => self::PHASE_DELETES,
				'cursor'       => 0,
				'storage_full' => true,
			)
		);
		return true;
	}

	/** Stop a run the storage refused for being full, with the reason the operator can act on. */
	private function fail_storage_full(): void {
		$this->fail(
			'The CDN storage refused an upload: ' . self::STORAGE_FULL . '.',
			__( 'The CDN storage is full. Narrow the file types or folders in the CDN settings, then refresh again.', 'durabl' )
		);
	}

	/**
	 * One step of the bounded re-transfer cycle: upload pages of `failed` files (each page
	 * capped at the remaining file budget) until the step's budget is spent, the file
	 * budget is spent or nothing is left `failed` — the last two finish the run, since this
	 * mode has no delete phase.
	 *
	 * @return bool Whether the run needs another step.
	 */
	private function step_retransfer(): bool {
		do {
			$remaining = (int) $this->live['remaining'];
			if ( $remaining <= 0 ) {
				$this->finish();
				return false;
			}

			$files = $this->repository->page_failed( (int) $this->live['cursor'], min( self::BATCH_SIZE, $remaining ), $this->failed_since() );

			if ( empty( $files ) ) {
				$this->finish();
				return false;
			}

			$this->drain_uploads( $files );
			if ( '' !== $this->abort ) {
				return $this->end_aborted_step();
			}
		} while ( ! $this->out_of_time() );

		if ( (int) $this->live['remaining'] <= 0 ) {
			$this->finish();
			return false;
		}

		return true;
	}

	/** Whether the step running now has spent its budget. */
	private function out_of_time(): bool {
		return microtime( true ) >= $this->step_deadline;
	}

	/**
	 * Shared upload loop for both sync modes. Transfers each file, records the successes
	 * and failures, and persists progress every {@see self::FLUSH_EVERY} files (so a step
	 * killed by `max_execution_time` loses at most that many results, which the next step
	 * redoes from the cursor) plus once at the end. A careful step marks each file in
	 * flight before its transfer ({@see self::settle_inflight()}). Returns the files
	 * processed.
	 *
	 * A file {@see CdnOriginScripts} keeps on the origin is not transferred: it is committed
	 * `origin` with the rest of the sub-batch, and the object it named is retired. The
	 * check reads the file, so a careful step marks it in flight before the check. A
	 * stylesheet the transfer refuses takes the same way.
	 *
	 * @param CdnFile[] $files
	 */
	private function drain_uploads( array $files ): int {
		$done       = array();
		$failed_ids = array();
		$replaced   = array();
		$origin     = array();
		$folders    = array();
		$last       = (int) $this->live['cursor'];
		$remaining  = (int) $this->live['remaining'];
		$processed  = 0;

		foreach ( $files as $file ) {
			$key = CdnObjectKey::for( $file->rel_path, $this->origins->upload_version( $file->rel_path, $file->content_hash ) );

			if ( $this->careful ) {
				$this->mark_inflight( $file->id );
			}

			$verdict  = $this->scripts->check( $file->rel_path, $this->local_abs( $file->rel_path ) );
			$sent_md5 = false;
			if ( array() === $verdict['reasons'] ) {
				$sent_md5 = $this->transfer( $file, $key );
				if ( '' !== $this->abort ) {
					// Not this file's failure: it is neither marked nor passed by the cursor.
					break;
				}
				if ( null === $sent_md5 ) {
					$verdict = array(
						'reasons' => array( CdnOriginScripts::REASON_STYLESHEET ),
						'folder'  => false,
					);
				}
			}

			$last = $file->id;
			if ( array() !== $verdict['reasons'] ) {
				// Pinned to the hash it was checked at, like an upload below.
				$origin[] = array(
					'id'            => $file->id,
					'content_hash'  => $file->content_hash,
					'rel_path_hash' => md5( $file->rel_path ),
					'replaced'      => $this->replaced_key( $file, '' ),
				);
				if ( $verdict['folder'] ) {
					$folders[] = CdnOriginScripts::folder_of( $file->rel_path );
				}
				Logger::log_info(
					'Durabl CDN keeps a file on the origin.',
					array(
						'rel_path' => $file->rel_path,
						'reason'   => implode( ',', $verdict['reasons'] ),
					)
				);
			} elseif ( is_string( $sent_md5 ) ) {
				// The hash this row was read with **and** the key the bytes went to: the
				// commit only marks the file `uploaded` while that is still the content on
				// record, so a scan that moved it mid-push cannot make this run claim the
				// CDN holds bytes it never got. See CdnFilesRepository::mark_uploaded_batch().
				$done[]                = array(
					'id'            => $file->id,
					'content_hash'  => $file->content_hash,
					'remote_key'    => $key,
					'remote_md5'    => $sent_md5,
					'rel_path_hash' => md5( $file->rel_path ),
				);
				$replaced[ $file->id ] = $this->replaced_key( $file, $key );
			} else {
				$failed_ids[] = $file->id;
			}

			++$processed;

			if ( count( $done ) + count( $failed_ids ) + count( $origin ) >= self::FLUSH_EVERY ) {
				$this->flush_uploads( $done, $failed_ids, $last, $remaining - $processed, $replaced, $origin, $folders );
				$done       = array();
				$failed_ids = array();
				$replaced   = array();
				$origin     = array();
				$folders    = array();
			}

			if ( $this->out_of_time() ) {
				break;
			}
		}

		$this->flush_uploads( $done, $failed_ids, $last, $remaining - $processed, $replaced, $origin, $folders );

		return $processed;
	}

	/**
	 * Store the id of the file about to be transferred, so a step PHP ends mid-transfer
	 * leaves it named ({@see self::settle_inflight()}). The flushed cursor and counters
	 * ride along unchanged.
	 */
	private function mark_inflight( int $id ): void {
		$this->live['inflight'] = $id;
		NetworkOptions::update( self::OPTION_CHECKPOINT, $this->live, false );
	}

	/**
	 * Retire pages of `deleted` files until the step's budget is spent, then move on to
	 * the purge. A deleted file's object is not removed here: a cached page may still
	 * name it, so it is recorded as retired and the purge removes it once the grace
	 * period is over. A copy of the site finishes at once: the storage is the original's.
	 *
	 * @return bool Whether the run needs another step.
	 */
	private function step_deletes(): bool {
		if ( $this->copy ) {
			$this->finish();
			return false;
		}

		do {
			$files = $this->repository->page_pending_deletions( (int) $this->live['cursor'], self::BATCH_SIZE );

			if ( empty( $files ) ) {
				$this->save_progress(
					array(
						'phase'  => self::PHASE_PURGE,
						'cursor' => 0,
					)
				);
				// Retiring costs no transfer, so the purge usually has the step's time left.
				return $this->out_of_time() || $this->step_purge();
			}

			$this->retire_deleted( $files );
		} while ( ! $this->out_of_time() );

		return true;
	}

	/**
	 * Record one page of `deleted` files' objects as retired and drop their rows, in one
	 * commit: nothing here touches the network, so the page is short work.
	 *
	 * @param CdnFile[] $files
	 */
	private function retire_deleted( array $files ): void {
		$objects = array();
		$ids     = array();
		$last    = (int) $this->live['cursor'];
		$queued  = false;

		foreach ( $files as $file ) {
			$last  = $file->id;
			$ids[] = $file->id;
			// The object sits at its versioned key; `rel_path` is only where a row
			// uploaded before versioning put it, which is what the fallback covers.
			$key  = '' !== $file->remote_key ? $file->remote_key : $file->rel_path;
			$hash = md5( $file->rel_path );

			// A file that became private is taken back now: a cached page naming it does
			// not outweigh a private file staying public for the grace period.
			if ( $this->withheld( $file ) && null !== $this->purge && $this->purge->enqueue_path( $hash, $key ) ) {
				$queued = true;
				continue;
			}

			$objects[] = array(
				'rel_path_hash' => $hash,
				'remote_key'    => $key,
			);
		}

		if ( $queued && null !== $this->purge ) {
			$this->purge->dispatch();
		}

		$this->retired->retire( $objects, current_time( 'mysql', true ) );
		$this->repository->delete_rows( $ids );
		$this->bump( self::PHASE_DELETES, 0, count( $ids ), 0 );
		$this->save_progress(
			array(
				'phase'  => self::PHASE_DELETES,
				'cursor' => $last,
			)
		);
	}

	/** Whether a deleted row's file is still on the site but now kept off the CDN. */
	private function withheld( CdnFile $file ): bool {
		if ( null === $this->policy ) {
			return false;
		}

		$abs = $this->local_abs( $file->rel_path );

		return file_exists( $abs ) && $this->policy->withholds( $abs );
	}

	/**
	 * Remove pages of retired objects whose grace period is over, until the step's budget
	 * is spent; finish once none is left. Never reached on a copy of the site.
	 *
	 * An object a file points at again — a file restored, or reverted to an earlier
	 * version, which reuses that version's key — is only taken off the list. A delete that
	 * fails keeps its entry, postponed by {@see self::PURGE_BACKOFF}.
	 *
	 * @return bool Whether the run needs another step.
	 */
	private function step_purge(): bool {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::RETIRED_GRACE_SECONDS );

		do {
			$objects = $this->retired->page_expired( $cutoff, (int) $this->live['cursor'], self::BATCH_SIZE );

			if ( empty( $objects ) ) {
				$this->finish();
				return false;
			}

			$current = $this->repository->current_keys_by_hash(
				array_map(
					static function ( CdnRetiredObject $retired ): string {
						return $retired->rel_path_hash;
					},
					$objects
				)
			);

			$done    = array();
			$refused = array();
			$removed = 0;
			$last    = (int) $this->live['cursor'];
			foreach ( $objects as $object ) {
				$last = $object->id;
				$key  = $current[ $object->rel_path_hash ] ?? '';
				if ( $this->purge_object( $object->remote_key, $key ) ) {
					$done[] = $object->id;
					if ( $key !== $object->remote_key ) {
						++$removed;
					}
				} else {
					$refused[ self::PURGE_BACKOFF[ max( 0, min( $object->attempts, count( self::PURGE_BACKOFF ) - 1 ) ) ] ][] = $object->id;
				}

				if ( $this->out_of_time() ) {
					break;
				}
			}

			$this->retired->delete_ids( $done );
			if ( $removed > 0 ) {
				// The data centers drop a removed object only on the next refresh.
				$status           = $this->status();
				$status['purged'] = (int) ( $status['purged'] ?? 0 ) + $removed;
				$this->write_status( $status );
			}
			foreach ( $refused as $delay => $ids ) {
				$this->retired->postpone( $ids, gmdate( 'Y-m-d H:i:s', time() + $delay ) );
			}
			$this->save_progress(
				array(
					'phase'  => self::PHASE_PURGE,
					'cursor' => $last,
				)
			);
		} while ( ! $this->out_of_time() );

		return true;
	}

	/**
	 * Commit a sub-batch of upload attempts: mark the successes `uploaded` and the failures
	 * `failed`, roll the counters, and advance the resume cursor. No-op when nothing was
	 * processed since the last flush.
	 *
	 * The replaced objects are retired **after** the commit and only for the rows it took:
	 * a row whose `content_hash` moved mid-push is rejected by
	 * {@see CdnFilesRepository::mark_uploaded_batch()} and still names its old object.
	 * The new key is taken off the retired list in the same pass, since a file back at an
	 * earlier version uploads to the key that version had.
	 *
	 * @param array<int,array{id:int,content_hash:string,remote_key:string,remote_md5:string,rel_path_hash:string}> $done Files uploaded since the last flush
	 * @param int[] $failed_ids ids whose upload failed since the last flush
	 * @param int   $last       id of the last processed file (success or failure)
	 * @param int   $remaining  files left in the retransfer budget (ignored in full)
	 * @param array<int,string> $replaced id => object key this upload superseded, '' when
	 *                                    there is nothing to sweep
	 * @param array<int,array{id:int,content_hash:string,rel_path_hash:string,replaced:string}> $origin Files kept
	 *        on the origin since the last flush, with the object key each one named ('' for none)
	 * @param string[] $folders Folders where a script starts a worker from a URL. Handled after
	 *                          the uploads are committed, so the scripts of the folder that this
	 *                          sub-batch uploaded are taken back too.
	 */
	private function flush_uploads( array $done, array $failed_ids, int $last, int $remaining, array $replaced = array(), array $origin = array(), array $folders = array() ): void {
		if ( empty( $done ) && empty( $failed_ids ) && empty( $origin ) ) {
			return;
		}
		$committed = $this->repository->mark_uploaded_batch( $done );
		$this->withdraw_infected( $done, $committed );
		$this->repository->mark_failed_batch( $failed_ids );
		$this->retire_replaced( $done, $committed, $replaced );
		$this->discard_uncommitted( $done, $committed );
		$this->keep_on_origin( $origin );
		$this->keep_folders_on_origin( $folders );

		$this->bump( self::PHASE_UPLOADS, count( $done ), 0, count( $failed_ids ) );
		$this->save_progress(
			array(
				'phase'     => self::PHASE_UPLOADS,
				'cursor'    => $last,
				'remaining' => max( 0, $remaining ),
			)
		);
	}

	/**
	 * Commit the files kept on the origin and retire the objects the committed rows named.
	 * A row whose content moved is not committed and keeps its object: the next push checks
	 * the new content.
	 *
	 * @param array<int,array{id:int,content_hash:string,rel_path_hash:string,replaced:string}> $origin
	 */
	private function keep_on_origin( array $origin ): void {
		if ( array() === $origin ) {
			return;
		}

		$committed = array_flip( $this->repository->mark_origin_batch( $origin ) );
		$retiring  = array();
		foreach ( $origin as $file ) {
			if ( isset( $committed[ $file['id'] ] ) ) {
				$retiring[] = array(
					'rel_path_hash' => $file['rel_path_hash'],
					'remote_key'    => $file['replaced'],
				);
			}
		}

		$this->retire_objects( $retiring );
	}

	/**
	 * Keep every script of each folder on the origin and retire the objects they named.
	 * The page caches are emptied when a script was being served from the CDN: a cached
	 * page would keep naming it there.
	 *
	 * @param string[] $folders
	 */
	private function keep_folders_on_origin( array $folders ): void {
		$retiring = array();
		$served   = false;

		foreach ( array_unique( $folders ) as $folder ) {
			foreach ( $this->repository->move_folder_scripts_to_origin( $folder ) as $row ) {
				$served = $served || CdnFile::STATUS_SYNCED === $row['sync_status'];
				$key    = '' !== $row['remote_key'] ? $row['remote_key'] : ( '' !== $row['synced_hash'] ? $row['rel_path'] : '' );

				$retiring[] = array(
					'rel_path_hash' => md5( $row['rel_path'] ),
					'remote_key'    => $key,
				);
			}
		}

		$this->retire_objects( $retiring );
		if ( $served ) {
			$this->purge_page_caches();
		}
	}

	/**
	 * Put objects no row names any more on the retired list; the purge removes them after
	 * the grace period. A copy retires nothing, as in {@see self::retire_replaced()}.
	 *
	 * @param array<int,array{rel_path_hash:string,remote_key:string}> $objects
	 */
	private function retire_objects( array $objects ): void {
		$objects = array_values(
			array_filter(
				$objects,
				static function ( array $retired ): bool {
					return '' !== $retired['remote_key'];
				}
			)
		);
		if ( array() === $objects || $this->copy ) {
			return;
		}

		$this->retired->retire( $objects, current_time( 'mysql', true ) );
	}

	/** Empty the page caches. Its own method so that tests can observe it. */
	protected function purge_page_caches(): void {
		CdnLapseService::purge_page_caches();
	}

	/**
	 * Remove the objects of uploads whose commit was refused (the content moved or the row was
	 * quarantined meanwhile): they sit under a key no row names. A purge task takes each at once;
	 * where there is none (a copy, or no purge service), the key goes on the retired list and
	 * the grace purge removes it. A copy retires nothing, as in {@see self::retire_replaced()}.
	 *
	 * @param array<int,array{id:int,rel_path_hash:string,remote_key:string}> $done
	 * @param int[] $committed ids {@see CdnFilesRepository::mark_uploaded_batch()} took
	 */
	private function discard_uncommitted( array $done, array $committed ): void {
		$committed = array_flip( $committed );
		$retire    = array();
		$queued    = false;

		foreach ( $done as $file ) {
			if ( isset( $committed[ $file['id'] ] ) || '' === $file['remote_key'] ) {
				continue;
			}
			if ( null !== $this->purge && $this->purge->enqueue_path( $file['rel_path_hash'], $file['remote_key'] ) ) {
				$queued = true;
			} elseif ( ! $this->copy ) {
				$retire[] = array(
					'rel_path_hash' => $file['rel_path_hash'],
					'remote_key'    => $file['remote_key'],
				);
			}
		}

		if ( array() !== $retire ) {
			$this->retired->retire( $retire, current_time( 'mysql', true ) );
		}
		if ( $queued && null !== $this->purge ) {
			$this->purge->dispatch();
		}
	}

	/**
	 * Take back a just committed file that has an open malware finding now: a finding can turn
	 * active between the file's selection and the commit, and the new key is in no purge task.
	 * The row goes back to `modified` and its new key to the deletion queue.
	 *
	 * @param array<int,array{id:int,rel_path_hash:string}> $done
	 * @param int[] $committed ids {@see CdnFilesRepository::mark_uploaded_batch()} took; the caller
	 *                         still retires the superseded keys for them
	 */
	private function withdraw_infected( array $done, array $committed ): void {
		if ( array() === $committed ) {
			return;
		}
		$committed_set = array_flip( $committed );
		$by_hash       = array();
		foreach ( $done as $file ) {
			if ( isset( $committed_set[ $file['id'] ] ) ) {
				$by_hash[ $file['rel_path_hash'] ] = $file['id'];
			}
		}

		$queued = false;
		foreach ( $this->repository->has_open_malware( array_keys( $by_hash ) ) as $hash ) {
			if ( ! isset( $by_hash[ $hash ] ) ) {
				continue;
			}
			$key = $this->repository->quarantine_by_rel_path_hash( $hash, CdnFile::STATUS_MODIFIED );
			if ( null !== $this->purge && $this->purge->enqueue_path( $hash, $key ) ) {
				$queued = true;
			}
		}
		if ( $queued && null !== $this->purge ) {
			$this->purge->dispatch();
		}
	}

	/**
	 * Remove one expired object, unless its file points at it again (`$current` is the
	 * key the file's row names now), in which case only the entry goes.
	 *
	 * @return bool Whether the entry can go.
	 */
	private function purge_object( string $key, string $current ): bool {
		if ( $current === $key ) {
			return true;
		}

		try {
			$this->sftp->delete( $key );
		} catch ( SftpException $e ) {
			Logger::log_warning(
				'Trafficmind CDN could not remove a retired object.',
				array(
					'key'   => $key,
					'error' => $e->getMessage(),
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * The retired-object bookkeeping of one upload flush: the keys the committed rows now
	 * point at come off the list, and the keys they superseded go on it.
	 *
	 * @param array<int,array{id:int,content_hash:string,remote_key:string,remote_md5:string,rel_path_hash:string}> $done
	 * @param int[]             $committed ids {@see CdnFilesRepository::mark_uploaded_batch()} took
	 * @param array<int,string> $replaced  id => superseded key, '' when there is none
	 */
	private function retire_replaced( array $done, array $committed, array $replaced ): void {
		$committed = array_flip( $committed );
		$current   = array();
		$retiring  = array();

		foreach ( $done as $file ) {
			if ( ! isset( $committed[ $file['id'] ] ) ) {
				continue;
			}
			$current[] = array(
				'rel_path_hash' => $file['rel_path_hash'],
				'remote_key'    => $file['remote_key'],
			);
			if ( '' !== ( $replaced[ $file['id'] ] ?? '' ) ) {
				$retiring[] = array(
					'rel_path_hash' => $file['rel_path_hash'],
					'remote_key'    => $replaced[ $file['id'] ],
				);
			}
		}

		if ( ! empty( $current ) ) {
			$this->retired->reinstate( $current );
		}
		// A copy retires nothing: its purge never runs, and the old object may be the one
		// the original still serves.
		if ( ! empty( $retiring ) && ! $this->copy ) {
			$this->retired->retire( $retiring, current_time( 'mysql', true ) );
		}
	}

	/**
	 * Absolute on-disk path for an ABSPATH-relative (or already-absolute) rel_path.
	 */
	private function local_abs( string $rel_path ): string {
		return path_is_absolute( $rel_path ) ? $rel_path : ABSPATH . $rel_path;
	}

	/**
	 * Put one file on the storage at `$key`.
	 *
	 * A stylesheet does not go up byte-for-byte: {@see CdnCssRewriter} makes the
	 * references inside it absolute on the origin first, since relative ones would resolve
	 * against sibling object keys no object occupies ({@see CdnObjectKey}). It is handed
	 * the *key*, not `rel_path` — the browser resolves against where the object sits.
	 *
	 * A refusal is not a failed transfer: the stylesheet can never pass, so the push keeps
	 * it on the origin ({@see CdnOriginScripts::REASON_STYLESHEET}), where its references
	 * resolve. It is checked again only when its content changes, not retried on every run.
	 *
	 * @return string|false|null The MD5 of the bytes put on the storage (the rewritten body
	 *                           for a stylesheet, else the file's `content_hash`; '' when
	 *                           unknown), false when they are not there, null when a
	 *                           stylesheet was refused and nothing was sent.
	 *                           {@see CdnRemoteChangesService} compares the MD5 with the
	 *                           storage's own to tell this upload from an outside change.
	 */
	private function transfer( CdnFile $file, string $key ) {
		$abs  = $this->local_abs( $file->rel_path );
		$body = $this->css->rewrite_for_upload( $abs, $key );

		if ( false === $body ) {
			Logger::log_warning(
				'Durabl CDN keeps a stylesheet on the origin: its references could not be rewritten.',
				array( 'rel_path' => $file->rel_path )
			);

			return null;
		}

		try {
			if ( null === $body ) {
				$this->sftp->upload( $abs, $key );
			} else {
				$this->sftp->upload_contents( $key, $body );
			}
		} catch ( SftpConnectException | SftpAuthException $e ) {
			// The session was lost and a new one could not be opened: the run ends here.
			$this->abort       = $e instanceof SftpAuthException ? self::ABORT_AUTH : self::ABORT_CONNECT;
			$this->abort_error = $e->getMessage();

			return false;
		} catch ( SftpException $e ) {
			// The server's status alone: the message also names the file, whose path may hold the phrase.
			if ( false !== stripos( $e->server_error(), self::STORAGE_FULL ) ) {
				$this->abort = self::ABORT_FULL;
			}
			Logger::log_warning(
				'Trafficmind CDN upload failed for a file.',
				array(
					'rel_path' => $file->rel_path,
					'error'    => $e->getMessage(),
				)
			);

			return false;
		}

		return null === $body ? $file->content_hash : md5( $body );
	}

	/**
	 * The object key this upload supersedes, or '' when there is nothing to retire.
	 *
	 * A changed file lands beside its predecessor rather than on top of it
	 * ({@see CdnObjectKey}) — that is what busts every cache, and why the old object has
	 * to be retired or the storage keeps every version of every file forever.
	 *
	 * `remote_key` is empty both for a row never uploaded and for one uploaded before keys
	 * were versioned; `synced_hash` tells them apart, and only the latter has an object,
	 * at the legacy layout's plain `rel_path`. Without that test every first upload would
	 * pay an `sftp->delete()` — a network stat — for an object that cannot exist.
	 */
	private function replaced_key( CdnFile $file, string $new_key ): string {
		if ( '' === $file->remote_key && '' === $file->synced_hash ) {
			return '';
		}

		$previous = '' !== $file->remote_key ? $file->remote_key : $file->rel_path;

		return $previous === $new_key ? '' : $previous;
	}

	private function finish(): void {
		if ( ! empty( $this->live['storage_full'] ) ) {
			$this->fail_storage_full();
			return;
		}

		$status = $this->status();
		// A failed transfer keeps its pending/deleted status and is skipped for the rest of
		// this run (the cursor moved past it), so "complete" would hide unsynced files.
		// A fresh refresh (cursor back to 0) retries whatever stayed pending.
		$status['state']      = ( (int) ( $status['failed'] ?? 0 ) > 0 )
			? self::STATE_PARTIAL
			: self::STATE_COMPLETE;
		$status['phase']      = self::PHASE_DONE;
		$status['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->write_status( $status );
		$this->clear_checkpoint();
		$this->clear_watchdog();

		// Changeset fully pushed — ask the platform to refresh from the storage, and check
		// back once the data centers had time to: only then do the uploads go `synced`.
		// Best-effort: a failure degrades to null and never reopens a finished sync. A run
		// that uploaded, deleted and purged nothing changed nothing the edge serves.
		if ( (int) ( $status['uploaded'] ?? 0 ) + (int) ( $status['deleted'] ?? 0 ) + (int) ( $status['purged'] ?? 0 ) > 0 ) {
			$this->confirmation->request_refresh();
			CdnEdgeConfirmation::schedule( CdnEdgeConfirmation::FIRST_CHECK_DELAY );
		}

		do_action( self::SYNC_COMPLETE_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * Abort the run: log the technical detail, show the operator a curated line.
	 *
	 * The split is deliberate. `$detail` is developer-facing and may be anything a
	 * `\Throwable` carried (a server path, a phpseclib internal), so it only ever reaches
	 * the log; the status transient the Control tab polls carries `$message`, always one
	 * of this class's own translated strings ({@see self::generic_failure()} by default).
	 */
	private function fail( string $detail, string $message = '' ): void {
		$status               = $this->status();
		$status['state']      = self::STATE_ERROR;
		$status['message']    = '' !== $message ? $message : self::generic_failure();
		$status['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->write_status( $status );
		$this->clear_checkpoint();
		$this->clear_watchdog();
		Logger::log_warning( 'Durabl CDN sync failed.', array( 'error' => $detail ) );
	}

	/**
	 * The only message shown for a failure the run cannot describe in the
	 * operator's terms. Kept behind a method rather than a constant because
	 * `__()` cannot run at constant-definition time.
	 */
	private static function generic_failure(): string {
		return __( 'The refresh could not be completed. Please try again.', 'durabl' );
	}

	/**
	 * Accumulate per-step counters into the running status.
	 */
	private function bump( string $phase, int $uploaded, int $deleted, int $failed ): void {
		$status               = $this->status();
		$status['phase']      = $phase;
		$status['uploaded']  += $uploaded;
		$status['deleted']   += $deleted;
		$status['failed']    += $failed;
		$status['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->write_status( $status );
	}

	/**
	 * Persist the status transient and return it (for chaining).
	 *
	 * @param array<string,mixed> $status
	 * @return array<string,mixed>
	 */
	private function write_status( array $status ): array {
		$ttl = self::STATE_RUNNING === $status['state'] ? self::RUNNING_STATUS_TTL : self::STATUS_TTL;
		set_site_transient( self::TRANSIENT_STATUS, $status, $ttl );
		return $status;
	}

	/**
	 * Build a zeroed status array for the given state.
	 *
	 * @return array<string,mixed>
	 */
	private function fresh_status( string $state, string $message = '' ): array {
		$now = gmdate( 'Y-m-d H:i:s' );
		return array(
			'state'      => $state,
			'phase'      => self::STATE_RUNNING === $state ? self::PHASE_UPLOADS : self::PHASE_DONE,
			'uploaded'   => 0,
			'deleted'    => 0,
			'purged'     => 0,
			'failed'     => 0,
			'message'    => $message,
			'started_at' => $now,
			'updated_at' => $now,
		);
	}

	private function schedule_watchdog(): void {
		wp_clear_scheduled_hook( CronRegistry::CDN_SYNC_WATCHDOG );
		wp_schedule_single_event( time() + self::WATCHDOG_INTERVAL, CronRegistry::CDN_SYNC_WATCHDOG );
	}

	private function clear_watchdog(): void {
		wp_clear_scheduled_hook( CronRegistry::CDN_SYNC_WATCHDOG );
	}

	/**
	 * The run's start as the `updated_at` bound of "failed during this run", or null for a
	 * checkpoint an earlier build wrote, which carries no start.
	 */
	private function failed_since(): ?string {
		$started = (int) ( $this->live['started'] ?? 0 );

		return $started > 0 ? gmdate( 'Y-m-d H:i:s', $started ) : null;
	}

	/**
	 * Persist the checkpoint of a step that moved the run, `$changes` merged over it:
	 * stamped as progress, its failure counter reset ({@see SteppedJob::advance()}) and
	 * no file in flight. Autoload off.
	 *
	 * @param array<string,mixed> $changes
	 */
	private function save_progress( array $changes ): void {
		$checkpoint                  = array_merge( $this->live, $changes );
		$checkpoint['progressed_at'] = time();
		$checkpoint['failures']      = 0;
		unset( $checkpoint['inflight'] );
		if ( $this->in_step ) {
			$checkpoint['open'] = true;
		}

		NetworkOptions::update( self::OPTION_CHECKPOINT, $checkpoint, false );
		$this->live = $checkpoint;
	}

	/**
	 * Load the resume cursor, or null when no sync is armed. `mode`/`remaining`/
	 * `retry_exhausted` fall back to a manual `full` run for a checkpoint written before
	 * those fields existed, and a missing `progressed_at` reads as progress made now, so an
	 * upgrade mid-run resumes it ({@see SteppedJob::stamp_legacy_state()} then stores it).
	 *
	 * @return array{phase:string,cursor:int,mode:string,remaining:int,retry_exhausted:bool,run:string,started:int,progressed_at:int,failures:int,dispatched_at?:int,inflight?:int,open?:bool,auth_waits?:int,storage_full?:bool}|null
	 */
	private function load_checkpoint(): ?array {
		$checkpoint = NetworkOptions::get( self::OPTION_CHECKPOINT, null );
		if ( ! is_array( $checkpoint ) || ! isset( $checkpoint['phase'], $checkpoint['cursor'] ) ) {
			return null;
		}

		$state = array(
			'phase'           => (string) $checkpoint['phase'],
			'cursor'          => (int) $checkpoint['cursor'],
			'mode'            => isset( $checkpoint['mode'] ) ? (string) $checkpoint['mode'] : self::MODE_FULL,
			'remaining'       => isset( $checkpoint['remaining'] ) ? (int) $checkpoint['remaining'] : 0,
			'retry_exhausted' => isset( $checkpoint['retry_exhausted'] ) ? (bool) $checkpoint['retry_exhausted'] : true,
			'run'             => isset( $checkpoint['run'] ) ? (string) $checkpoint['run'] : '',
			'started'         => isset( $checkpoint['started'] ) ? (int) $checkpoint['started'] : 0,
			'progressed_at'   => isset( $checkpoint['progressed_at'] ) ? (int) $checkpoint['progressed_at'] : time(),
			'failures'        => (int) ( $checkpoint['failures'] ?? 0 ),
		);
		if ( isset( $checkpoint['dispatched_at'] ) ) {
			$state['dispatched_at'] = (int) $checkpoint['dispatched_at'];
		}
		if ( ! empty( $checkpoint['open'] ) ) {
			$state['open'] = true;
		}
		if ( ! empty( $checkpoint['auth_waits'] ) ) {
			$state['auth_waits'] = (int) $checkpoint['auth_waits'];
		}
		if ( ! empty( $checkpoint['inflight'] ) ) {
			$state['inflight'] = (int) $checkpoint['inflight'];
		}
		if ( ! empty( $checkpoint['storage_full'] ) ) {
			$state['storage_full'] = true;
		}

		return $state;
	}

	private function clear_checkpoint(): void {
		NetworkOptions::delete( self::OPTION_CHECKPOINT );
	}
}
