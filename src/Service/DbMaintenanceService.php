<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\Query\TableMaintenance;
use Durabl\Plugin\Repository\TrafficAggregatesRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether tonight is the night to physically rebuild `request_logs`,
 * and owns everything {@see TableMaintenance} deliberately does not: the
 * gates, the density baseline, the failure backoff and the stored state.
 *
 * The problem it solves: retention `DELETE`s free rows all over a clustered
 * index keyed by a random UUID, and InnoDB hands those pages to the index's
 * free list rather than back to the tablespace. The file never shrinks, and
 * `DATA_FREE` — the metric one would reach for — reads **0** on a table that
 * has doubled in size. So the trigger here is *density*: bytes of table and
 * index per live row, compared against what the same table measured after its
 * last successful rebuild. A table carrying {@see DENSITY_TRIGGER}x the bytes
 * per row it used to is bloated, whatever `DATA_FREE` claims.
 *
 * Everything is deliberately conservative, because `OPTIMIZE TABLE` rewrites
 * the table into a temporary copy and takes a metadata lock to swap it in:
 *
 *  - only ever from the nightly cron, never from a user request;
 *  - not twice across concurrent callbacks within {@see ATTEMPT_FLOOR};
 *  - only on InnoDB with `innodb_file_per_table`, where the space actually
 *    comes back;
 *  - only between {@see MIN_TABLE_BYTES} and {@see MAX_TABLE_BYTES}, so small
 *    gains and unboundedly large automatic rebuilds are both excluded;
 *  - only while holding the rollup's advisory lock, so the DDL cannot land on
 *    top of a fold reading the same table;
 *  - and never twice in a row after an error — failures back off to a week.
 *
 * Every one of those gates reads the same stored state, which is therefore the
 * network's and not the blog's — see {@see self::OPTION_STATE}.
 *
 * A gate that is merely not met today is `skipped` and re-evaluated tomorrow;
 * only a server that refused something is `failed`/`unsupported` and backs off.
 *
 * The DDL is also the one step that can outlive its own process, so it is
 * bracketed by a `started_at` intent mark: written before the statement, cleared
 * on every path out, and read on the next run to tell a rebuild that was killed
 * (`interrupted`, backs off) from one still running beside us
 * (`attempt_in_flight`, skipped).
 */
class DbMaintenanceService {

	/**
	 * Single state option, **network-scoped** ({@see NetworkOptions}): its subject is one
	 * physical table, and the body that writes it runs once per network, in whichever blog
	 * won {@see \Durabl\Plugin\Cron\NetworkJobGuard::run_once()}. Per blog every gate
	 * above was narrower than the job enforcing it, and the winning blog changes from night
	 * to night — so each run consulted state the previous one never wrote: two full rebuilds
	 * 24 hours apart, and a backoff that never applied. Per *network* rather than per
	 * installation — the guard's own reach, and the widest `sitemeta` offers; the rollup
	 * lock sets no scope here, being per blog
	 * ({@see \Durabl\Plugin\Repository\TrafficAggregatesRepository::acquire_rollup_lock()}).
	 *
	 * `autoload = false` is stated for single-site, where the flag is honoured — nothing but
	 * the nightly cron reads this, which is also why it stays out of
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::prime_keys()}.
	 */
	public const OPTION_STATE = DURABL_PREFIX . 'request_logs_maintenance';

	/** Minimum spacing between two real DDL attempts, whatever the cron does. */
	private const ATTEMPT_FLOOR = 20 * HOUR_IN_SECONDS;

	/** Below this the rebuild is not worth a metadata lock. */
	private const MIN_TABLE_BYTES = 64 * 1024 * 1024;

	/** Above this a rebuild risks running long / needing too much scratch space. */
	private const MAX_TABLE_BYTES = 2 * 1024 * 1024 * 1024;

	/** Bytes-per-row multiple over the baseline that counts as bloated. */
	private const DENSITY_TRIGGER = 1.6;

	/** How long to wait for the rollup lock before giving tonight up. */
	private const ROLLUP_LOCK_TIMEOUT = 30;

	/**
	 * A rebuild still flagged as in flight after this long did not survive its
	 * process. Generous on purpose: the DDL itself is minutes at the very top of
	 * the size window, and calling a running rebuild dead would let a second one
	 * start beside it. Mirrors `Scanner\ScanStatus::STALE_LOCK_SECONDS`.
	 */
	private const ATTEMPT_STALE_AFTER = HOUR_IN_SECONDS;

