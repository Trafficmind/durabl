<?php

namespace Durabl\Plugin\Tools\Analytics\Rollup;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\TrafficAggregatesRepository;
use Durabl\Plugin\Service\MetricLogsRetentionService;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\Tools\Analytics\CrawlerDimensions;
use Durabl\Plugin\Tools\Analytics\CrawlerMetrics;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;
use Durabl\Plugin\Tools\Analytics\TrafficMetrics;

defined( 'ABSPATH' ) || exit;

/**
 * Folds `request_logs` rows into the pre-aggregated traffic tables.
 *
 * A batch, not a per-request write: materialising ~21 dimensions on the insert path
 * would mean ~21 upserts per request. Instead closed buckets are read out of the raw
 * log with a `GROUP BY` and each bucket is written once.
 *
 * Only closed buckets are folded from raw ({@see AnalyticsTier::last_closed_bucket()}),
 * so a bucket is never written from a partial request set. Coarse tiers are different:
 * they fold from the tier below and rewrite their still-open bucket on every pass, so
 * today's numbers appear immediately. That is safe only because writes are assignments.
 *
 * The rollup is a pure reader of `request_logs`: it never influences that table's
 * retention, and the log's cleanup crons know nothing about it. A window whose rows are
 * trimmed before a pass reached them is simply not aggregated — resolution for that
 * window is lost, which is why the tick runs every minute and re-books itself for the
 * next request while a backlog remains.
 *
 * **A window is the unit of work.** One window of one (kind, resolution) is read, top-K
 * truncated where the dimension needs it, and written in a single transaction covering
 * every dimension at once — because the watermark is per (kind, resolution) too, so a
 * half-written window is redone whole anyway. Each kind keeps its own watermarks, so a
 * failure in one tier cannot silently skip another; falling behind degrades resolution
 * rather than losing the window.
 *
 * **What PHP touches is the exception, not the rule.** Totals, visitors, `unique_ips`
 * and every dimension that needs no top-K are read and written by one statement each,
 * never crossing the wire. PHP sees only what it has to decide: top-K ranking for the
 * five high-cardinality dimensions, and the multi-valued OWASP-rule expansion.
 *
 * **A pass is bounded, a backlog is not.** One pass folds at most
 * {@see self::RAW_ROWS_PER_PASS} raw rows and {@see self::MAX_BUCKETS_PER_PASS}
 * buckets per resolution, so peak memory and statement size stay flat whatever the
 * log holds. Working off a backlog is therefore a matter of repeating passes —
 * {@see self::catch_up()} — never of one unbounded query.
 *
 * **A window's progress is durable the moment it lands.** Each completed window
 * persists its own watermark rather than waiting for the end of a phase or a pass, so
 * a tick killed by an OOM or a PHP fatal — neither of which runs a `finally` — keeps
 * every window before it. Deferring that write is what turns one window too big for
 * the memory limit into a livelock: the pass dies on it, nothing is recorded, and the
 * next tick starts from the same place forever. For the same reason a caller's time
 * budget is checked *between windows* ({@see self::catch_up()}), not only between
 * passes — stopping there is free, because the work already done is already saved.
 *
 * **A pass skips what cannot have changed**, so an idle tick costs a handful of probes
 * instead of rewriting every open bucket of every dimension: a raw window holding no rows
 * is marked as folded without being read, and a fold whose window matches the one it last
 * folded is skipped, since repeating it assigns the values already stored.
 */
class TrafficRollupService {

	/**
	 * Rollup progress: `<kind>.<resolution>` holds the exclusive end of what is folded,
	 * `<kind>.<target>.window` the identity of the fold that produced it.
	 *
	 * {@see self::catch_up()} compares the whole map to decide it is caught up, so nothing
	 * that changes every pass may live here — it would leave `pending` true forever and
	 * run the tick chain back-to-back.
	 */
	public const OPTION_STATE = DURABL_PREFIX . 'rollup_state';

	/**
	 * Raw rows one pass may fold per kind/resolution.
	 *
	 * The binding constraint is PHP memory, not SQL: a dimension read returns up to one
	 * row per (bucket, label), and a window's whole label set is held until the range
	 * replacement writes it, so an unbounded window over a busy log would materialise
	 * hundreds of thousands of rows. Since the raw log is itself capped, this budget also
	 * keeps a from-scratch rollup a handful of passes rather than a long grind.
	 *
	 * A bucket is always folded whole, so a single bucket holding more than this is
	 * still processed in one piece — the budget bounds the *window*, not one bucket.
	 */
	private const RAW_ROWS_PER_PASS = 50000;

	/**
	 * Bucket ceiling per pass, per resolution being written.
	 *
	 * Bounds what the row budget cannot: a tier-to-tier fold, whose source volume is
	 * invisible from the raw log, and a stretch of history a fold walks with no rows to
	 * measure. It does not bound a *raw* window without rows — that one writes no
	 * buckets, so {@see self::raw_window()} closes the gap whole.
	 *
	 * The values are deliberately generous — each is days of history per pass, so a
	 * minute-tick chain works off a long outage in minutes:
	 *
	 * - `m1` 2 880 buckets = 2 days of minute buckets;
	 * - `m5` 1 152 = 4 days;
	 * - `h1` 72 = 3 days, the fold's source being up to 864 `m5` buckets;
	 * - `d1` 30 = a month, one row per bucket per label.
	 */
	private const MAX_BUCKETS_PER_PASS = array(
		AnalyticsTier::RES_M1 => 2880,
		AnalyticsTier::RES_M5 => 1152,
		AnalyticsTier::RES_H1 => 72,
		AnalyticsTier::RES_D1 => 30,
	);

	/**
	 * Order the tier-to-tier folds run in: visitors first, so the counts
	 * {@see self::refresh_unique_ips()} copies are complete.
	 */
	private const FOLD_ORDER = array(
		AnalyticsTier::KIND_VISITORS,
		AnalyticsTier::KIND_TOTALS,
		AnalyticsTier::KIND_DIMENSIONS,
		AnalyticsTier::KIND_CRAWLERS,
		AnalyticsTier::KIND_REFERRALS,
	);

	/**
	 * State-key prefix of the `unique_ips` refresh, which is not an aggregate kind but
	 * needs a watermark of its own: distinct counts are recounted, not folded, and
	 * without a mark the recount would rescan every retained visitor bucket per pass.
	 */
	private const MARK_UNIQUE_IPS = 'unique_ips';

	/**
	 * State-key prefix of the per-day visitor sketches: `visitor_sketch.d1` holds the start of
	 * the first day not sketched yet. Like `unique_ips` it is not an aggregate kind, but it has
	 * a watermark of its own, so a caught-up pass costs nothing and a backlog is worked off in
	 * passes.
	 */
	private const MARK_VISITOR_SKETCHES = 'visitor_sketch';

	/**
	 * Days one pass sketches. Each is one scan of that day's visitor rows, a row per distinct
	 * visitor, and the number of visitors is the one volume no budget bounds — so a backfill
	 * of the days `d1` still holds (right after an upgrade) takes a couple of dozen passes, and
	 * every later pass one day at most.
	 */
	private const SKETCH_DAYS_PER_PASS = 3;

	/**
	 * State-key prefix of the per-day page-load sums: `page_load_day.d1` holds the start of the
	 * first day not summed yet. Its source is the raw RUM log, not a tier, so it waits on no fold.
	 */
	private const MARK_PAGE_LOAD_DAYS = 'page_load_day';

	/** Days one pass sums: one range read of that day's RUM rows, bounded by the log's row cap. */
	private const PAGE_LOAD_DAYS_PER_PASS = 3;

	/** @var TrafficAggregatesRepository */
	private $repository;

	/** Raw rows one pass may fold; see {@see self::RAW_ROWS_PER_PASS}.
	 *
	 * @var int */
	private $raw_rows_per_pass;

