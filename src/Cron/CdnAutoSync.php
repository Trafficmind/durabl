<?php

namespace Durabl\Plugin\Cron;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Repository\CdnFilesRepository;
use Durabl\Plugin\Service\CdnFileTrackingService;
use Durabl\Plugin\Service\CdnService;
use Durabl\Plugin\Service\CdnSettingsService;
use Durabl\Plugin\Service\CdnSyncService;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Interval-driven auto-upload for the CDN ("Automatic synchronization" on the
 * Settings tab). When delivery + `auto_sync_enabled` are on, a recurring tick runs a scan
 * and, once it drains, pushes the resulting changeset to the CDN storage — the
 * unattended equivalent of pressing "Scan files" then "Refresh" by hand.
 *
 * **Why a self-rescheduling single event rather than a named WP-Cron schedule.**
 * The cadence (`auto_upload_interval`) is operator-configurable to any value in
 * `[900, 86400]s`, so there is no fixed schedule to register; each tick books the
 * next one `interval` seconds out ({@see self::schedule_next()}), and a config
 * change re-books through {@see self::reschedule()}.
 *
 * **Why the scan → push chain goes through a hook, not a direct call.** Scan and
 * push are both stepped background jobs — the tick cannot run them inline (a large
 * library would blow `max_execution_time`). So the tick only *arms* the scan and
 * leaves a one-shot flag; when the scan drains it fires
 * {@see CdnFileTrackingService::SCAN_COMPLETE_HOOK}, and {@see self::on_scan_complete()}
 * consumes the flag and arms the push. The flag is what keeps a manual "Scan files"
 * run (same hook) from triggering an unwanted push — only a tick sets it. A scan that
 * *fails* never reaches that hook, so it fires {@see CdnFileTrackingService::SCAN_FAILED_HOOK}
 * instead and {@see self::on_scan_failed()} drops the flag — otherwise a push armed by a
 * failed auto scan would leak onto the next (possibly manual) scan.
 *
 * **The re-transfer cycle** is a second, independent tick ({@see self::RETRANSFER_HOOK})
 * on its own cadence (`retransfer_cycle_interval`). Where the main tick does the
 * full scan → push, this one just re-attempts files stuck in `failed`, bounded to
 * `retransfer_cycle_limit` per cycle ({@see CdnSyncService::start_retransfer()}) —
 * a frequent, cheap retry so a transient SFTP hiccup does not wait out the whole
 * (hourly) auto-upload interval to clear.
 *
 * **It self-suspends when there is nothing to retry.** The re-transfer tick only
 * re-books itself while files are actually stuck in `failed` *and still have retry
 * budget* — a file that keeps failing drops out of the set after
 * {@see CdnFilesRepository::MAX_SYNC_ATTEMPTS} attempts, so a permanently
 * un-syncable file (too large, bad permissions) can never keep the cycle alive.
 * Once the retryable count hits zero the cadence lapses instead of firing a no-op
 * (and re-uploading the stuck file) every interval forever.
 * It is re-armed ({@see self::arm_retransfer()}) from the sync-complete listener
 * ({@see self::on_sync_complete()}) — after a push *finishes*, when its failures
 * are already recorded — and only if the run actually left files `failed`. Arming
 * off the push outcome (not off arming the scan) is what stops it being re-booked
 * every clean auto run. A failure from a *manual* Refresh is picked up the same
 * way (that push fires the same completion hook).
 */
class CdnAutoSync {

	/** Recurring auto-sync tick (full scan → push). Booked as a self-rescheduling single event. */
	public const TICK_HOOK = DURABL_PREFIX . 'cdn_auto_sync_tick';

	/** Recurring re-transfer tick (bounded retry of `failed` files). Self-rescheduling single event. */
	public const RETRANSFER_HOOK = DURABL_PREFIX . 'cdn_retransfer_tick';

	/**
	 * One-shot handshake between the tick and the scan-complete listener: set when
	 * a tick arms a scan, consumed when that scan drains. Autoload off — only
	 * touched around an in-flight auto run.
	 */
	public const OPTION_SYNC_PENDING = DURABL_PREFIX . 'cdn_auto_sync_pending';

	/** Value of {@see self::OPTION_SYNC_PENDING} for a scan armed by {@see self::start_initial_sync()}: it pushes with auto-sync off. */
	private const PENDING_INITIAL = 2;

