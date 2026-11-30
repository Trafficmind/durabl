<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanPathQueueItem;
use Durabl\Plugin\Repository\ScanFileStateRepository;
use Durabl\Plugin\Repository\ScanPathQueueRepository;
use Durabl\Plugin\Scanner\Checks\FileIndexCheck;
use Durabl\Plugin\Scanner\ScanFileClassifier;
use Durabl\Plugin\Scanner\ScanPathPolicy;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanPerformance;
use Durabl\Plugin\Tools\Filesystem\SortedTreeWalker;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * The filesystem half of change detection: resumable "generations" that stat()
 * every monitored file, compare `(size, mtime)` with the stored baseline and
 * queue what is new or modified. Catches what no WordPress hook sees — FTP/SFTP,
 * shell, another plugin's direct writes, a rename.
 *
 * Nothing here reads or hashes a file. A changed path is queued *before* its
 * baseline row is updated, so a failed enqueue leaves the old baseline and the
 * next generation finds the change again.
 *
 * A generation walks (`walk`), then, only if the walk was complete *and* it is a
 * reconciling one, reconciles the rows it did not see (`reconcile`). An unseen row
 * is not evidence of deletion: ScanPathPolicy decides between a proven absence
 * (finding resolved `deleted`), a file that left the monitoring scope (row
 * dropped, finding kept active and unmonitored) and an absence it cannot prove
 * (row kept). An incomplete, abandoned or failed generation reconciles nothing.
 *
 * **Only a reconciling generation writes a row nothing changed.** `last_seen_token`
 * is the mark reconcile reads, and stamping it is the whole reason an unchanged
 * file costs a write: detecting a change needs `(size, mtime)` compared, which is a
 * read. Stamping every monitored file every DELTA_INTERVAL put the table's whole row
 * count through redo — and, where it is on, the binlog — 96 times a day for a column
 * (`updated_at`) nothing reads and a mark only the deletion sweep uses. So an
 * ordinary generation writes what it saw change and nothing else, and the mark is
 * refreshed on the RECONCILE_INTERVAL. What that costs is deletion latency, and only
 * for a path nothing queued: the worker confirms a deletion for every path that
 * reaches the queue, and `delete_attachment` queues one.
 *
 * Scheduler-agnostic: the caller holds the `scan_delta` lock and books ticks.
 */
class FileDeltaScanService {

	public const OPTION_CHECKPOINT     = DURABL_PREFIX . 'scan_delta_checkpoint';
	public const OPTION_PRIORITY_ROOTS = DURABL_PREFIX . 'scan_delta_priority_roots';

	/** Seconds between the end of one generation and the start of the next. */
	public const DELTA_INTERVAL = 900;

	/** A generation older than this is abandoned without reconciliation. */
	public const DELTA_MAX_AGE = 6 * 3600;

	/**
	 * How often a generation refreshes `last_seen_token` on every monitored file and
	 * sweeps for deletions. The interval is the write budget: at DELTA_INTERVAL it was
	 * the whole table 96 times a day. A baseline always reconciles — it has to write
	 * every row anyway.
	 */
	public const RECONCILE_INTERVAL = 6 * 3600;

	/** Paths per baseline comparison / enqueue batch. */
	public const BATCH_SIZE = 500;

	/** Subtree roots waiting for a restricted pass. */
	public const MAX_PRIORITY_ROOTS = 50;

	/**
	 * Key in the priority-roots option meaning "start the next generation as soon
	 * as possible" (the roots overflowed). Never a path: normalize_rel() rejects ''.
	 */
	private const OVERFLOW_KEY = '';

	public const STATE_IDLE                  = 'idle';
	public const STATE_RUNNING               = 'running';
	public const STATE_COMPLETE              = 'complete';
	public const STATE_COMPLETED_WITH_ERRORS = 'completed_with_errors';
	public const STATE_ABANDONED             = 'abandoned';
	public const STATE_ERROR                 = 'error';

