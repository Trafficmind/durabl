<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\BackgroundStep;
use Durabl\Plugin\Tools\Database\BackupStore;
use Durabl\Plugin\Tools\Database\DumpRunner;
use Durabl\Plugin\Tools\Database\OperationFailure;
use Durabl\Plugin\Tools\Database\ReplaceRunner;
use Durabl\Plugin\Tools\Database\ReplaceStore;
use Durabl\Plugin\Tools\Database\RestoreRunner;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

// Exception messages here are plain text for the JSON answer and the log, never HTML output.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * The database operation in progress on Tools → Database (TM-3009): a backup, a restore,
 * or a Find and replace preview, replacement or Undo ({@see ReplaceRunner}).
 *
 * **One at a time, network-wide.** Every start and every step serialise on one network
 * lock ({@see self::LOCK}); a start while an operation is in progress is refused with 409,
 * and the screen greys out every button that would start another.
 *
 * **In the background only.** A start records the operation and dispatches its first step
 * ({@see BackgroundStep}); each step works for a bounded time, checkpoints, and dispatches
 * the next. The checkpoint is a **file** in the backup folder
 * ({@see BackupStore::STATE_OPERATION}), never an option: a restore swaps the options table
 * under the very step that reads it.
 *
 * **A step that dies is noticed by the next one.** Each step marks the checkpoint as
 * in progress before it works and clears the mark when it saves; a step that finds the
 * mark still set knows the previous one died without saving (a PHP time or memory limit),
 * lowers the backup's batch size and tries again from the same checkpoint — up to
 * {@see self::MAX_STALLS} times in a row, then the operation fails as making no progress
 * rather than looping for good. A step whose dispatch was lost is sent again from the open
 * tab's poll and from the hourly tick ({@see self::keep_running()}); an operation nothing
 * has advanced for {@see self::STALL_SECONDS} fails.
 *
 * **Every outcome is told.** The finished or failed operation is kept beside the backups
 * ({@see BackupStore::STATE_LAST}) for the screen's toast, written to the backup's own
 * log, and announced on the `durabl_event` action for the event log (TM-2997).
 */
class DatabaseOperationsService {

	public const TYPE_BACKUP  = 'backup';
	public const TYPE_RESTORE = 'restore';
	public const TYPE_PREVIEW = 'preview';
	public const TYPE_APPLY   = 'apply';
	public const TYPE_UNDO    = 'undo';

	/** The WP-Cron fallback of one step; booked without arguments. */
	public const STEP_HOOK = DURABL_PREFIX . 'db_tools_step';

	/** The action every database event is announced on. */
	public const EVENT_ACTION = DURABL_PREFIX . 'event';

	/**
	 * Fired with the fixed sentence and the cause code ({@see OperationFailure::CODE_UNEXPECTED} and its
	 * siblings) a **scheduled** backup failed with (a manual one reports on the screen): `site.backup_failed`'s
	 * source. Never the server's own text.
	 */
	public const BACKUP_FAILED_HOOK = DURABL_PREFIX . 'backup_failed';

	/** Network lock shared by every database operation. */
	public const LOCK = 'db_tools';

	/** An operation nothing has advanced for this long fails. */
	private const STALL_SECONDS = 6 * HOUR_IN_SECONDS;

	/** A step neither progressed nor dispatched for this long, with the lock free, was lost. */
	private const STEP_STALE_SECONDS = 3 * BackgroundStep::MAX_SECONDS;

	/**
	 * How long a step waits for the lock. The supervisors ({@see self::keep_running()})
	 * hold it briefly and never wait, so a step that lands on such a hold gets it within
	 * this time instead of exiting without dispatching its successor.
	 */
	private const STEP_LOCK_WAIT_SECONDS = 3;

	/** Steps in a row that may die without saving before the operation fails. */
	private const MAX_STALLS = 4;

	/** Share of a restore's progress the safety backup takes. */
	private const SAFETY_SHARE = 0.3;

	/** @var BackupStore */
	private $store;

	/** @var DumpRunner */
	private $dumper;

	/** @var RestoreRunner */
	private $restorer;

	/** @var ReplaceRunner */
	private $replacer;

	/** @var ReplaceStore */
	private $replaces;