	/**
	 * Set by {@see self::request_push_now()} while a push is running: another pass starts
	 * when that one ends ({@see self::on_sync_complete()}). Autoload off.
	 */
	public const OPTION_PUSH_PENDING = DURABL_PREFIX . 'cdn_push_pending';

	/** Serialises one auto-sync cycle across the blogs of a network. */
	private const CYCLE_LOCK_NAME = 'cdn_auto_sync_cycle';

	/**
	 * Seconds a tick waits for the cycle lock. Short on purpose: the holder only arms a
	 * scan, and a tick that cannot get in has nothing useful left to do — the cycle it
	 * would have started is the one already being started.
	 */
	private const CYCLE_LOCK_TIMEOUT_SECONDS = 5;

	/** @var CdnSettingsService */
	private $settings;
	/** @var CdnFileTrackingService */
	private $tracking;
	/** @var CdnSyncService */
	private $sync;
	/** @var CdnFilesRepository */
	private $repository;

	public function __construct(
		CdnSettingsService $settings,
		CdnFileTrackingService $tracking,
		CdnSyncService $sync,
		CdnFilesRepository $repository
	) {
		$this->settings   = $settings;
		$this->tracking   = $tracking;
		$this->sync       = $sync;
		$this->repository = $repository;
	}

	/**
	 * Re-book the tick to match the current config: clears any queued tick, then
	 * books the next one when auto-sync is active. Idempotent — safe to call on
	 * every config change and on plugin (re)activation. Also drops a stale pending
	 * flag so a handshake left over from a previous cadence never fires a push.
	 *
	 * The re-transfer cycle is only re-booked here when files are actually stuck in
	 * `failed`; with a clean state it stays dormant (it self-suspends — see the
	 * class docblock) until an auto push produces a failure.
	 */
	public function reschedule(): void {
		$this->unschedule();
		if ( $this->is_active() ) {
			$this->schedule_next();
			if ( $this->has_failed() ) {
				$this->schedule_next_retransfer();
			}
		}
	}

	/**
	 * Bring the next auto-sync tick forward to now, for when something outside the cadence
	 * has already established that files changed
	 * ({@see CdnFileTrackingService::FILES_INVALIDATED_HOOK} — an install or update
	 * landed). The scan → push chain is the ordinary one; only its timing moves. Without
	 * it the new bytes wait out `auto_upload_interval` — an hour by default — with every
	 * affected asset served from the origin meanwhile.
	 *
	 * The queued tick is cleared rather than a second one booked beside it:
	 * `wp_schedule_single_event()` drops a duplicate of the same hook booked within ten
	 * minutes, so on a short interval "book one now" would silently do nothing. The
	 * cadence survives — {@see self::run_tick()} books the next one before doing any work.
	 * No-op while auto-sync is off; the invalidation alone keeps the public side correct.
	 */
	public function arm_now(): void {
		if ( ! $this->is_active() ) {
			return;
		}

		wp_clear_scheduled_hook( self::TICK_HOOK );
		wp_schedule_single_event( time(), self::TICK_HOOK );
	}

	/**
	 * Start the first synchronisation (scan, then push) right away, whether or not
	 * `auto_sync_enabled` is on: Enable CDN and a subscription restore call it so the
	 * files reach the storage without a manual Scan or Refresh. Runs the same arming as
	 * {@see self::run_tick()} under the same cycle lock, but flags the push as an initial
	 * one ({@see self::PENDING_INITIAL}), which {@see self::on_scan_complete()} honours with
	 * auto-sync off.
	 *
	 * While a scan or a push is already running nothing new is started: with auto-sync on
	 * the tick is brought forward ({@see self::arm_now()}); with it off, a running scan is
	 * flagged to push when it ends, and a running push leaves a request for one more pass.
	 *
	 * @throws \Throwable When the scan cannot be armed; the pending flag is dropped first.
	 */
	public function start_initial_sync(): void {
		NamedLock::with_network(
			self::CYCLE_LOCK_NAME,
			self::CYCLE_LOCK_TIMEOUT_SECONDS,
			function (): void {
				if ( $this->is_busy() ) {
					if ( $this->is_active() ) {
						$this->arm_now();
					} elseif ( CdnFileTrackingService::SCAN_STATE_RUNNING === $this->tracking->scan_status()['state'] ) {
						NetworkOptions::update( self::OPTION_SYNC_PENDING, self::PENDING_INITIAL, false );
					} else {
						$this->request_push_now();
					}
					return;
				}

				NetworkOptions::update( self::OPTION_SYNC_PENDING, self::PENDING_INITIAL, false );
				try {
					$status = $this->tracking->start_scan();
				} catch ( \Throwable $e ) {
					NetworkOptions::delete( self::OPTION_SYNC_PENDING );
					throw $e;
				}

				if ( CdnFileTrackingService::SCAN_STATE_RUNNING !== $status['state'] ) {
					NetworkOptions::delete( self::OPTION_SYNC_PENDING );
				}
			}
		);
	}