	/** Backoff after consecutive failures; the last entry repeats. */
	private const BACKOFF_STEPS = array(
		24 * HOUR_IN_SECONDS,
		48 * HOUR_IN_SECONDS,
		96 * HOUR_IN_SECONDS,
		7 * DAY_IN_SECONDS,
	);

	/**
	 * Nightly entry point. Never throws: the caller has already run the
	 * retention purge, and a maintenance problem must not undo that or escape
	 * into the request that happened to trigger WP-Cron.
	 *
	 * @param int|null $now Unix timestamp; injected by tests.
	 * @return array<string,mixed> The persisted state. Returned for the tests, which
	 *                             are its only reader — nothing surfaces {@see OPTION_STATE}
	 *                             to the user, and the plugin ships no WP-CLI commands.
	 */
	public function maybe_optimize_request_logs( ?int $now = null ): array {
		$now = null === $now ? time() : $now;

		try {
			return $this->evaluate( $now );
		} catch ( \Throwable $e ) {
			// Redacted, not raw: a driver exception can quote the failing
			// statement, and no log line may carry SQL or the schema name.
			Logger::log_error(
				'Request-log table maintenance failed.',
				array( 'error' => TableMaintenance::redact( $e->getMessage() ) )
			);

			return $this->record_failure( $this->load_state(), $now, 'exception', '' );
		}
	}

	/**
	 * The gate chain. Every branch returns the state it persisted, so a test
	 * can assert both the verdict and that no DDL followed.
	 *
	 * @return array<string,mixed>
	 */
	private function evaluate( int $now ): array {
		$state = $this->load_state();

		// 0. A rebuild marked as started but never finished. The DDL is the one
		// step here that can outlive its own process — minutes of work under a
		// PHP-FPM request_terminate_timeout, an OOM kill or a reboot — and none
		// of the paths below would have run. Without this the state would still
		// read exactly as it did yesterday, every gate would open again, and the
		// same rebuild would be re-issued every night forever.
		if ( $state['started_at'] > 0 ) {
			if ( ( $now - $state['started_at'] ) < self::ATTEMPT_STALE_AFTER ) {
				// Fresh mark: another callback is most likely inside the DDL right
				// now. The rollup lock would stop us anyway, but its state is not
				// ours to overwrite.
				return $this->record_skip( $state, 'attempt_in_flight' );
			}

			// The attempt happened when it was marked, not when we noticed; the
			// backoff, however, runs from now, since that is the soonest anything
			// could have been learned. Hence the timestamp is set here rather than
			// through record_failure()'s `$attempted` flag.
			$state['last_attempt_at'] = $state['started_at'];

			return $this->record_failure( $state, $now, 'interrupted', '' );
		}

		// 1. Two rebuilds in one day are never right, however often cron fires.
		if ( $state['last_attempt_at'] > 0 && ( $now - $state['last_attempt_at'] ) < self::ATTEMPT_FLOOR ) {
			return $this->record_skip( $state, 'attempt_floor' );
		}

		// 2. A previous failure is still cooling down.
		if ( $state['next_retry_at'] > $now ) {
			return $this->record_skip( $state, 'backoff' );
		}

		// 3-4. Storage metadata. Absent means the host denies information_schema
		// or the table is gone — either way we cannot judge, so back off rather
		// than probe every night.
		$meta = TableMaintenance::metadata();
		if ( null === $meta ) {
			return $this->record_failure( $state, $now, 'metadata_unavailable', '', 'unsupported' );
		}

		if ( 'innodb' !== strtolower( $meta['engine'] ) ) {
			return $this->record_skip( $state, 'engine_not_innodb' );
		}

		// Without per-table files the freed pages stay in the shared tablespace
		// and the filesystem gets nothing back — the rebuild would be all cost.
		$file_per_table = TableMaintenance::file_per_table_enabled();
		if ( null === $file_per_table ) {
			return $this->record_failure( $state, $now, 'file_per_table_unavailable', '', 'unsupported' );
		}
		if ( ! $file_per_table ) {
			return $this->record_skip( $state, 'file_per_table_disabled' );
		}

		// Both reads that can report `unsupported` answered, so a run of them has
		// ended here. Carrying its count forward would escalate the backoff across
		// failures with healthy nights in between, and BACKOFF_STEPS promises
		// *consecutive*. A `failed` run is about the DDL itself, so it stands until
		// a rebuild actually succeeds.
		//
		// Keyed off `failure_kind`, not `status`: every skip overwrites `status`,
		// including the `backoff` one above, which lands before either read. A
		// single night of cooling down would otherwise erase what kind of failure
		// the counter belongs to, and it would then only ever be reset by a
		// successful rebuild — on a host that never runs one, never.
		if ( 'unsupported' === $state['failure_kind'] ) {
			$state['failure_count'] = 0;
			$state['failure_kind']  = '';
		}

		// 5-6. Size window.
		$total = $meta['data_length'] + $meta['index_length'];
		if ( $total < self::MIN_TABLE_BYTES ) {
			return $this->record_skip( $state, 'too_small' );
		}
		// Unlike every other skip here, this one is terminal in practice: a table
		// past the ceiling does not shrink on its own, so maintenance stays off
		// for good and the rebuild becomes a manual job. Nothing reports that —
		// see the note on the return value of maybe_optimize_request_logs().
		if ( $total > self::MAX_TABLE_BYTES ) {
			return $this->record_skip( $state, 'too_large' );
		}

		// 7. Exact count — only now, after the cheap gates.
		$rows = TableMaintenance::count_rows();
		if ( null === $rows ) {
			return $this->record_failure( $state, $now, 'count_unavailable', '', 'unsupported' );
		}
		if ( 0 === $rows ) {
			// Nothing to measure and nothing to reclaim; drop a baseline that
			// now describes a table that no longer exists in that shape.
			unset( $state['baseline_bytes_per_row'] );
			return $this->record_skip( $state, 'empty_table' );
		}

		$density         = $total / $rows;
		$state['before'] = $this->measurement( $rows, $meta, $density );
		// A fresh `before` retires the `after` of whatever ran last: keeping it
		// would present two readings taken days apart as one before/after pair.
		$state['after'] = array();

		// 8. Density against the baseline. The first eligible run rebuilds once:
		// otherwise an already-bloated table becomes its own "normal" and may never
		// cross the trigger. A prior successful rebuild with a missing post-read is
		// different — today's reading already describes the compacted table, so use
		// it rather than rebuilding the same data again.
		if ( ! isset( $state['baseline_bytes_per_row'] ) ) {
			if ( 'success' === $state['status'] && 'optimized' === $state['reason'] && $state['last_success_at'] > 0 ) {
				$state['baseline_bytes_per_row'] = $density;
				return $this->record_skip( $state, 'baseline_recorded' );
			}

			return $this->optimize_under_lock( $state, $now );
		}

		if ( $density <= $state['baseline_bytes_per_row'] * self::DENSITY_TRIGGER ) {
			return $this->record_skip( $state, 'density_below_threshold' );
		}

		return $this->optimize_under_lock( $state, $now );
	}