	/**
	 * In-memory watermark map, loaded once and flushed as each window completes. One
	 * option write per folded window is the price of the durability guarantee in the
	 * class docblock; an idle pass folds nothing and writes nothing, because
	 * {@see self::set_state()} only marks the map dirty on a real change.
	 *
	 * @var array<string,string>|null
	 */
	private $state;

	/** @var bool */
	private $state_dirty = false;

	/**
	 * Per-pass memos of the three probes whose answer cannot change within a pass:
	 * incoming rows only ever land in the open bucket, which no window covers, and the
	 * row budget is fixed for the pass. Keyed by window start, window start, and
	 * `<kind>.<resolution>` respectively.
	 *
	 * @var array<string,string|null>
	 */
	private $first_raw_by_start = array();

	/**
	 * Where the raw-row budget lands, per window start.
	 *
	 * @var array<string,string|null>
	 */
	private $budgeted_by_start = array();

	/**
	 * Oldest bucket a tier still holds, per `<kind>.<resolution>`.
	 *
	 * @var array<string,string|null>
	 */
	private $earliest_bucket_by_tier = array();

	/**
	 * Wall-clock stop for the current pass, or null when the caller set no budget.
	 * Owned by {@see self::catch_up()}; {@see self::run()} on its own is unbounded.
	 *
	 * @var int|null
	 */
	private $deadline;

	/**
	 * The raw-row budget is injectable so a backfill can trade memory for passes.
	 *
	 * @param int|null $raw_rows_per_pass Override the raw-row budget — for a WP-CLI
	 *                                    backfill that runs with a raised memory limit.
	 */
	public function __construct( TrafficAggregatesRepository $repository, ?int $raw_rows_per_pass = null ) {
		$this->repository        = $repository;
		$this->raw_rows_per_pass = null === $raw_rows_per_pass
			? self::RAW_ROWS_PER_PASS
			: max( 1000, $raw_rows_per_pass );
	}

	/**
	 * Full pass: raw → fine tiers, fine → coarse tiers, then refresh the non-additive
	 * visitor counts.
	 *
	 * Three groups rather than a phase per (kind, resolution), because that is the
	 * granularity at which order matters: visitors are folded before
	 * {@see self::refresh_unique_ips()} so the counts it copies are complete, and totals
	 * buckets are written before their `unique_ips` is patched in so the target rows
	 * exist. Within a group each kind still fails on its own.
	 *
	 * Every window flushes its own watermark the moment it lands, so a pass killed by a
	 * timeout, an OOM or a fatal keeps every window that completed. The per-group flush
	 * below is only a backstop for state changed outside those loops — and a no-op when
	 * nothing moved.
	 *
	 * @param int|null $now Unix timestamp; injectable for tests/backfills.
	 * @return array<string,int> Rows written per phase, for logging/diagnostics.
	 */
	public function run( ?int $now = null ): array {
		$now = null === $now ? time() : $now;

		$this->first_raw_by_start      = array();
		$this->budgeted_by_start       = array();
		$this->earliest_bucket_by_tier = array();

		$groups = array(
			function () use ( $now ): array {
				return $this->rollup_raw_tiers( $now );
			},
			function () use ( $now ): array {
				return $this->fold_tiers( $now );
			},
			function () use ( $now ): array {
				return array(
					self::MARK_UNIQUE_IPS => $this->timed_phase(
						self::MARK_UNIQUE_IPS,
						function () use ( $now ): int {
							return $this->refresh_unique_ips( $now );
						}
					),
				);
			},
			function () use ( $now ): array {
				return array(
					self::MARK_VISITOR_SKETCHES => $this->timed_phase(
						self::MARK_VISITOR_SKETCHES,
						function () use ( $now ): int {
							return $this->build_visitor_sketches( $now );
						}
					),
					self::MARK_PAGE_LOAD_DAYS   => $this->timed_phase(
						self::MARK_PAGE_LOAD_DAYS,
						function () use ( $now ): int {
							return $this->build_page_load_days( $now );
						}
					),
				);
			},
		);

		$written = array();

		foreach ( $groups as $group ) {
			try {
				$written = array_merge( $written, $group() );
			} finally {
				$this->flush_state();
			}
		}

		return $written;
	}

	/**
	 * Repeat {@see self::run()} until the watermarks stop moving, $max_passes is reached
	 * or $time_budget seconds have been spent — a bounded pass means working off a
	 * backlog is a loop, and every caller needs its own stopping rule: the cron tick
	 * budgets wall-clock time, a WP-CLI backfill just wants "until stable".
	 *
	 * `pending` reports that the rollup was still making progress when the loop
	 * stopped, so a caller can come back immediately instead of waiting for its next
	 * scheduled tick.
	 *
	 * @param int      $max_passes  Hard ceiling on passes.
	 * @param int|null $now         Unix timestamp; injectable for tests/backfills.
	 * @param int|null $time_budget Seconds of work per call; null = unbounded.
	 * @return array{passes:int,written:array<string,int>,pending:bool}
	 */
	public function catch_up( int $max_passes = 20, ?int $now = null, ?int $time_budget = null ): array {
		$passes   = 0;
		$written  = array();
		$previous = null;
		$deadline = null === $time_budget ? null : time() + max( 1, $time_budget );
		$pending  = false;

		// Handed to the pass as well, not only checked between passes: one pass is a
		// dozen windows and a single slow one can outlast the whole budget, so a caller
		// that asked for 20 s would otherwise get however long the work took.
		$this->deadline = $deadline;

		while ( $passes < max( 1, $max_passes ) ) {
			$pass_started = microtime( true );
			$pass         = $this->run( $now );
			++$passes;

			foreach ( $pass as $phase => $count ) {
				$written[ $phase ] = ( $written[ $phase ] ?? 0 ) + (int) $count;
			}

			Logger::log_info(
				'[traffic_rollup] Pass done.',
				array(
					'passes'       => $passes,
					'rows'         => array_sum( $pass ),
					'written'      => $pass,
					'duration_sec' => self::elapsed_sec( $pass_started ),
				)
			);

			$state = $this->state();
			if ( $state === $previous ) {
				// Nothing moved: the rollup is caught up, whatever the budget says. A pass
				// truncated by the budget always moved something — the deadline is checked
				// before each window and was unexpired when this pass began — except when
				// every window it ran also *failed*, and there an immediate re-book would
				// only retry the failing write in a tight loop. The scheduled tick is the
				// better place for that, so this needs no separate "cut short" signal.
				$pending = false;
				Logger::log_info( '[traffic_rollup] Caught up.', array( 'passes' => $passes ) );
				break;
			}
			$previous = $state;

			// The watermarks moved, so there may be more to do. Stop here if the
			// caller's budget is spent and let it decide when to resume.
			$pending = true;
			if ( null !== $deadline && time() >= $deadline ) {
				Logger::log_info( '[traffic_rollup] Budget spent, backlog left.', array( 'passes' => $passes ) );
				break;
			}
		}

		// The budget belongs to this call, not to the instance: a later bare `run()` on
		// the same service must be unbounded again.
		$this->deadline = null;

		return array(
			'passes'  => $passes,
			'written' => $written,
			'pending' => $pending,
		);
	}

	/**
	 * The slowest raw watermark: everything from here on has not been folded into every
	 * tier yet. Used as the shared fold horizon, so no tier folds past a window a
	 * sibling still has to read.
	 *
	 * Null when no watermark exists yet — nothing has been rolled up.
	 *
	 * Public because it is also what the log's trim has to respect: the raw rows from here
	 * on are the ones no aggregate holds yet, and deleting them loses that window for good
	 * ({@see RollupWatermarks}). The cron publishes it after each tick and measures its lag
	 * from the same value.
	 */
	public function slowest_raw_watermark(): ?string {
		$state    = $this->state();
		$earliest = null;

		foreach ( AnalyticsTier::KINDS as $kind ) {
			foreach ( AnalyticsTier::raw_resolutions( $kind ) as $resolution ) {
				$mark = $state[ $this->state_key( $kind, $resolution ) ] ?? null;
				if ( null !== $mark && ( null === $earliest || $mark < $earliest ) ) {
					$earliest = $mark;
				}
			}
		}

		return $earliest;
	}