	/** @var ScanFileClassifier */
	private $classifier;
	/** @var ScanPathPolicy */
	private $policy;
	/** @var SortedTreeWalker */
	private $walker;
	/** @var ScanFileStateRepository */
	private $state;
	/** @var ScanPathQueueRepository */
	private $queue;
	/** @var IncrementalFindingsService */
	private $findings;

	public function __construct(
		ScanFileClassifier $classifier,
		ScanPathPolicy $policy,
		SortedTreeWalker $walker,
		ScanFileStateRepository $state,
		ScanPathQueueRepository $queue,
		IncrementalFindingsService $findings
	) {
		$this->classifier = $classifier;
		$this->policy     = $policy;
		$this->walker     = $walker;
		$this->state      = $state;
		$this->queue      = $queue;
		$this->findings   = $findings;
	}

	/**
	 * Advances the current generation by one bounded step, starting a new one when
	 * one is due.
	 *
	 * @return string STATE_IDLE when nothing was due, STATE_RUNNING while a
	 *                generation continues, or the state it finished with.
	 */
	public function run_step( int $budget_seconds ): string {
		$cp  = $this->checkpoint();
		$now = $this->now();

		try {
			if ( 'idle' === $cp['phase'] ) {
				$overflow = array_key_exists( self::OVERFLOW_KEY, $this->priority_roots() );
				if ( $now < $cp['next_generation_at'] && ! $overflow ) {
					return self::STATE_IDLE;
				}
				if ( $overflow ) {
					$this->change_roots(
						static function ( array $roots ): array {
							return array_diff_key( $roots, array( self::OVERFLOW_KEY => true ) );
						}
					);
				}
				$cp = $this->start( $cp, $now );
			} elseif ( $now - $cp['started_at'] > self::DELTA_MAX_AGE ) {
				return $this->finish( $cp, self::STATE_ABANDONED, $now );
			} elseif ( 'walk' === $cp['phase'] && $this->fingerprint() !== $cp['fingerprint'] ) {
				// The policy changed mid-walk: files it newly brings into scope would read
				// as NEW outside baseline mode. Restart now; the new generation is a baseline.
				return $this->finish( $cp, self::STATE_ABANDONED, $now, true );
			}

			$deadline = microtime( true ) + max( 1, $budget_seconds );
			if ( 'walk' === $cp['phase'] ) {
				$cp = $this->step_walk( $cp, $deadline );
			}
			if ( 'reconcile' === $cp['phase'] && microtime( true ) < $deadline ) {
				$cp = $this->step_reconcile( $cp, $deadline );
			}
			if ( isset( $cp['finished'] ) ) {
				return $this->finish( $cp, (string) $cp['finished'], $this->now() );
			}

			$cp['updated_at'] = $this->now();
			$this->save( $cp );
			return self::STATE_RUNNING;
		} catch ( \Throwable $e ) {
			return $this->fail( $cp, $e );
		}
	}

	/**
	 * Registers a subtree a WordPress event changed (plugin/theme/core update) for
	 * a restricted pass. Bounded: past MAX_PRIORITY_ROOTS the next full generation
	 * is brought forward instead. Called from hooks, outside the `scan_delta` lock,
	 * so it only ever touches the roots option, and only through change_roots().
	 */
	public function add_priority_root( string $rel_prefix ): void {
		$rel = $this->policy->normalize_rel( $rel_prefix );
		if ( null === $rel ) {
			return;
		}
		$this->change_roots(
			static function ( array $roots ) use ( $rel ): array {
				if ( isset( $roots[ $rel ] ) ) {
					return $roots;
				}
				if ( count( array_diff_key( $roots, array( self::OVERFLOW_KEY => true ) ) ) >= self::MAX_PRIORITY_ROOTS ) {
					$roots[ self::OVERFLOW_KEY ] = '';
					return $roots;
				}
				$roots[ $rel ] = '';
				return $roots;
			}
		);
	}

