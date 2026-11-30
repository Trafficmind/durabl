<?php

namespace Durabl\Plugin\RequestLog;

defined( 'ABSPATH' ) || exit;

/**
 * How much deleting one retention run may do, whatever it finds to delete.
 *
 * {@see \Durabl\Plugin\Service\RequestLogsService::DELETE_BATCH_SIZE} bounds one
 * statement; this bounds the run. The two answer different questions, and only the second
 * one can be shared: the nightly and hourly crons enforce *both* retention rules — an age
 * cutoff and a row cap — over the same table, and on a network the cap is then enforced
 * per blog. A
 * bound held separately by each of those is no bound at all, because their number is not
 * fixed: with ten owners over their share it would be twelve times the figure below.
 *
 * So the run carries one of these and hands it down. A pass that finds it spent stops and
 * says so, and the surplus it left is taken by the next tick — the log is trimmed nightly,
 * hourly, and five minutes after a burst of inserts, each time from whatever the table
 * holds then. Nothing is remembered between runs; the table is the state.
 */
final class RetentionBudget {

	/**
	 * Statements one run may issue.
	 *
	 * At {@see \Durabl\Plugin\Service\RequestLogsService::DELETE_BATCH_SIZE} rows each
	 * this is half a million rows, which drains a large backlog over hours of ordinary
	 * ticks rather than in one statement or over weeks. It is a judgement, not a
	 * measurement — the deadline below is the bound with a derivation.
	 */
	public const MAX_BATCHES = 50;

	/**
	 * Wall clock one run may spend deleting, checked between statements.
	 *
	 * Well under WordPress's `WP_CRON_LOCK_TIMEOUT` (60 s), and that is the whole reason
	 * for the figure: past that timeout `wp-cron.php` hands the `doing_cron` transient to a
	 * second process, which then dispatches whatever else is due. Retention has three
	 * hooks, so the second process would be deleting from this table beside the first —
	 * which is exactly the pair of concurrent `DELETE`s this work started from. A retention
	 * run must never be the reason that lock is handed over.
	 *
	 * Raising it past that timeout does not make runs longer; it makes them overlap.
	 */
	public const MAX_SECONDS = 20;

	/**
	 * Reads the current Unix timestamp.
	 *
	 * @var callable(): int
	 */
	private $clock;

	/** Timestamp this run stops deleting at.
	 *
	 * @var int */
	private $deadline;

	/** Statements booked so far.
	 *
	 * @var int */
	private $batches = 0;

	/**
	 * Open a run's budget, starting its clock.
	 *
	 * @param (callable(): int)|null $clock Returns the current Unix timestamp. The seam the deadline
	 *                                      is measured against, so a test pins the clock instead of
	 *                                      waiting on it. Defaults to `time()`.
	 */
	public function __construct( ?callable $clock = null ) {
		$this->clock    = $clock ?? 'time';
		$this->deadline = ( $this->clock )() + self::MAX_SECONDS;
	}

	/** Whether this run has anything left to spend. */
	public function spent(): bool {
		return $this->batches >= self::MAX_BATCHES || ( $this->clock )() >= $this->deadline;
	}

	/** Which bound is out, for the log line that says the rest waits for the next tick. */
	public function reason(): string {
		return $this->batches >= self::MAX_BATCHES ? 'statement_budget' : 'time_budget';
	}

	/** Book one statement against the run. */
	public function consume(): void {
		++$this->batches;
	}
}