	/**
	 * Push the changeset now, outside the cadence, for a change that must reach the storage
	 * promptly (a file quarantined by the scanner). Starts a pass when no push is running;
	 * while one is, leaves {@see self::OPTION_PUSH_PENDING}, which the end of that pass
	 * turns into a new one — the running pass may already be past the changed row. No-op
	 * while the CDN is unavailable or off: the push gate would refuse the pass anyway.
	 */
	public function request_push_now(): void {
		if ( ! CdnService::available() || ! $this->settings->is_enabled() ) {
			return;
		}

		if ( CdnSyncService::STATE_RUNNING === $this->sync->status()['state'] ) {
			NetworkOptions::update( self::OPTION_PUSH_PENDING, 1, false );
			return;
		}

		$this->sync->start( false );
	}

	/** Clear both queued ticks and any pending handshake. Used on teardown / disable. */
	public function unschedule(): void {
		wp_clear_scheduled_hook( self::TICK_HOOK );
		wp_clear_scheduled_hook( self::RETRANSFER_HOOK );
		NetworkOptions::delete( self::OPTION_SYNC_PENDING );
	}

	/**
	 * Tick handler (WP-Cron). Keeps the cadence going and, unless a scan/push is
	 * already in flight, arms a scan whose completion will chain into a push.
	 */
	public function run_tick(): void {
		if ( ! $this->is_active() ) {
			// Toggled off / delivery disabled since this tick was booked — let the
			// cadence lapse (a re-enable re-books it via reschedule()).
			return;
		}

		// Book the next tick first, so a failure in the body never stalls the cadence.
		$this->schedule_next();

		// One cycle per network, not per blog. Every blog books a tick of its own — WP-Cron
		// is per blog and there is no network cron — so without this the first tick of the
		// hour starts a run and the next N-1 stack more work onto the same table and the
		// same storage. `is_busy()` alone does not close it: two ticks firing in the same
		// second both read "idle" before either has armed anything.
		//
		// A refused lock means another blog is arming the same cycle right now, which is
		// the outcome we want — the tick simply ends. The cadence is already booked above.
		NamedLock::with_network(
			self::CYCLE_LOCK_NAME,
			self::CYCLE_LOCK_TIMEOUT_SECONDS,
			function (): void {
				if ( $this->is_busy() ) {
					// A scan or push from a previous cycle is still running — skip this one
					// rather than stacking work, but keep a run whose step was lost moving.
					$this->tracking->supervise_scan();
					$this->sync->supervise();
					return;
				}

				// Flag the push before arming the scan: the scan-complete hook may fire
				// before this callback returns on a tiny library.
				NetworkOptions::update( self::OPTION_SYNC_PENDING, 1, false );
				try {
					$status = $this->tracking->start_scan();
				} catch ( \Throwable $e ) {
					NetworkOptions::delete( self::OPTION_SYNC_PENDING );
					throw $e;
				}

				// A scan that did not start leaves no hook to consume the flag, and the next
				// scan that completes — a manual one included — would push off it. A scan that
				// already settled has consumed or dropped it, so clearing is safe either way.
				if ( CdnFileTrackingService::SCAN_STATE_RUNNING !== $status['state'] ) {
					NetworkOptions::delete( self::OPTION_SYNC_PENDING );
				}
			}
		);
	}