	/**
	 * Trim every tier to its retention. Separate from {@see self::run()} because it is
	 * a daily concern, not a per-minute one.
	 *
	 * One tier's failure is logged and the rest still run, for the reason a phase's is:
	 * the alternative is an outage on one table stopping every other table from being
	 * trimmed, every day, until someone notices.
	 *
	 * @return array<string,int> Rows deleted per "<kind>.<resolution>".
	 */
	public function purge_tiers( ?int $now = null ): array {
		$now     = null === $now ? time() : $now;
		$deleted = array();

		foreach ( AnalyticsTier::KINDS as $kind ) {
			foreach ( AnalyticsTier::resolutions_for_kind( $kind ) as $resolution ) {
				$retention = AnalyticsTier::retention_seconds( $kind, $resolution );
				if ( $retention <= 0 ) {
					continue;
				}

				try {
					$deleted[ $this->state_key( $kind, $resolution ) ] = $this->repository->delete_older_than(
						$kind,
						$resolution,
						gmdate( 'Y-m-d H:i:s', $now - $retention )
					);
				} catch ( \Throwable $e ) {
					Logger::log_error(
						'Traffic aggregate purge failed for one tier; the others still ran.',
						array(
							'kind'       => $kind,
							'resolution' => $resolution,
							'error'      => $e->getMessage(),
						)
					);
				}
			}
		}

		try {
			$deleted[ self::MARK_VISITOR_SKETCHES ] = $this->repository->delete_visitor_sketches_older_than(
				gmdate( 'Y-m-d', $now - AnalyticsTier::SKETCH_RETENTION_SECONDS )
			);
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Visitor sketch purge failed; the tiers were trimmed.',
				array( 'error' => $e->getMessage() )
			);
		}