	/**
	 * Restricted passes over the queued priority roots, within the budget.
	 * Queues NEW and MODIFIED files under each root (no baseline rule — an event
	 * means a real change), stamps them with the active generation's token, and
	 * never reconciles or touches the generation's cursor.
	 */
	public function run_priority_roots( int $budget_seconds ): void {
		$roots = array_diff_key( $this->priority_roots(), array( self::OVERFLOW_KEY => true ) );
		if ( empty( $roots ) ) {
			return;
		}

		$cp = $this->checkpoint();
		// Only a generation that will reconcile has a mark worth defending: a row this
		// pass writes while that generation's sweep is running would otherwise read as
		// unseen and be dropped. Outside one there is nothing to protect and nothing to
		// stamp, so unchanged rows cost no write here either.
		$token    = ( 'idle' !== $cp['phase'] && ! empty( $cp['reconcile'] ) ) ? (string) $cp['token'] : null;
		$deadline = microtime( true ) + max( 1, $budget_seconds );

		// Only what this pass did is written back — onto a fresh read, so a root a
		// hook added meanwhile survives.
		$done   = array();
		$paused = array();
		foreach ( $roots as $rel => $cursor ) {
			$incomplete = false;
			$result     = $this->walk_and_flush(
				array( $this->classifier->abspath_root() . $rel ),
				'' !== $cursor ? $cursor : null,
				$token,
				false,
				$deadline,
				$incomplete
			);
			if ( null === $result['cursor'] ) {
				$done[ $rel ] = true;
				continue;
			}
			$paused[ $rel ] = $result['cursor'];
			break;
		}

		$this->change_roots(
			static function ( array $current ) use ( $done, $paused ): array {
				$current = array_diff_key( $current, $done );
				foreach ( $paused as $rel => $cursor ) {
					if ( isset( $current[ $rel ] ) ) {
						$current[ $rel ] = $cursor;
					}
				}
				return $current;
			}
		);
	}

	/** Whether a step or restricted pass has something to do now. */
	public function has_work(): bool {
		$cp = $this->checkpoint();
		return 'idle' !== $cp['phase'] || $this->now() >= $cp['next_generation_at'] || ! empty( $this->priority_roots() );
	}

	/** Seconds until the next generation is due; 0 while there is work now. */
	public function seconds_until_due(): int {
		if ( $this->has_work() ) {
			return 0;
		}

		return max( 0, (int) $this->checkpoint()['next_generation_at'] - $this->now() );
	}

	/**
	 * Opens a generation: a fresh token, and baseline mode on the first one or
	 * when the monitoring policy changed (NEW files are then recorded, not queued).
	 *
	 * @param array<string,mixed> $cp
	 * @return array<string,mixed>
	 */
	private function start( array $cp, int $now ): array {
		$fingerprint = $this->fingerprint();
		$last        = $cp['last_completed'];

		$cp['phase']      = 'walk';
		$cp['token']      = bin2hex( random_bytes( 16 ) );
		$cp['cursor']     = '';
		$cp['incomplete'] = false;
		$cp['baseline']   = null === $last || ( $last['fingerprint'] ?? '' ) !== $fingerprint;
		// A baseline records every row regardless, so it reconciles too; otherwise the
		// mark — and the sweep that reads it — is due on its own, longer interval.
		$cp['reconcile']   = $cp['baseline'] || ( $now - (int) $cp['reconciled_at'] ) >= self::RECONCILE_INTERVAL;
		$cp['fingerprint'] = $fingerprint;
		$cp['started_at']  = $now;
		$cp['counts']      = array(
			'new'      => 0,
			'modified' => 0,
			'deleted'  => 0,
			'left'     => 0,
		);
		return $cp;
	}

