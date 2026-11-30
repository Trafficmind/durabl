<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\BackgroundStep;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * The step contract shared by the network's resumable background jobs: the two
 * Tools → Database storage measurements ({@see SteppedStorageJob}), the CDN scan
 * ({@see CdnBackgroundScanService}) and the CDN push ({@see CdnSyncService}).
 *
 * **One step at a time.** A run is a checkpoint ({@see self::state_option()}) advanced
 * by steps that each work for a bounded time ({@see self::deadline()}), store the
 * checkpoint and dispatch the next one until the subclass reports the run finished.
 * Every step runs under a network lock ({@see self::lock_name()}), so a supervisor
 * dispatching a step that is already on its way never yields two steps at once.
 *
 * **A step travels like a loopback** ({@see BackgroundStep::dispatch()}): a signed,
 * fire-and-forget self-request to `admin-ajax.php`, aimed at the webserver directly
 * before the public domain, so the chain does not depend on `spawn_cron()` reaching the
 * site through a CDN, an edge WAF or hairpin NAT. Where no loopback works, the step is a
 * WP-Cron event ({@see self::step_hook()}), booked without arguments so a pending one is
 * never doubled.
 *
 * **Self-healing.** A step that was dispatched but never ran is dispatched again by
 * {@see self::keep_running()}; a run no step has advanced for {@see self::STALL_SECONDS}
 * is abandoned, and so is one whose step failed {@see self::MAX_FAILED_STEPS} times in a
 * row. What abandoning means is the subclass's ({@see self::abandon()}).
 */
abstract class SteppedJob {

	/** {@see self::abandon()}: no step has advanced the run for {@see self::STALL_SECONDS}. */
	protected const ABANDON_STALLED = 'stalled';

	/** {@see self::abandon()}: {@see self::MAX_FAILED_STEPS} steps in a row did not complete. */
	protected const ABANDON_FAILED = 'failed';

	/**
	 * A run with no progress for this long is abandoned.
	 *
	 * Long on purpose: a checkpoint can always resume, so a run that merely waits for
	 * its next step — a host on `DISABLE_WP_CRON` with a system cron every half hour,
	 * a quiet site whose WP-Cron fires on the next visit — is dispatched again, never
	 * discarded. Only a run that no cron has advanced for hours (cron dead, the
	 * install moved) is let go, so the screen cannot show it running for good.
	 */
	protected const STALL_SECONDS = 6 * HOUR_IN_SECONDS;

	/**
	 * Consecutive failed steps after which a run is abandoned rather than retried. A step
	 * that PHP ended on a fatal error (a memory or time limit) counts as failed too.
	 */
	protected const MAX_FAILED_STEPS = 3;

	/**
	 * How long a step waits for the lock. The supervisors ({@see self::keep_running()},
	 * {@see self::expire_stalled_locked()}) hold it briefly and never wait, so a step that
	 * lands on such a hold gets it within this time instead of exiting without booking its
	 * successor, which would stall the run until the next supervisor dispatches it again.
	 */
	protected const STEP_LOCK_WAIT_SECONDS = 3;

	/** Wall-clock bounds of one step, in seconds — see {@see self::step_budget()}. */
	protected const MIN_STEP_SECONDS = BackgroundStep::MIN_SECONDS;
	protected const MAX_STEP_SECONDS = BackgroundStep::MAX_SECONDS;

	/**
	 * A run whose last progress or dispatch is older than this, with the lock free, lost
	 * its step: three times the longest step, so a slow step is never mistaken for one.
	 */
	protected const STEP_STALE_SECONDS = 3 * self::MAX_STEP_SECONDS;

	/**
	 * Test seam: replaces {@see self::step_budget()}, in seconds.
	 *
	 * @var float|null
	 */
	protected $budget_override;

	/** Network lock serialising the start of a run and every step. */
	abstract protected static function lock_name(): string;

	/** The option holding the checkpoint of the run in progress; absent while idle. */
	abstract protected static function state_option(): string;

	/** The WP-Cron fallback of one step. */
	abstract protected static function step_hook(): string;

	/** The `admin-ajax.php` action of one step dispatched over the loopback. */
	abstract protected static function step_action(): string;

	/** The tag the job's log lines open with. */
	abstract protected static function log_tag(): string;

	/**
	 * Advance the run by one step: work until the step's budget is spent, then store the
	 * checkpoint with `failures` reset to 0 and `progressed_at` stamped, or finish the run
	 * and drop the checkpoint. Called under the lock, with this attempt already counted
	 * in `$state['failures']`.
	 *
	 * @param array<string,mixed> $state {@see self::state()}
	 * @return bool Whether the run needs another step.
	 */
	abstract protected function advance( array $state ): bool;