		try {
			$deleted[ self::MARK_PAGE_LOAD_DAYS ] = $this->repository->delete_page_load_days_older_than(
				gmdate( 'Y-m-d', $now - AnalyticsTier::PAGE_LOAD_DAY_RETENTION_SECONDS )
			);
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Page-load day purge failed; the tiers were trimmed.',
				array( 'error' => $e->getMessage() )
			);
		}

		return $deleted;
	}

	/**
	 * Seconds between two `microtime( true )` marks; $to defaults to now. Kept fractional
	 * — a window probe is milliseconds, and rounding those to 0 s hides where a slow pass
	 * spent its time.
	 */
	private static function elapsed_sec( float $from, ?float $to = null ): float {
		return round( ( null === $to ? microtime( true ) : $to ) - $from, 3 );
	}

	/**
	 * Progress map as stored — watermarks *and* fold signatures {@see self::OPTION_STATE}.
	 *
	 * @return array<string,string>
	 */
	public function state(): array {
		if ( null === $this->state ) {
			$stored      = get_option( self::OPTION_STATE, array() );
			$this->state = is_array( $stored ) ? $stored : array();
		}

		return $this->state;
	}

	// ── Phases ────────────────────────────────────────────────────────────────────

	/**
	 * Fold the raw log into every resolution written directly from it.
	 *
	 * @return array<string,int> Rows written per kind.
	 */
	private function rollup_raw_tiers( int $now ): array {
		$written = array();

		foreach ( AnalyticsTier::KINDS as $kind ) {
			$written[ $kind ] = $this->timed_phase(
				$kind,
				function () use ( $kind, $now ): int {
					return $this->rollup_raw_kind( $kind, $now );
				}
			);
		}

		return $written;
	}

	/**
	 * Fold each kind's tier-to-tier chains.
	 *
	 * @return array<string,int> Rows written per kind.
	 */
	private function fold_tiers( int $now ): array {
		$written = array();

		foreach ( self::FOLD_ORDER as $kind ) {
			$phase             = 'folded_' . $kind;
			$written[ $phase ] = $this->timed_phase(
				$phase,
				function () use ( $kind, $now ): int {
					return $this->fold_kind( $kind, $now );
				}
			);
		}

		return $written;
	}

	/**
	 * Run one phase of a pass, logging what it wrote and how long it took. The phase name
	 * is the key it reports under in {@see self::run()}'s result.
	 *
	 * @param callable():int $work
	 */
	private function timed_phase( string $phase, callable $work ): int {
		$started = microtime( true );
		$rows    = 0;

		try {
			$rows = $work();

			return $rows;
		} finally {
			Logger::log_info(
				'[traffic_rollup] Phase done.',
				array(
					'phase'        => $phase,
					'rows'         => $rows,
					'duration_sec' => self::elapsed_sec( $started ),
				)
			);
		}
	}

	/**
	 * Fold the raw log into every resolution the kind writes directly.
	 *
	 * A window with no raw rows only advances the watermark. Its range in the target tier
	 * is necessarily empty — raw watermarks are monotonic, so no window is folded twice,
	 * and nothing else writes these resolutions — so there is nothing to clear or refill.
	 */
	private function rollup_raw_kind( string $kind, int $now ): int {
		$written = 0;

		foreach ( AnalyticsTier::raw_resolutions( $kind ) as $resolution ) {
			if ( $this->out_of_time() ) {
				break;
			}

			$started = microtime( true );
			$window  = $this->raw_window( $kind, $resolution, $now );
			if ( null === $window ) {
				// `at` tells the two causes apart: a watermark means it reached the open
				// bucket, none means the raw log is empty.
				Logger::log_info(
					'[traffic_rollup] Raw: no window.',
					array(
						'kind'         => $kind,
						'resolution'   => $resolution,
						'at'           => $this->watermark( $kind, $resolution ),
						'duration_sec' => self::elapsed_sec( $started ),
					)
				);
				continue;
			}

			// Split from the window probe above, so a slow read is told apart from a slow write.
			$write_started = microtime( true );

			$rows = 0;
			if ( $window['has_rows'] ) {
				try {
					$rows     = $this->write_kind( $kind, $resolution, $window['from'], $window['to'], null );
					$written += $rows;
				} catch ( \Throwable $e ) {
					$this->log_write_failure( $kind, $resolution, $e );
					continue;
				}
			}

			$this->set_watermark( $kind, $resolution, $window['to'] );
			$this->flush_state();

			// Two messages rather than a reason field: an empty window is skipped unread and
			// only moves the watermark, which is worth telling apart at a glance.
			Logger::log_info(
				$window['has_rows'] ? '[traffic_rollup] Raw: folded.' : '[traffic_rollup] Raw: empty, mark moved.',
				array(
					'kind'         => $kind,
					'resolution'   => $resolution,
					'window'       => $window['from'] . ' .. ' . $window['to'],
					'rows'         => $rows,
					'probe_sec'    => self::elapsed_sec( $started, $write_started ),
					'duration_sec' => self::elapsed_sec( $write_started ),
				)
			);
		}

		return $written;
	}

	/** Fold each of the kind's tier-to-tier chains, in order. */
	private function fold_kind( string $kind, int $now ): int {
		$written = 0;

		foreach ( AnalyticsTier::folds( $kind ) as list( $source, $target ) ) {
			if ( $this->out_of_time() ) {
				break;
			}

			$started = microtime( true );
			$window  = $this->fold_window( $kind, $source, $target, $now );
			if ( null === $window ) {
				// Either the window is unchanged since the last fold, or the source tier has
				// not caught up — {@see self::fold_window()} returns null for both.
				Logger::log_info(
					'[traffic_rollup] Fold: skipped.',
					array(
						'kind'         => $kind,
						'resolution'   => $target,
						'source'       => $source,
						'duration_sec' => self::elapsed_sec( $started ),
					)
				);
				continue;
			}

			$write_started = microtime( true );

			try {
				$rows     = $this->write_kind( $kind, $target, $window['from'], $window['to'], $source );
				$written += $rows;
			} catch ( \Throwable $e ) {
				$this->log_write_failure( $kind, $target, $e );
				continue;
			}

			Logger::log_info(
				'[traffic_rollup] Fold: wrote.',
				array(
					'kind'         => $kind,
					'resolution'   => $target,
					'source'       => $source,
					'window'       => $window['from'] . ' .. ' . $window['to'],
					'rows'         => $rows,
					'probe_sec'    => self::elapsed_sec( $started, $write_started ),
					'duration_sec' => self::elapsed_sec( $write_started ),
				)
			);

			// Both keys, then one flush: a watermark persisted without its fold signature
			// would let the next pass re-fold a window it already holds.
			$this->set_watermark( $kind, $target, $window['keep_from'] );
			$this->set_state( $this->fold_signature_key( $kind, $target ), $this->fold_signature( $window ) );
			$this->flush_state();
		}

		return $written;
	}

	/**
	 * Read one window for one kind and write it into $resolution. $source is the tier
	 * to fold from, or null to fold from the raw log.
	 *
	 * The four kinds differ only in how much of the work PHP has to do: totals and
	 * visitors none at all, the two label tables only the top-K ranking. Keeping that
	 * split in one place is what lets {@see self::rollup_raw_kind()} and {@see self::fold_kind()}
	 * be single loops.
	 */
	private function write_kind( string $kind, string $resolution, string $from, string $to, ?string $source ): int {
		switch ( $kind ) {
			case AnalyticsTier::KIND_TOTALS:
				return $this->repository->write_totals_buckets( $resolution, $from, $to, $source );

			case AnalyticsTier::KIND_VISITORS:
				return $this->repository->write_visitor_buckets( $resolution, $from, $to, $source );

			case AnalyticsTier::KIND_CRAWLERS:
			case AnalyticsTier::KIND_REFERRALS:
				return $this->write_crawlers( $resolution, $from, $to, $source, $kind );

			default:
				return $this->write_dimensions( $resolution, $from, $to, $source );
		}
	}

	/**
	 * Write every traffic dimension of one window, in one range replacement.
	 *
	 * A fold hands the repository only the five dimensions whose top-K has to be ranked
	 * in PHP; the other sixteen are a plain `SUM()` and fold in the server. From raw
	 * every dimension is read, because no label exists yet — and one of them,
	 * {@see TrafficDimensions::DIM_RULE_OWASP}, is multi-valued and so cannot be a
	 * `GROUP BY` at all.
	 */
	private function write_dimensions( string $resolution, string $from, string $to, ?string $source ): int {
		if ( null !== $source ) {
			$ranked = $this->repository->fold_dimensions(
				$source,
				$resolution,
				TrafficDimensions::high_cardinality_dimensions(),
				$from,
				$to
			);

			return $this->repository->replace_dimension_ranges(
				$resolution,
				$this->truncate_dimensions( $resolution, $ranked ),
				$from,
				$to,
				$source
			);
		}

		return $this->repository->replace_dimension_ranges(
			$resolution,
			$this->truncate_dimensions( $resolution, $this->raw_dimension_rows( $resolution, $from, $to ) ),
			$from,
			$to
		);
	}

	/**
	 * Write every crawler breakdown of one window, in one range replacement. Same split
	 * between the server and PHP as {@see self::write_dimensions()}.
	 */
	private function write_crawlers( string $resolution, string $from, string $to, ?string $source, string $kind ): int {
		if ( AnalyticsTier::KIND_REFERRALS === $kind ) {
			$rows = null === $source
				? $this->repository->raw_referral_buckets( $resolution, $from, $to )
				: $this->repository->fold_referral_dimensions( $source, $resolution, $from, $to );
			return $this->repository->replace_referral_ranges( $resolution, $this->truncate_crawlers( $resolution, $rows ), $from, $to, $source );
		}
		if ( null !== $source ) {
			$ranked = $this->repository->fold_crawler_dimensions(
				$source,
				$resolution,
				CrawlerDimensions::high_cardinality_dimensions(),
				$from,
				$to
			);

			return $this->repository->replace_crawler_ranges(
				$resolution,
				$this->truncate_crawlers( $resolution, $ranked ),
				$from,
				$to,
				$source
			);
		}

		return $this->repository->replace_crawler_ranges(
			$resolution,
			$this->truncate_crawlers(
				$resolution,
				$this->repository->raw_crawler_buckets( $resolution, CrawlerDimensions::all(), $from, $to )
			),
			$from,
			$to
		);
	}

	/**
	 * Traffic dimension rows read from the raw log, keyed by dimension.
	 *
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function raw_dimension_rows( string $resolution, string $from, string $to ): array {
		$rows = $this->repository->raw_dimension_buckets(
			$resolution,
			array_merge( TrafficDimensions::column_dimensions(), TrafficDimensions::scalar_rule_dimensions() ),
			$from,
			$to
		);

		$rows[ TrafficDimensions::DIM_RULE_OWASP ] = $this->owasp_rule_rows( $resolution, $from, $to );

		return $rows;
	}

	/**
	 * Apply top-K to the dimensions that need it, passing the rest through.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function truncate_dimensions( string $resolution, array $rows_by_dimension ): array {
		foreach ( $rows_by_dimension as $dimension => $rows ) {
			if ( TrafficDimensions::is_high_cardinality( $dimension ) ) {
				$rows_by_dimension[ $dimension ] = self::truncate_buckets( $rows, AnalyticsTier::top_k( $resolution ) );
			}
		}

		return $rows_by_dimension;
	}

	/**
	 * Apply top-K to the crawler breakdowns that need it, passing the rest through.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows_by_dimension
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function truncate_crawlers( string $resolution, array $rows_by_dimension ): array {
		foreach ( $rows_by_dimension as $dimension => $rows ) {
			if ( CrawlerDimensions::is_high_cardinality( $dimension ) ) {
				$rows_by_dimension[ $dimension ] = $this->truncate_crawler_rows( $resolution, $rows );
			}
		}

		return $rows_by_dimension;
	}

	/**
	 * OWASP-rule dimension: `details.owasp.rules` is an array, so one request
	 * contributes to several labels and the fold cannot be a `GROUP BY`. Expanded in PHP
	 * over rows the read already grouped by (bucket, rule set, score), so the counters
	 * are added per group instead of per request — the same sum, far fewer iterations
	 * under an attack.
	 *
	 * Only the counters a rule tally can carry are filled. `page_views` / `visits` /
	 * `api_requests` stay 0: no rule report asks for them, and computing them here
	 * would restate the metric conditions in PHP — the duplication
	 * {@see TrafficMetrics} exists to prevent.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function owasp_rule_rows( string $resolution, string $from, string $to ): array {
		// Two maps under the same keys, so the counters stay ints: the bucket and the
		// label of each group, and its counters. Merged into one row per group at the end.
		$heads    = array();
		$counters = array();

		foreach ( $this->repository->raw_scored_rows( $resolution, $from, $to ) as $row ) {
			$rules = $this->owasp_rule_ids( $row['rules'] );
			if ( empty( $rules ) ) {
				continue;
			}

			$requests     = (int) $row['requests'];
			$score_column = TrafficMetrics::score_column( (int) $row['anomaly_score'] );

			foreach ( $rules as $rule_id ) {
				$key = $row['bucket_ts'] . "\0" . $rule_id;

				if ( ! isset( $counters[ $key ] ) ) {
					$heads[ $key ]    = array(
						'bucket_ts' => (int) $row['bucket_ts'],
						'label'     => $rule_id,
					);
					$counters[ $key ] = TrafficMetrics::zeros();
				}

				$counters[ $key ]['requests']   += $requests;
				$counters[ $key ]['bytes_out']  += (int) $row['bytes_out'];
				$counters[ $key ]['waf_events'] += (int) $row['waf_events'];
				if ( null !== $score_column ) {
					$counters[ $key ][ $score_column ] += $requests;
				}
			}
		}

		$rows = array();
		foreach ( $counters as $key => $counter ) {
			$rows[] = array_merge( $heads[ $key ], $counter );
		}

		return $rows;
	}

	/**
	 * Recount distinct visitors into `traffic_totals.unique_ips`.
	 *
	 * Cannot be folded like the other metrics: distinct counts are not additive, so a
	 * coarse bucket has to be recounted from the visitor rows of its own resolution —
	 * one statement per resolution, counted where the rows are. Only the buckets that can
	 * still change are recounted; see {@see self::unique_ips_window()}.
	 */
	private function refresh_unique_ips( int $now ): int {
		$written  = 0;
		$visitors = AnalyticsTier::resolutions_for_kind( AnalyticsTier::KIND_VISITORS );

		foreach ( AnalyticsTier::resolutions_for_kind( AnalyticsTier::KIND_TOTALS ) as $resolution ) {
			if ( $this->out_of_time() ) {
				break;
			}

			if ( ! in_array( $resolution, $visitors, true ) ) {
				continue;
			}

			$window = $this->unique_ips_window( $resolution, $now );
			if ( null === $window ) {
				continue;
			}

			try {
				$written += $this->repository->refresh_unique_ips( $resolution, $window['from'], $window['to'] );
			} catch ( \Throwable $e ) {
				$this->log_write_failure( self::MARK_UNIQUE_IPS, $resolution, $e );
				continue;
			}

			$this->set_watermark( self::MARK_UNIQUE_IPS, $resolution, $window['keep_from'] );
			$this->flush_state();
		}

		return $written;
	}

	/**
	 * Visitor buckets whose distinct count may still change, or null when there is
	 * nothing to recount.
	 *
	 * `keep_from` is where the next pass resumes: the open bucket, but never past what
	 * the visitors tier itself has finished folding. Parking it at the open bucket alone
	 * would freeze counts computed from a tier that was still filling in during a
	 * backlog — the same trap {@see self::fold_window()}'s horizon exists for.
	 *
	 * @return array{from:string,to:string,keep_from:string}|null
	 */
	private function unique_ips_window( string $resolution, int $now ): ?array {
		$visitor_mark = $this->watermark( AnalyticsTier::KIND_VISITORS, $resolution );
		if ( null === $visitor_mark ) {
			return null;
		}

		$width    = AnalyticsTier::bucket_seconds( $resolution );
		$open     = AnalyticsTier::floor_bucket( $now, $resolution );
		$mark     = $this->watermark( self::MARK_UNIQUE_IPS, $resolution );
		$earliest = null === $mark
			? $this->earliest_bucket( AnalyticsTier::KIND_VISITORS, $resolution )
			: $mark;

		if ( null === $earliest ) {
			return null;
		}

		// Below its retention the visitor rows are gone, so their count cannot be
		// recomputed — and the totals row already carries what it was counted from.
		$retention = AnalyticsTier::retention_seconds( AnalyticsTier::KIND_VISITORS, $resolution );
		$from      = AnalyticsTier::floor_bucket(
			max( $this->to_timestamp( $earliest ), $now - $retention ),
			$resolution
		);

		if ( $from > $open ) {
			return null;
		}

		$keep = max( $from, min( $open, AnalyticsTier::floor_bucket( $this->to_timestamp( $visitor_mark ), $resolution ) ) );

		return array(
			'from'      => gmdate( 'Y-m-d H:i:s', $from ),
			'to'        => gmdate( 'Y-m-d H:i:s', $open + $width ),
			'keep_from' => gmdate( 'Y-m-d H:i:s', $keep ),
		);
	}

	/**
	 * Sketch the distinct visitors of every closed day that has none yet, oldest first.
	 *
	 * Why it exists: the Users change of a 30-day window compares with the 30 days before it,
	 * and distinct visitors cannot be summed across days nor kept as rows for that long without
	 * growing with traffic. A day's sketch is built once, from its `d1` visitor rows, and read
	 * back merged ({@see TrafficAggregateQueries::visitors_from_sketches()}).
	 *
	 * Only a day that can no longer change is sketched: one the `d1` visitors fold has finished
	 * (its watermark is past the day) and that ended before yesterday, so the rows are final
	 * and the sketch is built once. The days the comparison reads are 30 to 60 days old, so
	 * a sketch two days late costs it nothing. A day with no visitors writes nothing and the
	 * mark moves on. A day whose rows are already gone (past the `d1` retention) cannot be
	 * sketched and is skipped by starting no earlier than that retention allows, which is why
	 * the first passes after an upgrade can only cover what that retention still holds.
	 *
	 * Bounded like the rest of a pass: {@see self::SKETCH_DAYS_PER_PASS} days at most, and
	 * never past the caller's deadline. The mark moves only after the sketch was written and
	 * is persisted at once, so a failure redoes the same day on the next pass.
	 */
	private function build_visitor_sketches( int $now ): int {
		$resolution = AnalyticsTier::RES_D1;
		$visitors   = $this->watermark( AnalyticsTier::KIND_VISITORS, $resolution );
		if ( null === $visitors ) {
			return 0;
		}

		// Days are sketched up to the one that ends at this limit: not past what the fold has
		// finished, and not into the last two days, whose rows could still be rewritten.
		$limit = min(
			AnalyticsTier::floor_bucket( $now, $resolution ) - AnalyticsTier::bucket_seconds( $resolution ),
			AnalyticsTier::floor_bucket( $this->to_timestamp( $visitors ), $resolution )
		);

		$current = $this->closed_days_start(
			self::MARK_VISITOR_SKETCHES,
			$now,
			AnalyticsTier::retention_seconds( AnalyticsTier::KIND_VISITORS, $resolution ),
			function (): ?int {
				$earliest = $this->earliest_bucket( AnalyticsTier::KIND_VISITORS, AnalyticsTier::RES_D1 );

				return null === $earliest ? null : $this->to_timestamp( $earliest );
			}
		);

		if ( null === $current ) {
			return 0;
		}

		return $this->work_off_days(
			self::MARK_VISITOR_SKETCHES,
			$current,
			$limit,
			self::SKETCH_DAYS_PER_PASS,
			function ( string $date ): int {
				$sketch = $this->repository->visitor_day_registers( $date );

				if ( $sketch['visitors'] <= 0 ) {
					return 0;
				}

				$this->repository->save_visitor_sketch( $date, $sketch['registers'], $sketch['visitors'] );

				return 1;
			}
		);
	}

	/**
	 * Sum the page-load timings of every closed day that has no row yet, oldest first.
	 *
	 * Why it exists: the Page load change of a 30-day window compares with the 30 days before
	 * it, and the raw RUM rows keep 31 days. A mean is not additive but its sum and count are,
	 * so a day is kept as those and the window's mean of day means is read back from them
	 * ({@see \Durabl\Plugin\Repository\MetricLogRepository::load_summary()}).
	 *
	 * The source is the raw log, so no fold has to have finished; a day is summed once it ended
	 * before yesterday, because a page load that began near midnight can still gain its timings
	 * a little later. The first passes after an upgrade start at the oldest day the RUM log can
	 * still hold, so the 30-day change fills in over about a month. A day with no sample writes
	 * nothing. Bounded and resumable like {@see self::build_visitor_sketches()}.
	 */
	private function build_page_load_days( int $now ): int {
		$resolution = AnalyticsTier::RES_D1;
		$retention  = MetricLogsRetentionService::MAX_AGE_DAYS * DAY_IN_SECONDS;

		$current = $this->closed_days_start(
			self::MARK_PAGE_LOAD_DAYS,
			$now,
			$retention,
			static function () use ( $now, $retention ): int {
				return $now - $retention;
			}
		);

		if ( null === $current ) {
			return 0;
		}

		return $this->work_off_days(
			self::MARK_PAGE_LOAD_DAYS,
			$current,
			AnalyticsTier::floor_bucket( $now, $resolution ) - AnalyticsTier::bucket_seconds( $resolution ),
			self::PAGE_LOAD_DAYS_PER_PASS,
			function ( string $date ): int {
				$totals = $this->repository->page_load_day_totals( $date );

				if ( $totals['page_load']['count'] <= 0 ) {
					return 0;
				}

				$this->repository->save_page_load_day( $date, $totals );

				return 1;
			}
		);
	}

	/**
	 * Where a per-day phase resumes: the day its mark names, or, with no mark yet, the day
	 * `$unmarked_start` answers — asked only then, so a caught-up pass never probes for the
	 * oldest row. Never earlier than the source keeps rows for.
	 *
	 * @param callable():(int|null) $unmarked_start Unix timestamp to begin at with no mark; null when there is nothing to do.
	 * @return int|null Start of the first day to work, or null.
	 */
	private function closed_days_start( string $mark_key, int $now, int $retention, callable $unmarked_start ): ?int {
		$resolution = AnalyticsTier::RES_D1;
		$mark       = $this->watermark( $mark_key, $resolution );
		$from       = null === $mark ? $unmarked_start() : $this->to_timestamp( $mark );

		if ( null === $from ) {
			return null;
		}

		return AnalyticsTier::floor_bucket( max( $from, $now - $retention ), $resolution );
	}

	/**
	 * Work off closed days one at a time from `$current`, each day ending by `$limit`.
	 *
	 * The mark moves only after a day's work succeeded and is persisted at once, so a failure
	 * leaves it on that day for the next pass and stops the phase; at most `$max_days` days
	 * run, and never past the caller's deadline. A day whose work wrote nothing still moves
	 * the mark on, so it is not read again.
	 *
	 * @param callable(string):int $work Does one day, `Y-m-d`; answers the rows it wrote.
	 */
	private function work_off_days( string $mark_key, int $current, int $limit, int $max_days, callable $work ): int {
		$resolution = AnalyticsTier::RES_D1;
		$day        = AnalyticsTier::bucket_seconds( $resolution );
		$written    = 0;
		$days       = 0;

		while ( $current + $day <= $limit && $days < $max_days ) {
			if ( $this->out_of_time() ) {
				break;
			}

			try {
				$written += $work( gmdate( 'Y-m-d', $current ) );
			} catch ( \Throwable $e ) {
				$this->log_write_failure( $mark_key, $resolution, $e );
				break;
			}

			++$days;
			$current += $day;
			$this->set_watermark( $mark_key, $resolution, gmdate( 'Y-m-d H:i:s', $current ) );
			$this->flush_state();
		}

		return $written;
	}

	// ── Windows and watermarks ────────────────────────────────────────────────────

	/**
	 * Window of closed buckets still to fold from the raw log, or null when there is
	 * nothing to do. `has_rows` is false for a window the log holds no rows for — the
	 * caller marks it folded without reading it.
	 *
	 * Bounded twice, because a backlog must be worked off in passes rather than in one
	 * query: by {@see self::MAX_BUCKETS_PER_PASS}, the ceiling on buckets a pass may
	 * *write*, and by {@see self::raw_row_horizon()}, the budget that actually protects
	 * memory. Neither binds a window with no rows — it writes nothing, so a gap of any
	 * width is closed in a single pass.
	 *
	 * The one probe for the window's first row does the rest: it reports emptiness, it
	 * pulls the start past a leading gap, it says where a gap wider than the ceiling
	 * ends, and it stands in for the oldest-row lookup that a stale watermark would
	 * otherwise need — that one is only asked before the first pass, when there is no
	 * watermark to start from.
	 *
	 * @return array{from:string,to:string,has_rows:bool}|null
	 */
	private function raw_window( string $kind, string $resolution, int $now ): ?array {
		$start = $this->raw_window_start( $kind, $resolution );
		if ( null === $start ) {
			return null;
		}

		$width      = AnalyticsTier::bucket_seconds( $resolution );
		$closed_end = AnalyticsTier::last_closed_bucket( $now, $resolution ) + $width;

		if ( $start >= $closed_end ) {
			return null;
		}

		$end      = min( $closed_end, $start + $this->max_buckets( $resolution ) * $width );
		$first    = $this->first_raw_datetime_from( gmdate( 'Y-m-d H:i:s', $start ) );
		$first_ts = null === $first ? null : $this->to_timestamp( $first );
		$has_rows = null !== $first_ts && $first_ts < $end;

		if ( $has_rows ) {
			// The probe never looks behind $start, so this only ever moves it forward.
			$start = AnalyticsTier::floor_bucket( $first_ts, $resolution );
			$end   = $this->raw_row_horizon( $resolution, $start, $end );
		} elseif ( null !== $first_ts ) {
			// Rows do exist, just past the bucket ceiling. Nothing is written in between,
			// so the whole gap closes here rather than a ceiling's worth per pass.
			$end = min( $closed_end, AnalyticsTier::floor_bucket( $first_ts, $resolution ) );
		}

		return array(
			'from'     => gmdate( 'Y-m-d H:i:s', $start ),
			'to'       => gmdate( 'Y-m-d H:i:s', $end ),
			'has_rows' => $has_rows,
		);
	}

	/**
	 * Bucket a raw phase resumes at: its watermark, or the log's oldest row before the
	 * first pass. Null when the log is empty, so there is no window to build.
	 */
	private function raw_window_start( string $kind, string $resolution ): ?int {
		$resume = $this->watermark( $kind, $resolution ) ?? $this->repository->earliest_raw_datetime();

		return null === $resume
			? null
			: AnalyticsTier::floor_bucket( $this->to_timestamp( $resume ), $resolution );
	}

	/** Memoized first-row probe; see {@see self::$first_raw_by_start}. */
	private function first_raw_datetime_from( string $from ): ?string {
		if ( ! array_key_exists( $from, $this->first_raw_by_start ) ) {
			$this->first_raw_by_start[ $from ] = $this->repository->first_raw_datetime_from( $from );
		}

		return $this->first_raw_by_start[ $from ];
	}

	/**
	 * Memoized row-budget probe. The budget is fixed for the pass, so the raw
	 * resolutions resuming at the same bucket — all of them, once the rollup is caught
	 * up — walk that index run once instead of once each.
	 */
	private function budgeted_datetime_from( string $from ): ?string {
		if ( ! array_key_exists( $from, $this->budgeted_by_start ) ) {
			$this->budgeted_by_start[ $from ] = $this->repository->raw_datetime_at_offset( $from, $this->raw_rows_per_pass );
		}

		return $this->budgeted_by_start[ $from ];
	}

	/** Memoized oldest-bucket probe; see {@see self::$earliest_bucket_by_tier}. */
	private function earliest_bucket( string $kind, string $resolution ): ?string {
		$key = $this->state_key( $kind, $resolution );

		if ( ! array_key_exists( $key, $this->earliest_bucket_by_tier ) ) {
			$this->earliest_bucket_by_tier[ $key ] = $this->repository->earliest_bucket( $kind, $resolution );
		}

		return $this->earliest_bucket_by_tier[ $key ];
	}

	/**
	 * Shrink a raw window to the raw-row budget: the bucket start of the row
	 * {@see self::$raw_rows_per_pass} places past $start, so the window holds at most
	 * that many rows.
	 *
	 * Never returns less than one bucket. A single bucket holding more than the budget
	 * is folded whole — a bucket read in halves would be written from a partial request
	 * set, which is the one thing the rollup must never do.
	 */
	private function raw_row_horizon( string $resolution, int $start, int $end ): int {
		$cutoff = $this->budgeted_datetime_from( gmdate( 'Y-m-d H:i:s', $start ) );

		if ( null === $cutoff ) {
			return $end;
		}

		$width    = AnalyticsTier::bucket_seconds( $resolution );
		$budgeted = AnalyticsTier::floor_bucket( $this->to_timestamp( $cutoff ), $resolution );

		return max( $start + $width, min( $end, $budgeted ) );
	}

	/** Buckets one pass may write into a resolution; see {@see self::MAX_BUCKETS_PER_PASS}. */
	private function max_buckets( string $resolution ): int {
		return self::MAX_BUCKETS_PER_PASS[ $resolution ] ?? self::MAX_BUCKETS_PER_PASS[ AnalyticsTier::RES_H1 ];
	}

	/**
	 * Window for a tier-to-tier fold.
	 *
	 * Unlike the raw fold this includes the newest, still-incomplete target bucket and
	 * parks the watermark at that bucket's start (`keep_from`), so the next pass
	 * recomputes it — safe because writes are assignments over a full recount.
	 *
	 * Two clamps keep a fold honest (CLAUDE.md invariant 7), both found by comparing
	 * aggregates against the raw log rather than by reasoning: a fold must not outrun
	 * its source, which lags far behind "now" during a backlog, or it writes empty
	 * coarse buckets and parks the watermark past them; and it must stop at the
	 * *slowest* raw watermark, not its own source's, bounding the **source range** —
	 * a merely bucket-aligned end still pulls in `m1` rows newer than `m5` has.
	 *
	 * Null also when the window matches the one this target last folded. The horizon is
	 * what makes that comparison enough: source rows inside the read range are already
	 * final, so the same range recomputes to the same values and rewriting it would
	 * assign what is stored.
	 *
	 * @return array{from:string,to:string,keep_from:string}|null
	 */
	private function fold_window( string $kind, string $source, string $target, int $now ): ?array {
		$source_mark = $this->watermark( $kind, $source );
		if ( null === $source_mark ) {
			return null;
		}

		$start = $this->fold_start( $kind, $source, $target, $now );
		if ( null === $start ) {
			return null;
		}

		$width      = AnalyticsTier::bucket_seconds( $target );
		$horizon_ts = $this->horizon_timestamp();

		$newest = min(
			AnalyticsTier::floor_bucket( $now, $target ),
			AnalyticsTier::floor_bucket( $this->to_timestamp( $source_mark ), $target )
		);
		if ( null !== $horizon_ts ) {
			$newest = min( $newest, AnalyticsTier::floor_bucket( $horizon_ts, $target ) );
		}

		if ( $start > $newest ) {
			return null;
		}

		// Bounded like the raw window, for the reason the row budget cannot cover here:
		// the source is an aggregate tier, so its volume is invisible from the raw log
		// while a first-ever fold can face a month of it.
		$end = min( $newest + $width, $start + $this->max_buckets( $target ) * $width );

		// Source rows are read up to the horizon, which may fall inside the last target
		// bucket — that bucket is then partial by design and rewritten next pass.
		$read_to = null === $horizon_ts ? $end : min( $end, $horizon_ts );
		if ( $read_to <= $start ) {
			return null;
		}

		$window = array(
			'from'      => gmdate( 'Y-m-d H:i:s', $start ),
			'to'        => gmdate( 'Y-m-d H:i:s', $read_to ),
			'keep_from' => gmdate( 'Y-m-d H:i:s', $end - $width ),
		);

		$folded = $this->state_value( $this->fold_signature_key( $kind, $target ) );

		return $this->fold_signature( $window ) === $folded ? null : $window;
	}

	/**
	 * Bucket a fold resumes at: its watermark, floored to the target grid and never
	 * before the oldest bucket the source still holds. Null when the source tier is
	 * empty, so there is nothing to fold.
	 *
	 * A missing watermark starts at that oldest bucket — starting at "now" would park it
	 * ahead of the data and leave every historical bucket empty forever. A stale one is
	 * pulled forward, so a fold that fell behind a purged source does not grind through
	 * windows whose rows are gone.
	 *
	 * The oldest bucket is only *asked for* when it can matter: a watermark inside the
	 * source's retention cannot have fallen behind rows the purge removed, so it cannot be
	 * pulled forward. A source emptied some other way — a hand-written DELETE — is the one
	 * case where that differs, and there the fold clears the coarse range it can no longer
	 * recompute; `delete_option( OPTION_STATE )` is how to rewrite a tier by hand.
	 */
	private function fold_start( string $kind, string $source, string $target, int $now ): ?int {
		$mark = $this->watermark( $kind, $target );

		if ( null !== $mark ) {
			$start     = AnalyticsTier::floor_bucket( $this->to_timestamp( $mark ), $target );
			$retention = AnalyticsTier::retention_seconds( $kind, $source );

			if ( $retention > 0 && $start >= $now - $retention ) {
				return $start;
			}
		}

		$earliest = $this->earliest_bucket( $kind, $source );
		if ( null === $earliest ) {
			return null;
		}

		$earliest_bucket = AnalyticsTier::floor_bucket( $this->to_timestamp( $earliest ), $target );

		return null === $mark
			? $earliest_bucket
			: max( AnalyticsTier::floor_bucket( $this->to_timestamp( $mark ), $target ), $earliest_bucket );
	}

	/**
	 * Window identity of a fold, stored after a successful one so the next pass can tell
	 * whether anything is left to do.
	 *
	 * @param array{from:string,to:string,keep_from:string} $window
	 */
	private function fold_signature( array $window ): string {
		return $window['from'] . '|' . $window['to'];
	}

	private function fold_signature_key( string $kind, string $target ): string {
		return $this->state_key( $kind, $target ) . '.window';
	}

	/** Shared fold horizon: the slowest raw watermark, as a timestamp. */
	private function horizon_timestamp(): ?int {
		$horizon = $this->slowest_raw_watermark();

		return null === $horizon ? null : $this->to_timestamp( $horizon );
	}

	private function watermark( string $kind, string $resolution ): ?string {
		return $this->state_value( $this->state_key( $kind, $resolution ) );
	}

	private function set_watermark( string $kind, string $resolution, string $datetime ): void {
		$this->set_state( $this->state_key( $kind, $resolution ), $datetime );
	}

	private function state_value( string $key ): ?string {
		$state = $this->state();

		return isset( $state[ $key ] ) ? (string) $state[ $key ] : null;
	}

	/** Store a state value, marking the map dirty only when it actually changed. */
	private function set_state( string $key, string $value ): void {
		$this->state();

		if ( ( $this->state[ $key ] ?? null ) === $value ) {
			return;
		}

		$this->state[ $key ] = $value;
		$this->state_dirty   = true;
	}

	/**
	 * Record a write that failed and whose watermark therefore stays put.
	 *
	 * Logged rather than rethrown for the reason the class docblock gives: one tier's
	 * failure must not skip the rest of the pass. The next pass recomputes the same
	 * window — writes are assignments over a full recount, so retrying is free.
	 */
	private function log_write_failure( string $kind, string $resolution, \Throwable $e ): void {
		Logger::log_error(
			'[traffic_rollup] Write failed; the watermark was left in place.',
			array(
				'kind'       => $kind,
				'resolution' => $resolution,
				'error'      => $e->getMessage(),
			)
		);
	}

	/**
	 * Whether the caller's budget is spent, checked between windows.
	 *
	 * A window is the unit of work and its watermark is persisted the moment it lands, so
	 * stopping here keeps everything already folded and costs only the window not started.
	 * Records that the pass was cut short, which is not the same as having nothing left.
	 */
	private function out_of_time(): bool {
		return null !== $this->deadline && time() >= $this->deadline;
	}

	/** Persist the watermark map once, if anything moved. */
	private function flush_state(): void {
		if ( ! $this->state_dirty || null === $this->state ) {
			return;
		}

		update_option( self::OPTION_STATE, $this->state, false );
		$this->state_dirty = false;
	}

	private function state_key( string $kind, string $resolution ): string {
		return $kind . '.' . $resolution;
	}

	// ── Top-K truncation ──────────────────────────────────────────────────────────

	/**
	 * Apply top-K truncation to one crawler breakdown's rows.
	 *
	 * Truncation groups by (bucket, crawler_code, status_class), not by bucket alone:
	 * ranking every crawler's paths in one pool would let a busy crawler push a quiet
	 * one's traffic into `__other__` — precisely the per-crawler figure the page
	 * reports. The `__other__` row's representative `host`/`request_type` are blanked:
	 * they would otherwise be one arbitrary path's values presented as the tail's.
	 *
	 * @param array<int,array<string,mixed>> $rows Bucket rows across many buckets.
	 * @return array<int,array<string,mixed>>
	 */
	private function truncate_crawler_rows( string $resolution, array $rows ): array {
		$rows = self::truncate_groups(
			$rows,
			AnalyticsTier::crawler_top_k( $resolution ),
			static function ( array $row ): string {
				return (string) $row['bucket_ts'] . "\0"
					. (string) ( $row['crawler_code'] ?? '' ) . "\0"
					. (string) ( $row['status_class'] ?? CrawlerDimensions::STATUS_CLASS_ALL );
			},
			static function ( array $a, array $b ): array {
				return CrawlerMetrics::add(
					CrawlerMetrics::from_row( $a ),
					CrawlerMetrics::from_row( $b )
				);
			}
		);

		foreach ( $rows as $index => $row ) {
			if ( CrawlerDimensions::LABEL_OTHER === ( $row['label'] ?? '' ) ) {
				$rows[ $index ]['host']         = '';
				$rows[ $index ]['request_type'] = '';
			}
		}

		return $rows;
	}

	/**
	 * Group rows by bucket and truncate each bucket independently.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	public static function truncate_buckets( array $rows, int $limit ): array {
		return self::truncate_groups(
			$rows,
			$limit,
			static function ( array $row ): string {
				return (string) $row['bucket_ts'];
			}
		);
	}

	/**
	 * Group rows by an arbitrary key and truncate each group independently.
	 *
	 * The key is a parameter because the two tables truncate at different granularities
	 * — one bucket for `traffic_dimensions`, one (bucket, crawler, status class) for
	 * `traffic_crawlers` — while the ranking rules underneath must stay identical.
	 *
	 * @param array<int,array<string,mixed>>                                           $rows
	 * @param callable(array<string,mixed>):string                                     $key  Group key per row.
	 * @param callable(array<string,mixed>,array<string,mixed>):array<string,int>|null $add  Metric adder; null = the TrafficMetrics one.
	 * @return array<int,array<string,mixed>>
	 */
	public static function truncate_groups( array $rows, int $limit, callable $key, ?callable $add = null ): array {
		$groups = array();
		foreach ( $rows as $row ) {
			$groups[ $key( $row ) ][] = $row;
		}

		$result = array();
		foreach ( $groups as $group_rows ) {
			foreach ( self::truncate_top( $group_rows, $limit, $add ) as $row ) {
				$result[] = $row;
			}
		}

		return $result;
	}

	/**
	 * Keep the $limit biggest labels of one group, folding the rest into a single
	 * {@see TrafficDimensions::LABEL_OTHER} row so `SUM(requests)` over the dimension
	 * still equals the bucket total.
	 *
	 * An incoming `__other__` row (from a coarser fold of an already truncated tier)
	 * never competes for a top slot — it is tail by definition, and it is usually
	 * bigger than the real label it would push out. Ties break on the label so the
	 * same input always produces the same bucket, which is what makes a repeated
	 * rollup idempotent.
	 *
	 * @param array<int,array<string,mixed>>                                           $rows Rows of a single group.
	 * @param callable(array<string,mixed>,array<string,mixed>):array<string,int>|null $add  Metric adder; null = the TrafficMetrics one.
	 * @return array<int,array<string,mixed>>
	 */
	public static function truncate_top( array $rows, int $limit, ?callable $add = null ): array {
		$limit = max( 1, $limit );

		$candidates = array();
		$other      = null;

		foreach ( $rows as $row ) {
			if ( TrafficDimensions::LABEL_OTHER === ( $row['label'] ?? '' ) ) {
				$other = null === $other ? $row : self::merge_rows( $other, $row, $add );
				continue;
			}
			$candidates[] = $row;
		}

		if ( count( $candidates ) > $limit ) {
			usort(
				$candidates,
				static function ( array $a, array $b ): int {
					$diff = (int) ( $b['requests'] ?? 0 ) <=> (int) ( $a['requests'] ?? 0 );
					return 0 !== $diff ? $diff : strcmp( (string) ( $a['label'] ?? '' ), (string) ( $b['label'] ?? '' ) );
				}
			);

			foreach ( array_slice( $candidates, $limit ) as $row ) {
				$other = null === $other
					? array_merge( $row, array( 'label' => TrafficDimensions::LABEL_OTHER ) )
					: self::merge_rows( $other, $row, $add );
			}

			$candidates = array_slice( $candidates, 0, $limit );
		}

		if ( null !== $other ) {
			$other['label'] = TrafficDimensions::LABEL_OTHER;
			$candidates[]   = $other;
		}

		return $candidates;
	}

	/**
	 * Sum two label rows' metrics, keeping the first row's bucket/label.
	 *
	 * @param array<string,mixed>                                                      $target
	 * @param array<string,mixed>                                                      $addition
	 * @param callable(array<string,mixed>,array<string,mixed>):array<string,int>|null $add      Metric adder; null = the TrafficMetrics one.
	 * @return array<string,mixed>
	 */
	private static function merge_rows( array $target, array $addition, ?callable $add = null ): array {
		if ( null !== $add ) {
			return array_merge( $target, $add( $target, $addition ) );
		}

		return array_merge(
			$target,
			TrafficMetrics::add( TrafficMetrics::from_row( $target ), TrafficMetrics::from_row( $addition ) )
		);
	}

	// ── Helpers ───────────────────────────────────────────────────────────────────

	/**
	 * Matched OWASP rule ids from the `$.owasp.rules` subtree
	 * {@see TrafficAggregatesRepository::raw_scored_rows()} extracts.
	 *
	 * Shape written by {@see \Durabl\Plugin\Waf\OWASP\OWASPFirewall}:
	 * `details.owasp.rules` is a list of integer rule ids (a request can match several).
	 * Stringified because `label` is a varchar and the reader resolves names by string id.
	 *
	 * @param string|null $rules JSON list as returned by JSON_EXTRACT.
	 * @return string[]
	 */
	private function owasp_rule_ids( ?string $rules ): array {
		if ( null === $rules || '' === $rules ) {
			return array();
		}

		$decoded = json_decode( $rules, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$ids = array();
		foreach ( $decoded as $rule_id ) {
			if ( is_int( $rule_id ) || ( is_string( $rule_id ) && '' !== $rule_id ) ) {
				$ids[] = (string) $rule_id;
			}
		}

		// A malformed blob could repeat an id; counting it twice would inflate the rule.
		return array_values( array_unique( $ids ) );
	}

	/** UTC datetime string → Unix timestamp, without touching the PHP timezone. */
	private function to_timestamp( string $datetime ): int {
		$timestamp = strtotime( $datetime . ' UTC' );
		return false === $timestamp ? time() : $timestamp;
	}
}