	/**
	 * Take the rollup's advisory lock, run the one permitted DDL, release on
	 * every path. Sharing the rollup's lock — rather than inventing a second
	 * one — is what keeps the rebuild from swapping the table out under a fold
	 * that is mid-read.
	 *
	 * That lock is named per blog, so it covers the fold of the blog this run
	 * won the window in and no other. The rebuild is online, so a fold elsewhere
	 * keeps reading and only the final swap blocks it, briefly.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	private function optimize_under_lock( array $state, int $now ): array {
		if ( ! TrafficAggregatesRepository::acquire_rollup_lock( self::ROLLUP_LOCK_TIMEOUT, true ) ) {
			// The rollup runs every minute; losing one night to it is normal and
			// is not a failure, so no backoff — tomorrow tries again.
			//
			// Strict mode also folds `GET_LOCK` answering NULL into this branch, so
			// the reason names the overwhelmingly likely cause rather than what was
			// actually proven. Deliberate: a server with no working named locks is
			// not something this gate can fix — the rollup itself treats NULL as
			// acquired by design — and telling the two apart would cost the
			// repository's shared API a third state for it.
			return $this->record_skip( $state, 'rollup_lock_busy' );
		}

		try {
			// A second callback can pass the cheap gates while this one waits for
			// the lock, so every decision from here on is made on freshly read
			// state — otherwise two callers could rebuild the table back-to-back.
			// Re-read into `$state` rather than a second variable: the only thing
			// the in-memory copy holds that the option does not is tonight's
			// `before` reading, which is carried over because it describes the
			// table exactly as the gates saw it.
			$measured        = $state['before'];
			$state           = $this->load_state();
			$state['before'] = $measured;
			$state['after']  = array();

			if ( $state['last_attempt_at'] > 0 && ( $now - $state['last_attempt_at'] ) < self::ATTEMPT_FLOOR ) {
				return $this->record_skip( $state, 'attempt_floor' );
			}
			if ( $state['next_retry_at'] > $now ) {
				return $this->record_skip( $state, 'backoff' );
			}

			// Write the intent before the DDL, clear it on every path out. An
			// unclosed mark is the only trace a killed rebuild leaves behind —
			// see the `started_at` branch in evaluate().
			$state['started_at'] = $now;
			$this->save_state( $state );

			try {
				$result = TableMaintenance::optimize();
			} catch ( \Throwable $e ) {
				Logger::log_error(
					'Request-log table maintenance failed.',
					array( 'error' => TableMaintenance::redact( $e->getMessage() ) )
				);

				return $this->record_failure( $state, $now, 'exception', '' );
			}

			if ( ! $result['ok'] ) {
				// A guard that could not be installed is the server refusing a
				// prerequisite before the DDL — the same kind of answer as a denied
				// `information_schema`, and classified with it so a host that always
				// refuses it does not look like a table that keeps failing to rebuild.
				$reason = $result['attempted'] ? 'optimize_failed' : 'session_guard_failed';
				$status = $result['attempted'] ? 'failed' : 'unsupported';

				Logger::log_warning(
					'Request-log table optimize did not complete.',
					array(
						'reason'  => $reason,
						'message' => $result['message'],
					)
				);

				return $this->record_failure( $state, $now, $reason, $result['message'], $status, $result['attempted'] );
			}

			// Persist the attempt and its post-rebuild baseline before releasing
			// the lock; a waiter must observe this completed run before deciding.
			return $this->record_success( $state, $now, $result['message'] );
		} finally {
			TrafficAggregatesRepository::release_rollup_lock();
		}
	}

	/**
	 * Persist a success and re-derive the baseline.
	 *
	 * The new baseline must come from a fresh read: the whole point is to learn
	 * what this table weighs per row once compacted, and the pre-rebuild
	 * numbers describe exactly the state we just got rid of. If the re-read
	 * fails we keep the old baseline rather than invent one.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	private function record_success( array $state, int $now, string $message ): array {
		$state['status']          = 'success';
		$state['reason']          = 'optimized';
		$state['last_attempt_at'] = $now;
		$state['last_success_at'] = $now;
		$state['next_retry_at']   = 0;
		$state['failure_count']   = 0;
		$state['failure_kind']    = '';
		$state['message']         = $message;
		$state['after']           = array();
		$state['started_at']      = 0;

		$meta = TableMaintenance::metadata();
		$rows = TableMaintenance::count_rows();

		if ( null !== $meta && null !== $rows ) {
			if ( $rows > 0 ) {
				$density                         = ( $meta['data_length'] + $meta['index_length'] ) / $rows;
				$state['baseline_bytes_per_row'] = $density;
				$state['after']                  = $this->measurement( $rows, $meta, $density );
			} else {
				// An emptied table has no bytes-per-row to speak of; keeping the
				// old figure would compare tomorrow's rows against a dead profile.
				unset( $state['baseline_bytes_per_row'] );
				$state['after'] = $this->measurement( 0, $meta, 0.0 );
			}
		}

		return $this->save_state( $state );
	}

	/**
	 * Persist a gate that did not open. Not an error: nothing is retried
	 * sooner or later because of it, and the failure counter is untouched.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	private function record_skip( array $state, string $reason ): array {
		$state['status']  = 'skipped';
		$state['reason']  = $reason;
		$state['message'] = '';

		return $this->save_state( $state );
	}

	/**
	 * Persist a real failure and extend the backoff. `last_attempt_at` only
	 * moves when the DDL itself was attempted — a metadata read that the host
	 * refused must not also consume tonight's attempt slot for tomorrow.
	 *
	 * `failure_kind` shadows `$status` in a field no skip touches, so the run the
	 * counter belongs to survives a night spent cooling down — see evaluate().
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	private function record_failure( array $state, int $now, string $reason, string $message, string $status = 'failed', bool $attempted = false ): array {
		// The stored state reads `failure_count` as a non-negative int (non_negative_int()).
		$failures = (int) $state['failure_count'] + 1;

		$state['status']        = $status;
		$state['reason']        = $reason;
		$state['message']       = $message;
		$state['failure_count'] = $failures;
		$state['failure_kind']  = $status;
		$state['next_retry_at'] = $now + $this->backoff( $failures );
		$state['started_at']    = 0;

		if ( $attempted ) {
			$state['last_attempt_at'] = $now;
		}

		return $this->save_state( $state );
	}

	/** Backoff for the n-th consecutive failure; the last step repeats forever. */
	private function backoff( int $failures ): int {
		$index = max( 0, min( count( self::BACKOFF_STEPS ) - 1, $failures - 1 ) );

		return self::BACKOFF_STEPS[ $index ];
	}