	/**
	 * Test seam: replaces {@see BackgroundStep::budget()}, in seconds.
	 *
	 * @var float|null
	 */
	private $budget_override;

	public function __construct( BackupStore $store, DumpRunner $dumper, RestoreRunner $restorer, ReplaceRunner $replacer, ReplaceStore $replaces ) {
		$this->store    = $store;
		$this->dumper   = $dumper;
		$this->restorer = $restorer;
		$this->replacer = $replacer;
		$this->replaces = $replaces;
	}

	/** Test seam: the step budget, in seconds. */
	public function use_step_budget( float $seconds ): void {
		$this->budget_override = $seconds;
	}

	/**
	 * The operation in progress, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function current(): ?array {
		return $this->store->read_state( BackupStore::STATE_OPERATION );
	}

	/**
	 * What the screen shows: the operation in progress and the last one finished.
	 *
	 * Also the self-healing point the open tab drives while it polls: an operation stalled
	 * for hours fails, one whose step went missing is dispatched again.
	 *
	 * @return array{operation:array<string,mixed>|null,last_operation:array<string,mixed>|null}
	 */
	public function view(): array {
		$this->keep_running();

		$operation = $this->current();
		$last      = $this->store->read_state( BackupStore::STATE_LAST );

		return array(
			'operation'      => null !== $operation ? self::present( $operation ) : null,
			'last_operation' => $last,
		);
	}

	/**
	 * Start a backup.
	 *
	 * @param array<int,array{name:string,rows:int,data:int,index:int}> $tables
	 * @param string[]                                                 $skip_data
	 * @param array<string,mixed>                                      $meta {type, reason, keep?}
	 * @return true|\WP_Error 409 while another operation runs.
	 */
	public function start_backup( array $tables, bool $compress, array $skip_data, array $meta ) {
		$id = BackupStore::new_id();

		return $this->start(
			array(
				'type'   => self::TYPE_BACKUP,
				'target' => null,
				'phase'  => 'dump',
				'dump'   => DumpRunner::start( $id, $tables, $compress, $skip_data ),
				'backup' => $meta,
			)
		);
	}

	/**
	 * Start a restore: first a safety backup of `$safety_tables`, then the restore itself.
	 *
	 * @param array<string,mixed>                                       $manifest      The backup to restore.
	 * @param array<int,array{name:string,rows:int,data:int,index:int}> $safety_tables The live tables the restore replaces.
	 * @param string|null                                               $replacement   The Change history entry whose safety backup this is, marked restored once it is.
	 * @return true|\WP_Error
	 */
	public function start_restore( array $manifest, array $safety_tables, ?string $replacement = null ) {
		$safety = array() !== $safety_tables
			? DumpRunner::start( BackupStore::new_id(), $safety_tables, true, array() )
			: null;

		return $this->start(
			array(
				'type'        => self::TYPE_RESTORE,
				'target'      => (string) $manifest['id'],
				'phase'       => null !== $safety ? 'safety' : 'restore',
				'dump'        => $safety,
				'restore'     => null !== $safety ? null : RestoreRunner::start( $manifest ),
				'replacement' => $replacement,
				'backup'      => array(
					'type'   => BackupStore::TYPE_SAFETY,
					'reason' => array(
						'kind'              => 'restore',
						'backup_id'         => (string) $manifest['id'],
						'backup_created_at' => (string) $manifest['created_at'],
					),
				),
			)
		);
	}

	/**
	 * Start a Find and replace preview, replacement or Undo. A replacement with
	 * `$safety_tables` backs those tables up first.
	 *
	 * @param string                                                    $type          {@see self::TYPE_PREVIEW}, {@see self::TYPE_APPLY} or {@see self::TYPE_UNDO}.
	 * @param array<string,mixed>                                       $replace       The runner's fresh state.
	 * @param array<int,array{name:string,rows:int,data:int,index:int}> $safety_tables
	 * @return true|\WP_Error
	 */
	public function start_replace( string $type, array $replace, ?string $target, array $safety_tables = array() ) {
		$safety = self::TYPE_APPLY === $type && array() !== $safety_tables
			? DumpRunner::start( BackupStore::new_id(), $safety_tables, true, array() )
			: null;

		return $this->start(
			array(
				'type'    => $type,
				'target'  => $target,
				'phase'   => null !== $safety ? 'safety' : 'replace',
				'dump'    => $safety,
				'replace' => $replace,
				'backup'  => array(
					'type'   => BackupStore::TYPE_SAFETY,
					'reason' => array(
						'kind'   => 'find_replace',
						'tables' => count( $safety_tables ),
					),
				),
			)
		);
	}