	/**
	 * One bounded walk step of the current generation.
	 *
	 * @param array<string,mixed> $cp
	 * @return array<string,mixed>
	 */
	private function step_walk( array $cp, float $deadline ): array {
		$incomplete = (bool) $cp['incomplete'];

		$result = $this->walk_and_flush(
			array( $this->classifier->abspath_root() ),
			'' !== $cp['cursor'] ? (string) $cp['cursor'] : null,
			empty( $cp['reconcile'] ) ? null : (string) $cp['token'],
			(bool) $cp['baseline'],
			$deadline,
			$incomplete,
			$cp['counts']
		);

		$cp['incomplete'] = $incomplete;

		if ( null !== $result['cursor'] ) {
			$cp['cursor'] = $result['cursor'];
			return $cp;
		}
		if ( $incomplete ) {
			$cp['finished'] = self::STATE_COMPLETED_WITH_ERRORS;
			return $cp;
		}
		if ( empty( $cp['reconcile'] ) ) {
			// Nothing was stamped, so there is no unseen set to read: the walk was the
			// whole generation.
			$cp['finished'] = self::STATE_COMPLETE;
			return $cp;
		}
		$cp['phase']  = 'reconcile';
		$cp['cursor'] = 0;
		return $cp;
	}

	/**
	 * Walks from $resume_after, comparing and flushing in batches, until the tree
	 * is exhausted or the deadline passes.
	 *
	 * The deadline is enforced by the walker, not by this loop: the file filter runs
	 * inside it, so a subtree that matches nothing (a media library while non-code
	 * formats are out of scope) never reaches this body and a check here would let one
	 * step run until the whole subtree was traversed — past PHP's execution limit, with
	 * no cursor written, so every later step redid it and the generation never ended.
	 *
	 * @param string[]                 $roots
	 * @param string|null              $token  Null stamps nothing, and only changed rows are written.
	 * @param array<string,int>|null   $counts Tallies of new/modified paths, updated in place.
	 * @return array{cursor:?string} The path the walk paused on, null when the tree was exhausted.
	 */
	private function walk_and_flush( array $roots, ?string $resume_after, ?string $token, bool $baseline, float $deadline, bool &$incomplete, ?array &$counts = null ): array {
		$root_real = rtrim( $this->classifier->abspath_root(), '/' );
		$top_level = ScanGeneral::is_enabled( ScanGeneral::OPTION_SCAN_OUTSIDE_WORDPRESS ) ? null : $this->classifier->walk_top_level();

		$dir_filter  = static function ( string $abs ) use ( $top_level, $root_real ): bool {
			return null === $top_level || dirname( $abs ) !== $root_real || isset( $top_level[ basename( $abs ) ] );
		};
		$file_filter = function ( string $abs ): bool {
			$rel = $this->policy->rel_from_abs( $abs );
			return null !== $rel && $this->policy->validate_logical( $rel )['ok'];
		};
		$follow_dir  = function ( string $abs, string $real ): bool {
			return $this->policy->within_allowed_roots( rtrim( $real, '/' ) . '/' );
		};

		$stop       = static function () use ( $deadline ): bool {
			return microtime( true ) >= $deadline;
		};
		$stopped_at = null;

		$batch = array();
		foreach ( $this->walker->walk( $roots, $resume_after, $dir_filter, $file_filter, $incomplete, $follow_dir, $stop, $stopped_at ) as $abs ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A file may vanish between the listing and the stat; that is an incomplete walk, not an error.
			$stat = @stat( $abs );
			if ( false === $stat ) {
				$incomplete = true;
				continue;
			}
			$batch[ $abs ] = array(
				'rel_path' => (string) $this->policy->rel_from_abs( $abs ),
				'size'     => (int) $stat['size'],
				'mtime'    => (int) $stat['mtime'],
			);
			if ( count( $batch ) >= self::BATCH_SIZE ) {
				$this->flush( $batch, $token, $baseline, $incomplete, $counts );
				$batch = array();
			}
		}
		// Everything ordering at or before the pause is flushed here, so the cursor the
		// walker stopped on is written only once its own batch reached the baseline.
		$this->flush( $batch, $token, $baseline, $incomplete, $counts );
		return array( 'cursor' => $stopped_at );
	}