	/**
	 * One `before`/`after` reading. `data_free` is carried for diagnostics
	 * only — see the class docblock for why it must never gate anything.
	 *
	 * @param array{engine:string, data_length:int, index_length:int, data_free:int} $meta
	 * @return array<string,int|float>
	 */
	private function measurement( int $rows, array $meta, float $density ): array {
		return array(
			'rows'          => $rows,
			'data_length'   => $meta['data_length'],
			'index_length'  => $meta['index_length'],
			'data_free'     => $meta['data_free'],
			'bytes_per_row' => $density,
		);
	}

	/**
	 * Read and normalize the state. Anything malformed — a truncated option, a
	 * hand-edited row, a value from a future shape — collapses to the default
	 * rather than reaching a gate as a string or a negative number.
	 *
	 * @return array<string,mixed>
	 */
	private function load_state(): array {
		$stored = NetworkOptions::get( self::OPTION_STATE, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$status = isset( $stored['status'] ) ? (string) $stored['status'] : 'never';
		if ( ! in_array( $status, array( 'never', 'success', 'skipped', 'failed', 'unsupported' ), true ) ) {
			$status = 'never';
		}

		$state = array(
			'status'          => $status,
			'reason'          => isset( $stored['reason'] ) ? (string) $stored['reason'] : '',
			'last_attempt_at' => $this->non_negative_int( $stored['last_attempt_at'] ?? null ),
			'last_success_at' => $this->non_negative_int( $stored['last_success_at'] ?? null ),
			'next_retry_at'   => $this->non_negative_int( $stored['next_retry_at'] ?? null ),
			'failure_count'   => $this->non_negative_int( $stored['failure_count'] ?? null ),
			// Which kind of run `failure_count` belongs to, kept apart from
			// `status` because every skip overwrites that. Falls back to `status`
			// for a state written before this field existed.
			'failure_kind'    => $this->failure_kind( $stored, $status ),
			// Non-zero only while a rebuild is in flight; see evaluate().
			'started_at'      => $this->non_negative_int( $stored['started_at'] ?? null ),
			'before'          => is_array( $stored['before'] ?? null ) ? $stored['before'] : array(),
			'after'           => is_array( $stored['after'] ?? null ) ? $stored['after'] : array(),
			'message'         => isset( $stored['message'] ) ? (string) $stored['message'] : '',
		);

		// A non-positive baseline would make every table look bloated (or none):
		// absent is the honest representation, and it re-measures next run.
		$baseline = $stored['baseline_bytes_per_row'] ?? null;
		if ( is_numeric( $baseline ) && (float) $baseline > 0 ) {
			$state['baseline_bytes_per_row'] = (float) $baseline;
		}

		return $state;
	}

	/**
	 * The stored `failure_kind`, or the best guess for a state written before the
	 * field existed: only `failed`/`unsupported` carry a counter, and a status of
	 * either is the same claim the field would have made.
	 *
	 * @param array<string,mixed> $stored
	 */
	private function failure_kind( array $stored, string $status ): string {
		$kind = isset( $stored['failure_kind'] )
			? (string) $stored['failure_kind']
			: $status;

		return in_array( $kind, array( 'failed', 'unsupported' ), true ) ? $kind : '';
	}

	/**
	 * A stored timestamp/counter as a sane int — a negative or non-numeric one
	 * would arm a gate backwards.
	 *
	 * @param mixed $value
	 */
	private function non_negative_int( $value ): int {
		if ( ! is_numeric( $value ) ) {
			return 0;
		}

		return max( 0, (int) $value );
	}

	/**
	 * Persist and hand back the state, so every branch returns exactly what it
	 * stored.
	 *
	 * @param array<string,mixed> $state
	 * @return array<string,mixed>
	 */
	private function save_state( array $state ): array {
		NetworkOptions::update( self::OPTION_STATE, $state, false );

		return $state;
	}
}