	/**
	 * The stored checkpoint, or null while idle (or when the row is not one this job
	 * wrote). Carries `progressed_at` and, once counted, `failures` and `dispatched_at`.
	 *
	 * @return array<string,mixed>|null
	 */
	abstract protected function state(): ?array;

	/**
	 * One step of the run in progress. The step waits up to
	 * {@see self::STEP_LOCK_WAIT_SECONDS} for the lock, since a supervisor may hold it for
	 * a moment. A step that still finds the lock held exits: another step is working right
	 * now, and it books the next one itself.
	 *
	 * The attempt is counted in the checkpoint before the work starts: a step that PHP
	 * ends on a fatal error reaches no `catch`, and the counter is what stops such a step
	 * from being dispatched again at the same cursor until the run stalls. A step that
	 * stores progress resets the counter ({@see self::advance()}).
	 */
	public function step(): void {
		$more = $this->locked(
			function (): bool {
				NetworkOptions::unprime( static::state_option() );
				$state = $this->state();
				if ( null === $state ) {
					return false;
				}

				$failures = (int) ( $state['failures'] ?? 0 );
				if ( $failures >= self::MAX_FAILED_STEPS ) {
					Logger::log_warning(
						'[' . static::log_tag() . '] Step did not complete; run abandoned.',
						array(
							'run_id' => $state['run'] ?? '',
							'count'  => $failures,
						)
					);
					$this->abandon( $state, self::ABANDON_FAILED );

					return false;
				}
				$state['failures'] = $failures + 1;
				NetworkOptions::update( static::state_option(), $state, false );

				try {
					return $this->advance( $state );
				} catch ( \Throwable $e ) {
					return $this->record_failed_step( $state, $e );
				}
			},
			self::STEP_LOCK_WAIT_SECONDS
		);

		if ( true === $more ) {
			static::dispatch_step();
		}
	}

	/** Whether a run is in progress. */
	protected function running(): bool {
		return null !== $this->state();
	}

	/**
	 * End a run that cannot go on. By default the checkpoint is dropped and the last
	 * finished result stays; a job with more to unwind (a status to settle, a temporary
	 * file, listeners to tell) overrides it. Called under the lock.
	 *
	 * @param array<string,mixed> $state  The checkpoint of the run being abandoned.
	 * @param string              $reason {@see self::ABANDON_STALLED} or {@see self::ABANDON_FAILED}.
	 */
	protected function abandon( array $state, string $reason ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the arguments are for the overrides.
		NetworkOptions::delete( static::state_option() );
	}

	/**
	 * A failed step: the checkpoint is untouched, so the next step retries from it, up
	 * to {@see self::MAX_FAILED_STEPS} in a row; then the run is abandoned, since a
	 * failure that repeats would otherwise loop for good.
	 *
	 * @param array<string,mixed> $state The checkpoint with this attempt already counted.
	 * @return bool Whether to book another step.
	 */
	private function record_failed_step( array $state, \Throwable $e ): bool {
		$failures = (int) ( $state['failures'] ?? 0 );

		Logger::log_error(
			'[' . static::log_tag() . '] Step failed.',
			array(
				'run_id' => $state['run'] ?? '',
				// Class + message, so a fatal such as a missing Composer package stays
				// diagnosable from the log alone.
				'error'  => get_class( $e ) . ': ' . $e->getMessage(),
				'count'  => $failures,
			)
		);

		if ( $failures >= self::MAX_FAILED_STEPS ) {
			$this->abandon( $state, self::ABANDON_FAILED );

			return false;
		}

		$state['failures'] = $failures;
		NetworkOptions::update( static::state_option(), $state, false );

		return true;
	}

	/**
	 * Give a checkpoint an earlier build wrote (no `progressed_at`) the stamp it lacks,
	 * once. Read without one it counts as progress made now on every load, so neither the
	 * lost-step nor the stall clock would ever start for a chain the upgrade interrupted.
	 */
	protected function stamp_legacy_state(): void {
		$stored = NetworkOptions::get( static::state_option(), null );
		if ( ! is_array( $stored ) || isset( $stored['progressed_at'] ) ) {
			return;
		}

		$this->locked(
			function (): bool {
				NetworkOptions::unprime( static::state_option() );
				$stored = NetworkOptions::get( static::state_option(), null );
				if ( is_array( $stored ) && ! isset( $stored['progressed_at'] ) ) {
					$stored['progressed_at'] = time();
					NetworkOptions::update( static::state_option(), $stored, false );
				}

				return true;
			}
		);
	}