	/**
	 * Re-transfer tick handler (WP-Cron). Arms a bounded retry of files stuck in
	 * `failed` — up to `retransfer_cycle_limit` this cycle — and keeps its own
	 * cadence going only while there is something to retry.
	 *
	 * `has_failed()` is the primary gate, checked *before* the busy check: with
	 * nothing stuck the cycle lapses even if a scan/push happens to be running this
	 * instant, so it can never keep itself alive on the back of an unrelated auto
	 * run (the bug where, with matching 60s cadences, every retransfer tick landed
	 * mid-scan and re-booked itself forever). A push that later produces a failure
	 * re-arms the cycle from {@see self::on_sync_complete()}.
	 */
	public function run_retransfer_tick(): void {
		if ( ! $this->is_active() ) {
			// Toggled off / delivery disabled since this tick was booked — let the
			// cadence lapse (a re-enable re-books it via reschedule()).
			return;
		}

		if ( ! $this->has_failed() ) {
			// Nothing stuck → let the cycle lapse instead of ticking forever, even if
			// something is running right now. on_sync_complete() re-arms it if a push
			// produces a failure.
			return;
		}

		// There is something to retry → keep the fast cadence going.
		$this->schedule_next_retransfer();

		// Same shared cycle as run_tick() — one cdn_files table, one checkpoint, one
		// storage per network — so the same check-then-act race applies: two blogs'
		// retransfer ticks (or a retransfer tick and a scan tick) could both read
		// is_busy()==false and both start work on the same cycle. Reuse the cycle
		// lock rather than a dedicated one so a retransfer and a scan/push can never
		// race each other either.
		NamedLock::with_network(
			self::CYCLE_LOCK_NAME,
			self::CYCLE_LOCK_TIMEOUT_SECONDS,
			function (): void {
				if ( $this->is_busy() ) {
					// A scan or push is running — don't stack a retry on it; the next
					// cycle (or the running push, which also re-attempts `failed`)
					// picks it up.
					return;
				}

				$limit = (int) $this->settings->get_config()['retransfer_cycle_limit'];
				$this->sync->start_retransfer( $limit );
			}
		);
	}

	/**
	 * Scan-complete listener ({@see CdnFileTrackingService::SCAN_COMPLETE_HOOK}).
	 * Arms the CDN push only when this scan was the one a tick armed (the pending
	 * flag) and auto-sync is still active. Passes `retry_exhausted = false` so the
	 * automatic push skips files past the attempt cap. {@see CdnSyncService::start()}
	 * handles the "nothing indexed" / "SFTP unconfigured" cases as no-ops, and its
	 * finish asks the platform to refresh from the storage.
	 */
	public function on_scan_complete(): void {
		$pending = $this->consume_sync_pending();
		if ( 0 === $pending ) {
			return; // a manual scan, or no auto run in flight.
		}
		if ( self::PENDING_INITIAL === $pending ? ! $this->settings->is_enabled() : ! $this->is_active() ) {
			return; // CDN (initial run) or auto-sync (tick run) switched off while the scan was running.
		}
		// Automatic push: skip files that have already exhausted their upload
		// attempts so a permanently un-syncable file is not re-uploaded every tick.
		// A manual "Refresh" ({@see CdnController}) calls start() without this and
		// still re-attempts them.
		$this->sync->start( false );
	}

	/**
	 * Scan-failed listener ({@see CdnFileTrackingService::SCAN_FAILED_HOOK}). A scan
	 * that errors never fires SCAN_COMPLETE_HOOK, so {@see self::on_scan_complete()}
	 * never runs to consume the pending flag a tick set before arming it. Drop the
	 * flag here, otherwise it lingers and the next scan that *does* complete —
	 * including a manual "Scan files" run — would consume it and fire an unwanted
	 * push, breaking the invariant that only a tick triggers a push.
	 */
	public function on_scan_failed(): void {
		NetworkOptions::delete( self::OPTION_SYNC_PENDING );
	}

	/**
	 * Sync-complete listener ({@see CdnSyncService::SYNC_COMPLETE_HOOK}). A push
	 * (auto or manual) just finished; if it left files in `failed`, wake the
	 * self-suspending re-transfer cycle so those get a fast retry. A clean finish
	 * arms nothing — this is what keeps the cycle from being re-booked every auto
	 * run when there is nothing stuck. No-op while auto-sync is off.
	 */
	public function on_sync_complete(): void {
		// A push requested while this one ran starts now. `start()` refuses by itself while
		// the CDN gate is closed, so a stale flag never moves a file.
		if ( ! empty( NetworkOptions::get( self::OPTION_PUSH_PENDING, 0 ) ) ) {
			NetworkOptions::delete( self::OPTION_PUSH_PENDING );
			$this->sync->start( false );
		}

		if ( ! $this->is_active() ) {
			return;
		}
		$this->arm_retransfer();
	}