	/** Whether any operation is in progress. */
	public function busy(): bool {
		return null !== $this->current();
	}

	/**
	 * One step of the operation in progress. The step waits up to
	 * {@see self::STEP_LOCK_WAIT_SECONDS} for the lock, since {@see self::keep_running()}
	 * (the open tab's poll and the hourly tick) may hold it for a moment. A step that still
	 * finds the lock held exits: another step is working and dispatches the next itself.
	 */
	public function step(): void {
		$more = $this->locked(
			function (): bool {
				$operation = $this->current();
				if ( null === $operation ) {
					return false;
				}

				if ( ! empty( $operation['in_step'] ) ) {
					$operation['stalls'] = (int) $operation['stalls'] + 1;
					if ( $operation['stalls'] > self::MAX_STALLS ) {
						$this->fail( $operation, new OperationFailure( __( 'The operation stopped making progress. The server may be ending each step before it finishes.', 'durabl' ), '', OperationFailure::CODE_STALLED ) );

						return false;
					}
					if ( is_array( $operation['dump'] ) ) {
						DumpRunner::shrink( $operation['dump'] );
					}
					if ( is_array( $operation['restore'] ) ) {
						RestoreRunner::rewind( $operation['restore'] );
					}
					if ( is_array( $operation['replace'] ?? null ) ) {
						ReplaceRunner::shrink( $operation['replace'] );
					}
				}

				$operation['in_step'] = true;
				$this->save( $operation );

				$work   = $operation;
				$before = self::fingerprint( $work );
				try {
					$done = $this->advance( $work, $this->deadline() );
				} catch ( \Throwable $e ) {
					$this->fail( $work, $e );

					return false;
				}

				if ( $done ) {
					$this->complete( $work );

					return false;
				}

				// Only a step that moved the work counts as progress; one that returned without
				// moving it must not hold the stall timeout off for good.
				$work['in_step'] = false;
				if ( self::fingerprint( $work ) !== $before ) {
					$work['stalls']        = 0;
					$work['progressed_at'] = time();
				}
				$this->save( $work );

				return true;
			},
			self::STEP_LOCK_WAIT_SECONDS
		);

		if ( true === $more ) {
			BackgroundStep::dispatch( DURABL_AJAX_DB_TOOLS_STEP, self::STEP_HOOK );
		}
	}

