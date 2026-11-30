<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\CdnFilesRepository;
use Durabl\Plugin\Repository\CdnPurgeTasksRepository;
use Durabl\Plugin\Repository\CdnRetiredObjectsRepository;
use Durabl\Plugin\Tools\BackgroundStep;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the CDN objects of files the scanner deleted or repaired, on the server side, until
 * the panel confirms it ({@see CdnScannerBridge} queues them).
 *
 * A task moves `queued` -> `requested` (the panel accepted a deletion job, `202`) -> deleted
 * (the job reports `done`). A `202` is not a deletion: only `done` removes the row. A `failed`
 * or `cancelled` job, or one the panel no longer knows, sends the task back to `queued` for a
 * new job. A refused request (5xx, 429, network) keeps it `queued` and retries after 5, 10, 20,
 * 40 and 60 minutes, then hourly, without a limit on attempts.
 *
 * **Independent of delivery.** It never reads `durabl_cdn_enabled`, the `cdn` capability or
 * `auto_sync_enabled`: an infected object must go from a lapsed subscription and a switched-off
 * CDN too. It needs a connected installation with a bound storage and does nothing on a copy of
 * the site, whose storage belongs to the original. No storage closes every task: nothing is left
 * to delete.
 *
 * Driven by a loopback step or WP-Cron right after a task is queued, by the heartbeat, and by
 * {@see CronRegistry::CDN_PURGE_TASKS} every 5 minutes while a task is open. One run at a time,
 * under a network lock.
 */
class CdnPurgeTaskService {

	/** The task's job failed, was cancelled or was lost. Shown as a sync error. */
	public const ERROR_JOB_FAILED = 'job_failed';

	/** The panel refused the key as an invalid path. The task stays for inspection and is shown as a sync error. */
	public const ERROR_INVALID_PATH = 'invalid_paths';

	/** Keys per purge request, the panel's limit. */
	private const BATCH_SIZE = 100;

	/** Requests per run: the panel limits writes per minute, the next run takes the rest. */
	private const MAX_REQUESTS     = 5;
	private const MAX_STATUS_READS = 10;

	/** Seconds before the next attempt after the 1st, 2nd, ... failure; the last repeats. */
	private const BACKOFF = array( 300, 600, 1200, 2400, 3600 );

	private const LOCK = 'cdn_purge_tasks';

	/** Seconds between two WP-Cron runs while a task is open. */
	private const CRON_INTERVAL = 300;

	/** @var CdnPurgeTasksRepository */
	private $tasks;
	/** @var CdnRetiredObjectsRepository */
	private $retired;
	/** @var CdnService */
	private $cdn;

	/** @var CdnFilesRepository */
	private $files;

	public function __construct( CdnPurgeTasksRepository $tasks, CdnRetiredObjectsRepository $retired, CdnService $cdn, CdnFilesRepository $files ) {
		$this->tasks   = $tasks;
		$this->retired = $retired;
		$this->cdn     = $cdn;
		$this->files   = $files;
	}

	/**
	 * Queue the objects of one file for server-side deletion: `$current_key` and every retired
	 * key of the file, which then leave the retired list so one mechanism owns each object.
	 * Does nothing without a bound storage or on a copy of the site. The entry point of the daily
	 * reconcile too, for an object found on the storage again.
	 *
	 * @return bool Whether a task was queued.
	 */
	public function enqueue_path( string $rel_path_hash, ?string $current_key ): bool {
		if ( ! $this->may_purge() || ! $this->cdn->has_storage() ) {
			return false;
		}

		$keys = array_merge( $this->retired->keys_for_hash( $rel_path_hash ), null === $current_key ? array() : array( $current_key ) );
		$keys = array_values(
			array_unique(
				array_filter(
					$keys,
					static function ( string $key ): bool {
						return '' !== $key;
					}
				)
			)
		);
		if ( array() === $keys ) {
			return false;
		}

		$this->tasks->enqueue(
			array_map(
				static function ( string $key ) use ( $rel_path_hash ): array {
					return array(
						'rel_path_hash' => $rel_path_hash,
						'remote_key'    => $key,
					);
				},
				$keys
			),
			gmdate( 'Y-m-d H:i:s' )
		);
		// After the insert: a failure between the two leaves a key in both lists, never in neither.
		$this->retired->delete_for_hash( $rel_path_hash );

		return true;
	}