	/**
	 * Queues the changed rows of a batch, then records what has to be recorded: the
	 * whole batch while a token is being stamped, the changed rows alone otherwise.
	 * Rows whose enqueue failed keep their old baseline, and the generation is marked
	 * incomplete, so the change is found again.
	 *
	 * @param array<string,array{rel_path:string,size:int,mtime:int}> $batch
	 * @param string|null                                            $token  Null stamps nothing.
	 * @param array<string,int>|null                                 $counts
	 */
	private function flush( array $batch, ?string $token, bool $baseline, bool &$incomplete, ?array &$counts ): void {
		if ( empty( $batch ) ) {
			return;
		}
		$known   = $this->state->stat_by_hashes(
			array_map(
				static function ( array $r ): string {
					return md5( $r['rel_path'] );
				},
				array_values( $batch )
			)
		);
		$changed = array();
		foreach ( $batch as $abs => $row ) {
			$was = $known[ md5( $row['rel_path'] ) ] ?? null;
			if ( null === $was ) {
				if ( ! $baseline ) {
					$changed[ $abs ] = 'new';
				}
			} elseif ( $was['size'] !== $row['size'] || $was['mtime'] !== $row['mtime'] ) {
				$changed[ $abs ] = 'modified';
			}
		}

		if ( ! empty( $changed ) ) {
			$paths = array_map(
				static function ( string $abs ) use ( $batch ): string {
					return $batch[ $abs ]['rel_path'];
				},
				array_keys( $changed )
			);
			if ( $this->queue->enqueue( $paths, ScanPathQueueItem::SOURCE_DELTA, $this->now() ) ) {
				foreach ( $changed as $kind ) {
					if ( null !== $counts ) {
						++$counts[ $kind ];
					}
				}
			} else {
				$incomplete = true;
				$batch      = array_diff_key( $batch, $changed );
			}
		}

		// Without a stamp an unchanged row has nothing to record: its stored
		// `(size, mtime)` is already what the next comparison reads. `$batch` has lost
		// the rows whose enqueue failed, so neither branch can advance their baseline.
		$write = null !== $token ? $batch : array_intersect_key( $batch, $changed );
		if ( ! empty( $write ) && ! $this->state->upsert_batch( $token, array_values( $write ), $this->now() ) ) {
			$incomplete = true;
		}
	}

	/**
	 * Reconciles the rows the complete walk did not see, one chunk at a time.
	 *
	 * @param array<string,mixed> $cp
	 * @return array<string,mixed>
	 */
	private function step_reconcile( array $cp, float $deadline ): array {
		$token = (string) $cp['token'];
		while ( microtime( true ) < $deadline ) {
			$rows = $this->state->unseen_after( (int) $cp['cursor'], $token, ScanFileStateRepository::CHUNK );
			if ( empty( $rows ) ) {
				$cp['finished'] = self::STATE_COMPLETE;
				return $cp;
			}

			$outcome = array();
			foreach ( $rows as $id => $rel ) {
				$verdict = $this->policy->validate_logical( $rel );
				if ( ! $verdict['ok'] ) {
					$outcome[ $id ] = 'left';
					continue;
				}
				$missing = $this->policy->confirm_missing( $verdict['logical_abs'] );
				if ( ScanPathPolicy::MISSING_CONFIRMED === $missing ) {
					$outcome[ $id ] = 'deleted';
				} elseif ( ScanPathPolicy::MISSING_EXISTS === $missing ) {
					$outcome[ $id ] = 'left';
				}
				// Unverifiable: the row stays for the next complete generation.
			}

			$removed = $this->state->delete_unseen( array_keys( $outcome ), $token );
			if ( null === $removed ) {
				throw new \RuntimeException( 'scan_file_state reconcile delete failed' );
			}
			$now   = $this->now();
			$retry = array();
			foreach ( $removed as $id ) {
				$recorded = 'deleted' === $outcome[ $id ]
					? $this->findings->resolve_deleted( $rows[ $id ], $now )
					: $this->findings->mark_unmonitored( $rows[ $id ], $now );
				if ( ! $recorded ) {
					// The state row is gone; the worker re-checks the path and records it.
					$retry[] = $rows[ $id ];
				}
				++$cp['counts'][ $outcome[ $id ] ];
			}
			if ( ! empty( $retry ) ) {
				$this->queue->enqueue( $retry, ScanPathQueueItem::SOURCE_RECONCILE, $now );
			}
			$cp['cursor'] = (int) max( array_keys( $rows ) );
		}
		return $cp;
	}