	/**
	 * Fail an operation nothing has advanced for {@see self::STALL_SECONDS}, and dispatch
	 * again the step of one that was lost: no step running (the lock is free), none pending
	 * in WP-Cron, and neither progress nor a dispatch for {@see self::STEP_STALE_SECONDS}.
	 */
	public function keep_running(): void {
		if ( null === $this->current() || NamedLock::held_network( self::LOCK ) ) {
			return;
		}
		// A booked step is on its way — unless it is long overdue: WP-Cron is not running
		// here (no visits, `DISABLE_WP_CRON` without a system cron), and the stall check
		// below must still be reached, or the operation would block every other for good.
		$booked = wp_next_scheduled( self::STEP_HOOK );
		if ( false !== $booked && time() - (int) $booked < self::STEP_STALE_SECONDS ) {
			return;
		}

		$lost = $this->locked(
			function (): bool {
				$operation = $this->current();
				if ( null === $operation ) {
					return false;
				}

				$now        = time();
				$progressed = (int) $operation['progressed_at'];
				if ( $progressed > $now || $now - $progressed >= self::STALL_SECONDS ) {
					$this->fail( $operation, new OperationFailure( __( 'The operation made no progress for hours and was stopped. Check that WP-Cron runs on this site.', 'durabl' ), '', OperationFailure::CODE_CRON_NOT_RUNNING ) );

					return false;
				}

				$last = max( $progressed, (int) $operation['dispatched_at'] );
				if ( $now - $last < self::STEP_STALE_SECONDS ) {
					return false;
				}

				$operation['dispatched_at'] = $now;
				$this->save( $operation );

				return true;
			}
		);

		if ( true !== $lost ) {
			return;
		}

		Logger::log_warning( '[db_tools] Step lost; dispatching it again.' );
		Cron::unschedule_hook( self::STEP_HOOK );
		LoopbackDetector::invalidate();
		BackgroundStep::dispatch( DURABL_AJAX_DB_TOOLS_STEP, self::STEP_HOOK );
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::STEP_HOOK );
	}

	/**
	 * Record a fresh operation and dispatch its first step.
	 *
	 * @param array<string,mixed> $operation
	 * @return true|\WP_Error
	 */
	private function start( array $operation ) {
		if ( null === $this->store->dir() ) {
			return ApiError::internal( 'durabl_backup_dir', __( 'The backup folder could not be created. Check that wp-content is writable.', 'durabl' ) );
		}

		$user    = wp_get_current_user();
		$now     = time();
		$started = $this->locked(
			function () use ( $operation, $user, $now ): bool {
				if ( null !== $this->current() ) {
					return false;
				}

				return $this->save(
					array_merge(
						array(
							'id'            => bin2hex( random_bytes( 8 ) ),
							'by'            => $user->exists() ? (int) $user->ID : null,
							'by_name'       => $user->exists() ? (string) $user->user_login : '',
							'started_at'    => gmdate( 'Y-m-d H:i:s', $now ),
							'progressed_at' => $now,
							'dispatched_at' => $now,
							'in_step'       => false,
							'stalls'        => 0,
							'dump_started'  => gmdate( 'Y-m-d H:i:s', $now ),
							'safety_id'     => null,
							'restore'       => null,
						),
						$operation
					)
				);
			}
		);

		if ( true !== $started ) {
			return self::busy_error();
		}

		BackgroundStep::dispatch( DURABL_AJAX_DB_TOOLS_STEP, self::STEP_HOOK );

		return true;
	}

	/** The refusal of a start while another operation runs. */
	public static function busy_error(): \WP_Error {
		return ApiError::precondition( 'durabl_db_busy', __( 'Another database operation is running. Wait until it finishes.', 'durabl' ) );
	}

	/**
	 * Work on the operation until the deadline.
	 *
	 * @param array<string,mixed> $operation
	 * @return bool Whether it finished.
	 */
	private function advance( array &$operation, float $deadline ): bool {
		if ( self::is_replace( $operation ) ) {
			return $this->advance_replace( $operation, $deadline );
		}

		if ( self::TYPE_BACKUP === $operation['type'] ) {
			if ( ! $this->dumper->advance( $operation['dump'], $deadline ) ) {
				return false;
			}
			$this->record_backup( $operation );

			return true;
		}

		if ( 'safety' === $operation['phase'] ) {
			if ( ! $this->dumper->advance( $operation['dump'], $deadline ) ) {
				return false;
			}
			$safety                 = $this->record_backup( $operation );
			$operation['safety_id'] = $safety['id'];
			$operation['phase']     = 'restore';

			$target = $this->store->find( (string) $operation['target'] );
			if ( null === $target ) {
				throw new OperationFailure( __( 'The backup was deleted before it could be restored', 'durabl' ) );
			}
			$operation['restore'] = RestoreRunner::start( $target );

			// The safety backup is saved: checkpoint before the restore's own work begins.
			return false;
		}

		return $this->restorer->advance( $operation['restore'], $deadline );
	}

	/**
	 * Work on a Find and replace operation: the safety backup first, then the walk; its
	 * outcome is recorded before it counts as finished, so a failure to record fails it.
	 *
	 * @param array<string,mixed> $operation
	 * @return bool Whether it finished.
	 * @throws OperationFailure
	 */
	private function advance_replace( array &$operation, float $deadline ): bool {
		if ( 'safety' === $operation['phase'] ) {
			if ( ! $this->dumper->advance( $operation['dump'], $deadline ) ) {
				return false;
			}
			$safety                 = $this->record_backup( $operation );
			$operation['safety_id'] = $safety['id'];
			$operation['phase']     = 'replace';

			// The safety backup is saved: checkpoint before the first cell is written.
			return false;
		}

		if ( ! $this->replacer->advance( $operation['replace'], $deadline ) ) {
			return false;
		}

		$state = $operation['replace'];
		if ( self::TYPE_PREVIEW === $operation['type'] ) {
			if ( ! $this->replaces->save_preview( ReplaceRunner::preview_summary( $state ) ) ) {
				throw new OperationFailure( __( 'The preview could not be saved', 'durabl' ) );
			}

			return true;
		}

		$entry = $this->replaces->find( (string) $state['entry'] );
		if ( null === $entry ) {
			throw new OperationFailure( __( 'The Change history entry of this replacement is gone', 'durabl' ) );
		}

		if ( self::TYPE_APPLY === $operation['type'] ) {
			$entry = array_merge( $entry, self::replace_outcome( $operation ), array( 'status' => ReplaceStore::STATUS_APPLIED ) );
			if ( ! $this->replaces->save( $entry ) ) {
				throw new OperationFailure( __( 'The Change history entry could not be saved', 'durabl' ) );
			}
			$this->replaces->append_log( $entry['id'], 'applied', self::replace_log( $entry ) );
			$this->replaces->drop_preview();
		} else {
			$entry['status'] = ReplaceStore::STATUS_UNDONE;
			$entry['undo']   = array(
				'by'          => $operation['by_name'],
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
				'reverted'    => (int) $state['reverted'],
				'unchanged'   => (int) $state['unchanged'],
				'skipped'     => $state['skipped'],
			);
			if ( ! $this->replaces->save( $entry ) ) {
				throw new OperationFailure( __( 'The Change history entry could not be saved', 'durabl' ) );
			}
			$this->replaces->append_log( $entry['id'], 'undone', $entry['undo'] );
		}

		// Rows changed behind every cache WordPress keeps of them.
		wp_cache_flush();

		return true;
	}

	/**
	 * What a replacement did, for its Change history entry.
	 *
	 * @param array<string,mixed> $operation
	 * @return array<string,mixed>
	 */
	private static function replace_outcome( array $operation ): array {
		$state  = $operation['replace'];
		$tables = array();
		$rows   = 0;
		$cells  = 0;
		foreach ( $state['totals'] as $name => $total ) {
			$rows    += (int) $total['rows'];
			$cells   += (int) $total['cells'];
			$tables[] = array(
				'name'    => (string) $name,
				'scanned' => (int) $total['scanned'],
				'cells'   => (int) $total['cells'],
				'rows'    => (int) $total['rows'],
			);
		}

		return array(
			'backup_id'   => $operation['safety_id'],
			'rows'        => $rows,
			'cells'       => $cells,
			'tables'      => count(
				array_filter(
					$tables,
					static function ( array $table ): bool {
						return $table['cells'] > 0;
					}
				)
			),
			'table_stats' => $tables,
			'skipped'     => $state['skipped'],
			'keyless'     => $state['keyless'],
			'finished_at' => gmdate( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * A replacement's outcome as its log records it.
	 *
	 * @param array<string,mixed> $entry
	 * @return array<string,mixed>
	 */
	private static function replace_log( array $entry ): array {
		return array(
			'backup'      => $entry['backup_id'],
			'started_at'  => $entry['created_at'],
			'finished_at' => $entry['finished_at'],
			'tables'      => $entry['table_stats'],
			'skipped'     => $entry['skipped'],
			'keyless'     => $entry['keyless'],
		);
	}

	/**
	 * Whether an operation is Find and replace's.
	 *
	 * @param array<string,mixed> $operation
	 */
	private static function is_replace( array $operation ): bool {
		return in_array( $operation['type'], array( self::TYPE_PREVIEW, self::TYPE_APPLY, self::TYPE_UNDO ), true );
	}

	/**
	 * Save the manifest of a finished backup and open its log.
	 *
	 * @param array<string,mixed> $operation
	 * @return array<string,mixed> The manifest.
	 */
	private function record_backup( array $operation ): array {
		global $wpdb;

		$dump   = $operation['dump'];
		$result = $dump['result'];
		$meta   = $operation['backup'];
		// Recorded already by a step that died after it: recording twice would log twice and
		// prune again.
		$recorded = $this->store->find( (string) $dump['id'] );
		if ( null !== $recorded ) {
			return $recorded;
		}
		$manifest = array(
			'id'           => $dump['id'],
			'created_at'   => $operation['dump_started'],
			'created_by'   => $operation['by'],
			'type'         => (string) $meta['type'],
			'reason'       => $meta['reason'] ?? null,
			'file'         => $result['file'],
			'compressed'   => (bool) $dump['compress'],
			'bytes'        => $result['bytes'],
			'raw_bytes'    => $result['raw'],
			'members'      => $result['members'],
			'sha256'       => $result['sha256'],
			'tables'       => $result['tables'],
			'skipped_data' => $result['skipped'],
			'keyless'      => $result['keyless'],
			'prefix'       => (string) $wpdb->base_prefix,
			'versions'     => self::versions(),
			'warnings'     => $result['warnings'],
			'status'       => 'complete',
		);

		if ( ! $this->store->save( $manifest ) ) {
			throw new OperationFailure( __( 'The backup could not be saved', 'durabl' ), '', OperationFailure::CODE_WRITE_FAILED );
		}

		$this->store->append_log(
			$manifest['id'],
			'created',
			array(
				'by'          => $operation['by_name'],
				'scheduled'   => BackupStore::TYPE_SCHEDULED === $manifest['type'],
				'type'        => $manifest['type'],
				'reason'      => $manifest['reason'],
				'started_at'  => $operation['dump_started'],
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
				'tables'      => count( $manifest['tables'] ),
				'rows'        => array_sum( array_column( $manifest['tables'], 'rows' ) ),
				'skipped'     => $manifest['skipped_data'],
				'keyless'     => $manifest['keyless'],
				'compressed'  => $manifest['compressed'],
				'bytes'       => $manifest['bytes'],
				'sha256'      => $manifest['sha256'],
				'versions'    => $manifest['versions'],
				'warnings'    => $manifest['warnings'],
			)
		);

		do_action(
			self::EVENT_ACTION, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
			'database.backup.created',
			array(
				'backup' => $manifest['id'],
				'type'   => $manifest['type'],
			)
		);

		if ( BackupStore::TYPE_SCHEDULED === $manifest['type'] && isset( $meta['keep'] ) ) {
			$this->prune_scheduled( (int) $meta['keep'] );
		}

		return $manifest;
	}

	/**
	 * Keep the newest `$keep` scheduled backups and delete the rest. Manual, uploaded and
	 * safety backups are never touched here.
	 */
	private function prune_scheduled( int $keep ): void {
		$scheduled = array_values(
			array_filter(
				$this->store->all(),
				static function ( array $backup ): bool {
					return BackupStore::TYPE_SCHEDULED === ( $backup['type'] ?? '' );
				}
			)
		);

		foreach ( array_slice( $scheduled, max( 1, $keep ) ) as $backup ) {
			$this->store->delete( (string) $backup['id'] );
		}
	}

	/**
	 * Finish an operation: record its outcome and clear the checkpoint.
	 *
	 * @param array<string,mixed> $operation
	 */
	private function complete( array $operation ): void {
		if ( self::TYPE_APPLY === $operation['type'] || self::TYPE_UNDO === $operation['type'] ) {
			do_action(
				self::EVENT_ACTION, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
				self::TYPE_APPLY === $operation['type'] ? 'database.replace.applied' : 'database.replace.undone',
				array(
					'replacement' => $operation['replace']['entry'],
					'safety'      => $operation['safety_id'],
				)
			);
		}

		if ( self::TYPE_RESTORE === $operation['type'] ) {
			$restore = $operation['restore'];
			$this->store->append_log(
				(string) $operation['target'],
				'restored',
				array(
					'by'       => $operation['by_name'],
					'safety'   => $operation['safety_id'],
					'tables'   => count( $restore['restored'] ),
					'warnings' => $restore['warnings'],
				)
			);
			do_action(
				self::EVENT_ACTION, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
				'database.backup.restored',
				array(
					'backup' => $operation['target'],
					'safety' => $operation['safety_id'],
				)
			);
			$this->mark_restored( $operation );
		}

		$this->finish( $operation, 'done', null );
	}

	/**
	 * A restore of a replacement's safety backup is done: the Change history entry says so.
	 *
	 * @param array<string,mixed> $operation
	 */
	private function mark_restored( array $operation ): void {
		$entry = is_string( $operation['replacement'] ?? null ) ? $this->replaces->find( $operation['replacement'] ) : null;
		if ( null === $entry ) {
			return;
		}

		$entry['status'] = ReplaceStore::STATUS_RESTORED;
		$this->replaces->save( $entry );
		$this->replaces->append_log(
			$entry['id'],
			'restored',
			array(
				'by'     => $operation['by_name'],
				'backup' => $operation['target'],
			)
		);
		do_action( self::EVENT_ACTION, 'database.replace.restored', array( 'replacement' => $entry['id'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * A Find and replace operation failed: a half-written preview goes, a replacement's entry
	 * says how far it got — its journal still undoes what it changed.
	 *
	 * @param array<string,mixed> $operation
	 */
	private function fail_replace( array $operation, string $message ): void {
		$state = $operation['replace'];
		if ( self::TYPE_PREVIEW === $operation['type'] ) {
			$this->replacer->abandon( $state );
			return;
		}

		$entry = $this->replaces->find( (string) $state['entry'] );
		if ( null === $entry ) {
			return;
		}
		if ( self::TYPE_APPLY === $operation['type'] ) {
			$entry = array_merge( $entry, self::replace_outcome( $operation ), array( 'status' => ReplaceStore::STATUS_FAILED ) );
			$this->replaces->save( $entry );
			$this->replaces->append_log( $entry['id'], 'failed', array_merge( self::replace_log( $entry ), array( 'error' => $message ) ) );
			do_action( self::EVENT_ACTION, 'database.replace.failed', array( 'replacement' => $entry['id'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		} else {
			$this->replaces->append_log(
				$entry['id'],
				'undo_failed',
				array(
					'by'    => $operation['by_name'],
					'error' => $message,
				)
			);
			do_action( self::EVENT_ACTION, 'database.replace.undo_failed', array( 'replacement' => $entry['id'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}
		wp_cache_flush();
	}

	/**
	 * Fail an operation: drop what it left half-made, record why, clear the checkpoint.
	 *
	 * @param array<string,mixed> $operation
	 */
	private function fail( array $operation, \Throwable $e ): void {
		$message = $e instanceof OperationFailure ? $e->getMessage() : __( 'The operation failed unexpectedly. The log has the details.', 'durabl' );
		$detail  = $e instanceof OperationFailure ? $e->detail() : $e->getMessage();
		$code    = $e instanceof OperationFailure ? (string) $e->code_name() : '';
		$code    = '' !== $code ? $code : OperationFailure::CODE_UNEXPECTED;

		try {
			if ( is_array( $operation['dump'] ?? null ) && null === ( $operation['dump']['result'] ?? null ) ) {
				$this->dumper->abandon( $operation['dump'] );
			}
			if ( is_array( $operation['restore'] ?? null ) ) {
				$this->restorer->abandon( $operation['restore'] );
			}
		} catch ( \Throwable $cleanup ) {
			Logger::log_warning( '[db_tools] Cleanup after a failure failed.', array( 'error' => $cleanup->getMessage() ) );
		}

		// The fixed sentence only: the server's text can quote the failing SQL — row data,
		// password hashes, other plugins' keys — and this channel may ship to the panel. The
		// detail stays in the backup's own log on this server.
		Logger::log_error(
			'[db_tools] Operation failed.',
			array(
				'kind'  => $operation['type'],
				'id'    => $operation['id'],
				'error' => $message,
			)
		);

		// A log line for a backup that is gone would leave a log no delete ever removes.
		if ( self::TYPE_RESTORE === $operation['type'] && null !== $this->store->find( (string) $operation['target'] ) ) {
			$this->store->append_log(
				(string) $operation['target'],
				'restore_failed',
				array(
					'by'     => $operation['by_name'],
					'safety' => $operation['safety_id'],
					'error'  => $message,
					'detail' => $detail,
				)
			);
		}

		if ( self::is_replace( $operation ) ) {
			try {
				$this->fail_replace( $operation, $message );
			} catch ( \Throwable $cleanup ) {
				Logger::log_warning( '[db_tools] Recording a failed replacement failed.', array( 'error' => $cleanup->getMessage() ) );
			}
		} else {
			do_action( self::EVENT_ACTION, 'database.' . $operation['type'] . '.failed', array( 'target' => $operation['target'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}

		if ( self::TYPE_BACKUP === $operation['type'] && BackupStore::TYPE_SCHEDULED === ( $operation['backup']['type'] ?? '' ) ) {
			do_action( self::BACKUP_FAILED_HOOK, $message, $code ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}

		$this->finish( $operation, 'failed', $message );
	}

	/**
	 * Record the outcome for the screen and drop the checkpoint.
	 *
	 * @param array<string,mixed> $operation
	 */
	private function finish( array $operation, string $status, ?string $message ): void {
		$this->store->write_state(
			BackupStore::STATE_LAST,
			array(
				'id'          => $operation['id'],
				'type'        => $operation['type'],
				'target'      => $operation['target'],
				'status'      => $status,
				'message'     => $message,
				'finished_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->store->write_state( BackupStore::STATE_OPERATION, null );
		Cron::unschedule_hook( self::STEP_HOOK );
	}

	/**
	 * Write the checkpoint.
	 *
	 * @param array<string,mixed> $operation
	 */
	private function save( array $operation ): bool {
		return $this->store->write_state( BackupStore::STATE_OPERATION, $operation );
	}

	/**
	 * The operation as the screen sees it.
	 *
	 * @param array<string,mixed> $operation
	 * @return array{id:string,type:string,target:?string,progress:int,started_at:string}
	 */
	private static function present( array $operation ): array {
		if ( self::is_replace( $operation ) ) {
			$share    = is_array( $operation['dump'] ?? null ) ? self::SAFETY_SHARE : 0.0;
			$progress = 'safety' === $operation['phase']
				? $share * DumpRunner::progress( $operation['dump'] )
				: $share + ( 1 - $share ) * ReplaceRunner::progress( $operation['replace'] );
		} elseif ( self::TYPE_BACKUP === $operation['type'] ) {
			$progress = DumpRunner::progress( $operation['dump'] );
		} elseif ( 'safety' === $operation['phase'] ) {
			$progress = self::SAFETY_SHARE * DumpRunner::progress( $operation['dump'] );
		} else {
			$share    = null !== $operation['safety_id'] ? self::SAFETY_SHARE : 0.0;
			$progress = $share + ( 1 - $share ) * RestoreRunner::progress( $operation['restore'] );
		}

		return array(
			'id'         => (string) $operation['id'],
			'type'       => (string) $operation['type'],
			'target'     => null !== $operation['target'] ? (string) $operation['target'] : null,
			'progress'   => (int) floor( 100 * min( 1, max( 0, $progress ) ) ),
			'started_at' => (string) $operation['started_at'],
		);
	}

	/**
	 * The versions a backup is taken under.
	 *
	 * @return array{plugin:string,core:string,database:string}
	 */
	public static function versions(): array {
		global $wpdb;

		return array(
			'plugin'   => defined( 'DURABL_PLUGIN_VERSION' ) ? DURABL_PLUGIN_VERSION : '',
			'core'     => (string) get_bloginfo( 'version' ),
			'database' => (string) $wpdb->get_var( 'SELECT VERSION()' ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the server's version, once per backup
		);
	}

	/**
	 * What a step changes when it moves the work: the runners' checkpoints and the phase.
	 *
	 * @param array<string,mixed> $operation
	 */
	private static function fingerprint( array $operation ): string {
		return md5( serialize( array( $operation['phase'], $operation['dump'] ?? null, $operation['restore'] ?? null, $operation['replace'] ?? null ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a fingerprint, never unserialized
	}

	/** The wall-clock deadline of the step starting now. */
	private function deadline(): float {
		return microtime( true ) + ( null !== $this->budget_override ? $this->budget_override : BackgroundStep::budget() );
	}

	/**
	 * Run `$callback` under the network lock, waiting at most `$timeout_seconds` for it (by
	 * default not at all). Where the server has no advisory locks the callback runs unlocked
	 * rather than never, as {@see SteppedStorageJob} does.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T|null `null` when another session holds the lock.
	 */
	private function locked( callable $callback, int $timeout_seconds = 0 ) {
		$ran    = false;
		$result = NamedLock::with_network(
			self::LOCK,
			$timeout_seconds,
			static function () use ( $callback, &$ran ) {
				$ran = true;

				return $callback();
			}
		);

		if ( $ran ) {
			return $result;
		}

		return NamedLock::held_network( self::LOCK ) ? null : $callback();
	}
}