	/** Run the tasks now in a loopback step, or in WP-Cron where no loopback works. */
	public function dispatch(): void {
		BackgroundStep::dispatch( DURABL_AJAX_CDN_PURGE_STEP, CronRegistry::CDN_PURGE_STEP );
	}

	/**
	 * One pass: read the state of the requested jobs, then request the due tasks. A no-op with
	 * no open task. Never throws: a failure is logged and the next pass retries.
	 */
	public function process(): void {
		try {
			if ( ! $this->tasks->has_open() || ! $this->may_purge() ) {
				return;
			}

			NamedLock::with_network(
				self::LOCK,
				5,
				function (): void {
					$this->run();
				}
			);

			if ( $this->tasks->has_open() && false === wp_next_scheduled( CronRegistry::CDN_PURGE_TASKS ) ) {
				wp_schedule_single_event( time() + self::CRON_INTERVAL, CronRegistry::CDN_PURGE_TASKS );
			}
		} catch ( \Throwable $e ) {
			Logger::log_error( 'CDN purge tasks could not be processed.', array( 'message' => $e->getMessage() ) );
		}
	}

	/** The body of {@see self::process()}, run under its lock. */
	private function run(): void {
		if ( ! $this->cdn->has_storage() ) {
			$this->tasks->delete_all();
			return;
		}

		$this->poll_jobs();
		$this->request_due();
	}

	/** Whether this site may act on the installation's storage: connected, and not a copy of another site. */
	private function may_purge(): bool {
		return AccessGate::connected() && ! InstallationTokenState::may_be_copy();
	}

	/**
	 * Read the state of every requested job and settle its tasks.
	 */
	private function poll_jobs(): void {
		$jobs = array();
		foreach ( $this->tasks->requested( self::MAX_STATUS_READS * self::BATCH_SIZE ) as $task ) {
			$jobs[ (string) $task['job_id'] ][] = $task;
		}

		foreach ( array_slice( $jobs, 0, self::MAX_STATUS_READS, true ) as $job_id => $job_tasks ) {
			$ids    = array_map( 'intval', array_column( $job_tasks, 'id' ) );
			$answer = $this->cdn->purge_job_status( (string) $job_id );

			if ( $answer instanceof \WP_Error ) {
				$status = $this->status_of( $answer );
				if ( 404 === $status ) {
					$this->job_lost( $ids, $job_id, 'unknown' );
				}
				continue;
			}

			$state = is_array( $answer ) ? (string) ( $answer['status'] ?? '' ) : '';
			if ( 'done' === $state ) {
				$this->tasks->delete_ids( $ids );
				$this->requeue_served_rows( array_column( $job_tasks, 'remote_key' ) );
			} elseif ( 'failed' === $state || 'cancelled' === $state ) {
				$this->job_lost( $ids, $job_id, $state );
			}
		}
	}