	/**
	 * {@see self::expire_stalled()} under the lock, skipped while a step holds it: a
	 * step working right now is progress, and deleting its checkpoint underneath it
	 * would only have the step write it back.
	 */
	protected function expire_stalled_locked(): void {
		$this->locked(
			function (): bool {
				NetworkOptions::unprime( static::state_option() );
				$this->expire_stalled();

				return true;
			}
		);
	}

	/**
	 * Abandon a run that has not moved for {@see self::STALL_SECONDS}: no cron has run
	 * its steps for hours. Called under the lock only.
	 */
	protected function expire_stalled(): void {
		$state = $this->state();
		if ( null === $state ) {
			return;
		}

		$progressed = (int) $state['progressed_at'];
		$now        = time();
		// A stamp from the future (clock moved back) would otherwise never expire.
		if ( $progressed <= $now && $now - $progressed < self::STALL_SECONDS ) {
			return;
		}

		Logger::log_warning(
			'[' . static::log_tag() . '] Run made no progress and was abandoned.',
			array(
				'run_id' => $state['run'] ?? '',
				'at'     => $progressed,
			)
		);
		$this->abandon( $state, self::ABANDON_STALLED );
		Cron::unschedule_hook( static::step_hook() );
	}

	/**
	 * Dispatch again the step of a run in progress that was lost: no step is running (the
	 * lock is free), no WP-Cron step is pending or the pending one is overdue, and neither progress nor the last
	 * dispatch is newer than {@see self::STEP_STALE_SECONDS}.
	 *
	 * A cached loopback strategy is the prime suspect then — an edge WAF or a proxy added
	 * since detection now refusing the self-request — so it is dropped and the dispatch
	 * re-detects, falling back to WP-Cron when nothing answers (what the CDN and scanner
	 * watchdogs do). The decision and the dispatch stamp are taken under the lock: a step
	 * finishing in between would otherwise have its deleted checkpoint written back.
	 */
	protected function keep_running(): void {
		if ( NamedLock::held_network( static::lock_name() ) ) {
			return;
		}
		// A booked step is on its way — unless it is long overdue: WP-Cron cannot reach this
		// site (no visits, a loopback the host refuses), and waiting on that booking would
		// leave the run frozen until it expires hours later.
		$booked = wp_next_scheduled( static::step_hook() );
		if ( false !== $booked && time() - (int) $booked < self::STEP_STALE_SECONDS ) {
			return;
		}

		$lost = $this->locked(
			function (): bool {
				NetworkOptions::unprime( static::state_option() );
				$state = $this->state();
				if ( null === $state ) {
					return false;
				}

				$now  = time();
				$last = max( (int) $state['progressed_at'], (int) ( $state['dispatched_at'] ?? 0 ) );
				if ( $last <= $now && $now - $last < self::STEP_STALE_SECONDS ) {
					return false;
				}

				$state['dispatched_at'] = $now;
				NetworkOptions::update( static::state_option(), $state, false );

				return true;
			}
		);

		if ( true !== $lost ) {
			return;
		}

		Logger::log_warning( '[' . static::log_tag() . '] Step lost; dispatching it again.' );
		Cron::unschedule_hook( static::step_hook() );
		LoopbackDetector::invalidate();
		static::dispatch_step();
	}

	/**
	 * Run `$callback` under the network lock, waiting at most `$timeout_seconds` for it
	 * (by default not at all).
	 *
	 * A server without advisory locks (some managed databases and proxies) answers
	 * every `GET_LOCK()` with a failure; there the callback runs unlocked rather than
	 * never, and the state check inside it is what keeps a second run from starting.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T|null `null` when another session holds the lock.
	 */
	protected function locked( callable $callback, int $timeout_seconds = 0 ) {
		$ran    = false;
		$result = NamedLock::with_network(
			static::lock_name(),
			$timeout_seconds,
			static function () use ( $callback, &$ran ) {
				$ran = true;

				return $callback();
			}
		);

		if ( $ran ) {
			return $result;
		}

		return NamedLock::held_network( static::lock_name() ) ? null : $callback();
	}

	/** The wall-clock deadline of the step starting now. */
	protected function deadline(): float {
		return microtime( true ) + ( null !== $this->budget_override ? $this->budget_override : self::step_budget() );
	}

	/** Wall-clock budget of one step ({@see BackgroundStep::budget()}). */
	private static function step_budget(): float {
		return BackgroundStep::budget();
	}

	/**
	 * Send the next step: over the loopback when a strategy works here, else as a
	 * WP-Cron event nudged to run now.
	 */
	protected static function dispatch_step(): void {
		BackgroundStep::dispatch( static::step_action(), static::step_hook() );
	}
}