	/**
	 * Scheduling snapshot for the Control tab: whether interval auto-sync is
	 * active and the UTC unix timestamps of the next auto-upload tick and the next
	 * re-transfer cycle (each null when none is booked — e.g. auto-sync off, or the
	 * moment between a tick firing and it re-booking). Read-only.
	 *
	 * @return array{enabled:bool, next_run:int|null, next_retransfer:int|null}
	 */
	public function schedule_info(): array {
		$next       = wp_next_scheduled( self::TICK_HOOK );
		$next_retry = wp_next_scheduled( self::RETRANSFER_HOOK );

		return array(
			'enabled'         => $this->is_active(),
			'next_run'        => false === $next ? null : (int) $next,
			'next_retransfer' => false === $next_retry ? null : (int) $next_retry,
		);
	}

	/**
	 * Whether the cadence should keep running: delivery and the auto-sync toggle both on.
	 *
	 * Both answers are the network's, whichever blog's cron fired — this tick arms a scan
	 * and a push that act for the whole installation (one file table, one storage, one
	 * shared tree), and the flags they read are network options
	 * ({@see CdnSettingsService::OPTION_ENABLED}).
	 */
	private function is_active(): bool {
		return $this->settings->is_enabled()
			&& ! empty( $this->settings->get_config()['auto_sync_enabled'] );
	}

	/** Whether a scan or a push is currently running (don't stack a new cycle on it). */
	private function is_busy(): bool {
		return CdnFileTrackingService::SCAN_STATE_RUNNING === $this->tracking->scan_status()['state']
			|| CdnSyncService::STATE_RUNNING === $this->sync->status()['state'];
	}

	/** Book the next tick `auto_upload_interval` seconds out. */
	private function schedule_next(): void {
		$interval = (int) $this->settings->get_config()['auto_upload_interval'];
		wp_schedule_single_event( time() + $interval, self::TICK_HOOK );
	}

	/** Book the next re-transfer cycle `retransfer_cycle_interval` seconds out. */
	private function schedule_next_retransfer(): void {
		$interval = (int) $this->settings->get_config()['retransfer_cycle_interval'];
		wp_schedule_single_event( time() + $interval, self::RETRANSFER_HOOK );
	}

	/**
	 * Wake the self-suspending re-transfer cycle — but only when there is actually
	 * something stuck to retry. No-op when nothing is `failed` (so a clean sync
	 * never re-books it) and when a cycle is already booked (idempotent, so it
	 * never stacks duplicate ticks). Together with the `has_failed()` gate in
	 * {@see self::run_retransfer_tick()}, this is what makes the cycle appear only
	 * while it can do work and lapse otherwise.
	 */
	private function arm_retransfer(): void {
		if ( ! $this->has_failed() ) {
			return;
		}
		if ( false === wp_next_scheduled( self::RETRANSFER_HOOK ) ) {
			$this->schedule_next_retransfer();
		}
	}

	/**
	 * Whether any `failed` file still has retry budget left (worth running a cycle).
	 * `count_failed()` already excludes files that exhausted
	 * {@see CdnFilesRepository::MAX_SYNC_ATTEMPTS}, so a permanently stuck file does
	 * not keep this true (and the cycle alive) forever.
	 */
	private function has_failed(): bool {
		return $this->repository->count_failed() > 0;
	}

	/**
	 * Read-and-clear the pending-push flag. Non-zero only when a tick or an initial sync
	 * armed the scan that just finished, so a manual "Scan files" run never triggers a push.
	 *
	 * @return int 0 for none, 1 for a tick, {@see self::PENDING_INITIAL} for an initial sync.
	 */
	private function consume_sync_pending(): int {
		$pending = (int) NetworkOptions::get( self::OPTION_SYNC_PENDING, 0 );
		if ( 0 === $pending ) {
			return 0;
		}
		NetworkOptions::delete( self::OPTION_SYNC_PENDING );
		return $pending;
	}
}