	private function request_due(): void {
		$normal  = array();
		$flagged = array();
		$due     = $this->tasks->due( gmdate( 'Y-m-d H:i:s' ), self::MAX_REQUESTS * self::BATCH_SIZE );
		// The same content uploaded again has the same key: a task for a key a served row names
		// would delete a live object, so it is dropped.
		$served = $this->files->open_rows_by_remote_keys( array_column( $due, 'remote_key' ) );
		if ( array() !== $served ) {
			$this->tasks->delete_ids(
				array_map(
					'intval',
					array_column(
						array_filter(
							$due,
							static function ( array $task ) use ( $served ): bool {
								return isset( $served[ (string) $task['remote_key'] ] );
							}
						),
						'id'
					)
				)
			);
			$due = array_filter(
				$due,
				static function ( array $task ) use ( $served ): bool {
					return ! isset( $served[ (string) $task['remote_key'] ] );
				}
			);
		}

		foreach ( $due as $task ) {
			if ( self::ERROR_INVALID_PATH === $task['last_error_code'] ) {
				// One refused key must not hold back a hundred others: it goes alone.
				$flagged[] = array( $task );
			} else {
				$normal[] = $task;
			}
		}
		$batches = array_merge( array_chunk( $normal, self::BATCH_SIZE ), $flagged );

		foreach ( array_slice( $batches, 0, self::MAX_REQUESTS ) as $batch ) {
			$ids    = array_map( 'intval', array_column( $batch, 'id' ) );
			$answer = $this->cdn->purge_objects( array_column( $batch, 'remote_key' ) );

			if ( is_array( $answer ) && '' !== (string) ( $answer['job_id'] ?? '' ) ) {
				$this->tasks->mark_requested( $ids, (string) $answer['job_id'] );
				continue;
			}

			$status = $answer instanceof \WP_Error ? $this->status_of( $answer ) : 0;
			if ( 404 === $status ) {
				// No live storage: nothing is left to delete.
				$this->tasks->delete_all();
				return;
			}

			if ( 400 === $status ) {
				Logger::log_error( 'The panel refused CDN keys as invalid paths.', array( 'count' => count( $ids ) ) );
				$this->defer( $batch, self::ERROR_INVALID_PATH );
				continue;
			}

			// 5xx, 429, network or an answer without a job: keep the tasks, and stop, as the rest would fail alike.
			$this->defer( $batch, '' );
			return;
		}
	}

	/**
	 * A job is done: an object deleted while a served row named its key (the content was uploaded
	 * again after the request) is gone. Take those rows back to `modified` and ask for a push.
	 *
	 * @param string[] $keys
	 */
	private function requeue_served_rows( array $keys ): void {
		$rows = array();
		foreach ( $this->files->open_rows_by_remote_keys( $keys ) as $key => $served ) {
			foreach ( $served as $row ) {
				$rows[] = array(
					'id'         => $row['id'],
					'remote_key' => (string) $key,
				);
			}
		}
		if ( array() === $rows || 0 === $this->files->mark_modified_externally( $rows ) ) {
			return;
		}

		Logger::log_warning( 'CDN objects of served files were deleted by a purge job; the files are uploaded again.', array( 'rows' => count( $rows ) ) );
		do_action( CdnFileTrackingService::FILES_INVALIDATED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * Put a batch back in the queue after a failed request, each task after its own backoff.
	 *
	 * @param array<int,array<string,mixed>> $batch
	 */
	private function defer( array $batch, string $code ): void {
		$by_delay = array();
		foreach ( $batch as $task ) {
			$by_delay[ self::BACKOFF[ max( 0, min( (int) $task['attempts'], 4 ) ) ] ][] = (int) $task['id'];
		}

		foreach ( $by_delay as $delay => $ids ) {
			$this->tasks->requeue( $ids, gmdate( 'Y-m-d H:i:s', time() + $delay ), $code );
		}
	}

	/**
	 * A job failed, was cancelled or is unknown: request its tasks again, and report it.
	 *
	 * @param int[] $ids
	 */
	private function job_lost( array $ids, string $job_id, string $reason ): void {
		Logger::log_error(
			'A CDN purge job did not finish; the objects are requested again.',
			array(
				'id'     => $job_id,
				'reason' => $reason,
				'count'  => count( $ids ),
			)
		);
		$this->tasks->requeue( $ids, gmdate( 'Y-m-d H:i:s' ), self::ERROR_JOB_FAILED );
	}

	private function status_of( \WP_Error $error ): int {
		$data = $error->get_error_data();

		return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
	}
}