	/**
	 * Closes the generation and schedules the next one.
	 *
	 * @param array<string,mixed> $cp
	 */
	private function finish( array $cp, string $state, int $now, bool $restart = false ): string {
		$closed = $this->closed( $cp, $state, $now );
		if ( $restart ) {
			$closed['next_generation_at'] = $now;
		}
		$this->save( $closed );
		// The tallies travel under `count`: LogSanitizer drops every top-level key it
		// does not whitelist, and `new`/`modified`/`left` are not (nor should be) on it.
		Logger::log_info(
			'Incremental scan: delta generation finished.',
			array(
				'state' => $state,
				'count' => (array) ( $cp['counts'] ?? array() ),
			)
		);
		return $state;
	}

	/**
	 * An uncaught failure: the generation is dropped without reconciling, and only
	 * its state leaves this class; the detail goes to the log.
	 *
	 * @param array<string,mixed> $cp
	 */
	private function fail( array $cp, \Throwable $e ): string {
		$this->save( $this->closed( $cp, self::STATE_ERROR, $this->now() ) );
		Logger::log_warning(
			'Incremental scan: delta generation failed.',
			array(
				'exception' => get_class( $e ),
				'error'     => $e->getMessage(),
			)
		);
		return self::STATE_ERROR;
	}

	/**
	 * The idle checkpoint after a generation ends in $state. Only a finished walk
	 * (complete or with errors) becomes the baseline reference for the next one.
	 *
	 * @param array<string,mixed> $cp
	 * @return array<string,mixed>
	 */
	private function closed( array $cp, string $state, int $now ): array {
		$last = $cp['last_completed'];
		if ( in_array( $state, array( self::STATE_COMPLETE, self::STATE_COMPLETED_WITH_ERRORS ), true ) ) {
			$last = array(
				'token'       => (string) $cp['token'],
				'state'       => $state,
				'finished_at' => $now,
				'fingerprint' => (string) $cp['fingerprint'],
			);
		} elseif ( is_array( $last ) ) {
			$last['state'] = $state;
		}

		// Only a generation that ran the sweep to its end resets the interval; one that
		// ended with errors never reached it.
		$reconciled_at = self::STATE_COMPLETE === $state && ! empty( $cp['reconcile'] )
			? $now
			: (int) ( $cp['reconciled_at'] ?? 0 );

		$interval = self::DELTA_INTERVAL * ( ! empty( ScanPerformance::get()['low_resource'] ) ? 4 : 1 );
		return array(
			'phase'              => 'idle',
			'last_completed'     => $last,
			'next_generation_at' => $now + $interval,
			'reconciled_at'      => $reconciled_at,
		) + $this->defaults();
	}

	/**
	 * What the monitoring policy is: a generation under a different fingerprint
	 * runs in baseline mode.
	 */
	private function fingerprint(): string {
		return md5(
			(string) wp_json_encode(
				array(
					(array) ( ScanAdvanced::get()['exclude_patterns'] ?? array() ),
					ScanGeneral::is_enabled( ScanGeneral::OPTION_SCAN_OUTSIDE_WORDPRESS ),
					$this->classifier->non_code_scan_enabled(),
					array_keys( $this->classifier->walk_top_level() ),
					array_keys( FileIndexCheck::CODE_EXTENSIONS + FileIndexCheck::NON_CODE_EXTENSIONS + FileIndexCheck::SCANNED_FILENAMES ),
				)
			)
		);
	}

	/**
	 * The stored checkpoint, normalised.
	 *
	 * @return array<string,mixed>
	 */
	private function checkpoint(): array {
		$stored = NetworkOptions::get( self::OPTION_CHECKPOINT, null );
		$cp     = is_array( $stored ) ? $stored + $this->defaults() : $this->defaults();
		if ( ! in_array( $cp['phase'], array( 'idle', 'walk', 'reconcile' ), true ) || ( 'idle' !== $cp['phase'] && '' === (string) $cp['token'] ) ) {
			$cp['phase'] = 'idle';
		}
		$cp['next_generation_at'] = (int) $cp['next_generation_at'];
		$cp['started_at']         = (int) $cp['started_at'];
		$cp['reconciled_at']      = (int) $cp['reconciled_at'];
		$cp['last_completed']     = is_array( $cp['last_completed'] ) ? $cp['last_completed'] : null;
		return $cp;
	}

	/**
	 * An idle checkpoint.
	 *
	 * @return array<string,mixed>
	 */
	private function defaults(): array {
		return array(
			'phase'              => 'idle',
			'token'              => '',
			'cursor'             => '',
			'incomplete'         => false,
			'baseline'           => false,
			'reconcile'          => false,
			'reconciled_at'      => 0,
			'fingerprint'        => '',
			'started_at'         => 0,
			'updated_at'         => 0,
			'counts'             => array(
				'new'      => 0,
				'modified' => 0,
				'deleted'  => 0,
				'left'     => 0,
			),
			'last_completed'     => null,
			'next_generation_at' => 0,
		);
	}

	/**
	 * Persists the checkpoint (network-scoped, never autoloaded).
	 *
	 * @param array<string,mixed> $cp
	 */
	private function save( array $cp ): void {
		unset( $cp['finished'] );
		NetworkOptions::update( self::OPTION_CHECKPOINT, $cp, false );
	}

	/**
	 * Queued subtree roots (plus OVERFLOW_KEY when set).
	 *
	 * @return array<string,string> rel prefix => resume cursor ('' = from the start)
	 */
	private function priority_roots(): array {
		$stored = NetworkOptions::get( self::OPTION_PRIORITY_ROOTS, array() );
		return is_array( $stored ) ? array_map( 'strval', $stored ) : array();
	}

	/**
	 * Read-modify-write of the roots option, serialised between the hooks that add
	 * roots and the tick that consumes them, on a fresh read: each request caches
	 * the option, so without dropping that copy a root another request added would
	 * be written away.
	 *
	 * @param callable(array<string,string>):array<string,string> $change
	 */
	private function change_roots( callable $change ): void {
		NamedLock::with_network(
			'scan_delta_roots',
			5,
			function () use ( $change ): void {
				$this->forget_cached_roots();
				$before = $this->priority_roots();
				$after  = $change( $before );
				if ( $after !== $before ) {
					NetworkOptions::update( self::OPTION_PRIORITY_ROOTS, $after, false );
				}
			}
		);
	}

	/** Drops this request's cached copy of the roots option (multisite and single-site caches). */
	private function forget_cached_roots(): void {
		NetworkOptions::unprime( self::OPTION_PRIORITY_ROOTS );
		wp_cache_delete( self::OPTION_PRIORITY_ROOTS, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ self::OPTION_PRIORITY_ROOTS ] ) ) {
			unset( $notoptions[ self::OPTION_PRIORITY_ROOTS ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
	}

	protected function now(): int {
		return time();
	}
}
