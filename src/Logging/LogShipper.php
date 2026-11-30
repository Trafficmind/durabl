<?php

namespace Durabl\Plugin\Logging;

use Durabl\Plugin\Compat\Cron;
use FilesystemIterator;
use SplFileInfo;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PlatformConnection;

defined( 'ABSPATH' ) || exit;

/**
 * Ships the plugin's file-based logs (warning/error/fatal) to the platform
 * with at-least-once delivery.
 *
 * Spool (outbox) model — never reads a live channel file directly:
 *   1. {@see Logger::rotate_into()} atomically moves the current shippable day
 *      files into the outbox, leaving writers to recreate today's file on their
 *      next entry.
 *   2. {@see self::drain()} streams the whole outbox as one ordered line stream
 *      and POSTs it in chunks of {@see self::BATCH_LINES} via
 *      {@see PlatformConnection::submit_logs()}, coalescing across files so a
 *      pile of tiny files ships in one request instead of one-POST-per-file.
 *      Lines are self-describing (each carries its `level`), so a single POST may
 *      mix channels. A file is deleted once all of its lines have landed.
 *   3. On a failed POST the run stops (the upstream is unhealthy) and, for every
 *      file whose lines were in that POST, the already-delivered prefix is
 *      trimmed (so the next run resumes at the first undelivered line). A file
 *      that shipped a chunk this run is draining, not poison, so its attempt
 *      counter (encoded in the filename, {@see self::ATTEMPT_RE}) is reset; a
 *      file that delivered nothing has its counter bumped. The natural retry
 *      cadence is the shipping cron interval. After {@see self::MAX_ATTEMPTS}
 *      bumps the file is moved to the dead-letter folder so a single poison
 *      batch can never wedge the queue. A **429** is the exception: it means
 *      "come back later", not "this batch is undeliverable", so it defers the
 *      file without touching its counter — see {@see self::flush()}.
 *   4. The run is bounded by a wall-clock budget ({@see self::run_budget_seconds()}):
 *      when it is spent the tick yields after the in-flight POST, checkpointing
 *      the delivered prefix so the next hourly run resumes there. A storm of
 *      errors therefore drains over several ticks instead of running one tick
 *      until PHP hard-kills it.
 *
 * Delivery is at-least-once with no de-duplication: a POST that lands
 * server-side but whose response is lost looks like a failure here, so the
 * boundary chunk is re-sent and the receiver appends it again. Duplicate
 * diagnostic lines are acceptable noise — that tolerance (not a per-line `id`)
 * is what makes re-sending a chunk safe.
 *
 * This class deliberately does no Logger writes of its own: a warning emitted on
 * a delivery failure would itself become a shippable line and feed back into the
 * queue. Callers read the returned counts instead. Gating lives in the caller and
 * is consent alone — see CronRegistry / the shipping cron hook. Credentials are
 * not a gate at any level: whether one is usable picks the route inside
 * {@see \Durabl\Plugin\Client\PlatformConnection::submit_logs()}, which this
 * class neither knows nor needs to know — it sees one call that returns or throws.
 */
class LogShipper {

	/** Outbox / dead-letter live under the logs tree so PrivateStorage::purge() reaps them on uninstall. */
	public const OUTBOX_SUB_DIR      = '.outbox';
	public const DEAD_LETTER_SUB_DIR = '.dead_letter';

	/** Matches the `.aN` attempt marker before the `.log` extension. */
	private const ATTEMPT_RE = '/\.a(\d+)\.log$/';

	/** WP-Cron action hook that triggers a shipping run. */
	public const SHIP_HOOK = DURABL_PREFIX . 'ship_logs';

	/**
	 * First-run offset for the shipping job, in seconds — one WP `hourly`
	 * interval, so the first run doesn't compete with the activation request.
	 * Literal rather than HOUR_IN_SECONDS so the class loads under unit tests
	 * where WP core constants are absent.
	 */
	public const SHIP_INTERVAL_SECONDS = 3600;

	/** Log lines per POST. A day file larger than this is split across calls. */
	private const BATCH_LINES = 500;

	/** Delivery attempts before a batch is dead-lettered. */
	private const MAX_ATTEMPTS = 5;

	/**
	 * Outcome of one POST: delivered, retry later untouched, or a failed attempt.
	 * FLUSH_DEFER exists because the receiver's throttles (per-IP rate limit, daily
	 * file cap — both reachable on the public log route, which an unconnected
	 * install always uses) answer 429, and treating that as a failed attempt would
	 * march a perfectly deliverable batch to dead-letter in MAX_ATTEMPTS ticks
	 * while the receiver was merely busy.
	 */
	private const FLUSH_OK     = 'ok';
	private const FLUSH_DEFER  = 'defer';
	private const FLUSH_FAILED = 'failed';

	/** Receiver backpressure: retry the batch as-is rather than counting an attempt. */
	private const HTTP_TOO_MANY_REQUESTS = 429;

	/** Per-tick wall-clock budget (s) on generous/unlimited hosts; halved on stricter ones. */
	private const RUN_SECONDS = 30;

	/** Cap on PHP's max_execution_time before halving it for the run budget (mirrors ScanTimer). */
	private const MAX_INI_RUN_SECONDS = 90;

	/** @var PlatformConnection */
	private $connection;
	/** @var int|null */
	private $run_budget_seconds;

	/**
	 * Construct the shipper.
	 *
	 * @param PlatformConnection $connection         Transport for the log POSTs.
	 * @param int|null             $run_budget_seconds Per-tick wall-clock budget; null derives
	 *                                                 it from PHP's execution limit. Test seam
	 *                                                 (0 yields after the first POST).
	 */
	public function __construct(
		PlatformConnection $connection,
		?int $run_budget_seconds = null
	) {
		$this->connection         = $connection;
		$this->run_budget_seconds = $run_budget_seconds;
	}

	/**
	 * Rotate pending logs into the outbox and attempt delivery of everything
	 * queued there. Safe to call repeatedly; the caller is responsible for the
	 * consent gate. Credential usability only selects the route inside
	 * {@see PlatformConnection::submit_logs()}.
	 *
	 * `batches` counts POSTs sent (not files), since one POST may coalesce lines
	 * from several files. `failed` counts files whose attempt counter was bumped;
	 * `deferred` counts files the receiver asked us to retry later (429), which are
	 * left untouched and so are deliberately *not* failures.
	 *
	 * @return array{batches:int, lines:int, failed:int, deferred:int, dead_lettered:int}
	 */
	public function ship(): array {
		$result = array(
			'batches'       => 0,
			'lines'         => 0,
			'failed'        => 0,
			'deferred'      => 0,
			'dead_lettered' => 0,
		);

		// No stored tree name means no tree to ship from — and rotating would create an
		// outbox under a directory no later run will visit (LogsDirectory::persisted()).
		if ( ! LogsDirectory::persisted() ) {
			return $result;
		}

		$outbox = $this->outbox_dir();
		Logger::rotate_into( $outbox );

		$this->drain( $this->batch_files( $outbox ), $result );

		return $result;
	}

	/**
	 * Stream the outbox as one ordered line stream and POST it in chunks of at
	 * most {@see self::BATCH_LINES}, coalescing across files so many small files
	 * ship in a single request. Peak memory is bounded by the chunk size, not the
	 * outbox size. Blank and malformed lines are skipped so one corrupt line
	 * cannot poison the batch.
	 *
	 * A file whose lines have all landed is deleted; a file straddling a chunk
	 * boundary keeps its committed offset so a later flush can finish it. On a
	 * failed POST the run stops and every file with undelivered lines in that POST
	 * is checkpointed via {@see self::fail_buffer()} — its prefix trimmed and, per
	 * whether it made progress, its attempt counter reset or bumped. Files not yet
	 * reached stay untouched (attempt 0) and are retried next run. A 429 stops the
	 * run the same way but bumps nothing: {@see self::flush()} reports it as
	 * {@see self::FLUSH_DEFER} and the whole batch is retried next tick.
	 *
	 * The run is also bounded by a wall-clock budget ({@see self::run_budget_seconds()}):
	 * after each successful POST, if the budget is spent the run yields — it
	 * checkpoints the current file's delivered prefix (a deliberate yield is not a
	 * failure, so no attempt change) and leaves the rest of the outbox untouched
	 * for the next hourly tick. Without this a storm of errors could pile up more
	 * lines than one tick can POST and the run would fire requests until PHP
	 * hard-killed it mid-POST, wasting the tail of the tick.
	 *
	 * @param string[]                                              $files  Outbox batch files, sorted.
	 * @param array{batches:int,lines:int,failed:int,deferred:int,dead_lettered:int} $result Mutated in place.
	 */
	private function drain( array $files, array &$result ): void {
		$buffer = array();
		// Fully-read files whose tail sits in the unflushed buffer, each with the
		// byte offset of its already-delivered prefix: [ ['path'=>.., 'committed'=>..], .. ].
		$pending  = array();
		$deadline = $this->now() + $this->run_budget_seconds();

		foreach ( $files as $file ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			$handle = @fopen( $file, 'rb' );
			if ( false === $handle ) {
				// Unreadable (e.g. transient disk pressure): bump it but keep
				// draining the rest — its lines never entered the buffer.
				++$result['failed'];
				if ( $this->record_failure( $file ) ) {
					++$result['dead_lettered'];
				}
				continue;
			}

			// Byte offset of this file's first not-yet-delivered line.
			$committed = 0;
			$failed    = false;
			$deferred  = false;
			$yielded   = false;
			try {
				while ( true ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgets
					$line = fgets( $handle );
					if ( false === $line ) {
						break;
					}
					$decoded = json_decode( trim( $line ), true );
					if ( ! is_array( $decoded ) ) {
						continue;
					}
					$buffer[] = $decoded;

					if ( count( $buffer ) < self::BATCH_LINES ) {
						continue;
					}
					$outcome = $this->flush( $buffer );
					if ( self::FLUSH_OK !== $outcome ) {
						$failed   = true;
						$deferred = self::FLUSH_DEFER === $outcome;
						break;
					}
					$result['lines'] += count( $buffer );
					++$result['batches'];
					foreach ( $pending as $done ) {
						$this->delete( $done['path'] );
					}
					$pending = array();
					// A failed ftell() keeps the last known offset: that prefix is
					// delivered, so the worst case is resending this batch.
					$position = ftell( $handle );
					if ( false !== $position ) {
						$committed = $position;
					}
					$buffer = array();

					// Budget spent: stop here so a huge backlog can't run the tick
					// until PHP kills it. Pending files were just deleted, so only
					// this file's tail (from $committed) is still queued.
					if ( $this->now() >= $deadline ) {
						$yielded = true;
						break;
					}
				}
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle );
			}

			if ( $failed ) {
				// The current file's tail (from $committed) and every pending
				// file's tail were in the failed POST.
				$this->fail_buffer( $pending, $file, $committed, $result, $deferred );
				return;
			}

			if ( $yielded ) {
				// Checkpoint the delivered prefix and resume from it next tick;
				// the unreached files stay queued. Not a failed attempt, so the
				// attempt counter is left untouched.
				$this->truncate_delivered_prefix( $file, $committed );
				return;
			}

			// File fully read. Its tail either still waits in the buffer for a
			// later flush, or was already flushed exactly at the boundary.
			if ( array() !== $buffer ) {
				$pending[] = array(
					'path'      => $file,
					'committed' => $committed,
				);
			} else {
				$this->delete( $file );
			}
		}

		// Trailing partial buffer spanning whatever pending files remain.
		if ( array() === $buffer ) {
			return;
		}
		$outcome = $this->flush( $buffer );
		if ( self::FLUSH_OK === $outcome ) {
			$result['lines'] += count( $buffer );
			++$result['batches'];
			foreach ( $pending as $done ) {
				$this->delete( $done['path'] );
			}
		} else {
			$this->fail_buffer( $pending, null, 0, $result, self::FLUSH_DEFER === $outcome );
		}
	}

	/**
	 * Checkpoint every file whose lines were in a failed POST. A file that
	 * shipped a full chunk from its own lines this run ($committed > 0) is
	 * draining, not poison: its delivered prefix is trimmed (so the retry resumes
	 * at the first undelivered line) and its attempt counter is *reset*, since
	 * counting a run that made progress would prematurely dead-letter a steadily
	 * shrinking batch. A file with nothing delivered ($committed 0) is bumped
	 * toward dead-letter so a genuinely undeliverable batch can't wedge the queue —
	 * unless $deferred, i.e. the POST was refused with a 429. Backpressure says
	 * nothing about the batch, so such a file is left exactly as it is, counter
	 * included, and retried whole next tick. Without that distinction a throttled
	 * receiver would dead-letter deliverable diagnostics after MAX_ATTEMPTS ticks,
	 * and on the public route (an unconnected install's only one) that is a state
	 * any single noisy caller can cause.
	 *
	 * @param array<int, array{path:string, committed:int}>          $pending Fully-read files in the failed buffer.
	 * @param string|null                                            $current File still being read when the POST failed, or null (trailing flush).
	 * @param int                                                    $current_committed Delivered offset of $current.
	 * @param array{batches:int,lines:int,failed:int,deferred:int,dead_lettered:int} $result Mutated in place.
	 * @param bool                                                   $deferred POST refused with 429 — retry later, don't count an attempt.
	 */
	private function fail_buffer(
		array $pending,
		?string $current,
		int $current_committed,
		array &$result,
		bool $deferred = false
	): void {
		if ( null !== $current ) {
			$pending[] = array(
				'path'      => $current,
				'committed' => $current_committed,
			);
		}

		foreach ( $pending as $entry ) {
			if ( $entry['committed'] > 0 ) {
				// Forward progress: resume at the remainder and clear attempts.
				$this->truncate_delivered_prefix( $entry['path'], $entry['committed'] );
				$this->reset_attempts( $entry['path'] );
				continue;
			}

			if ( $deferred ) {
				// Receiver busy, batch untouched — treated like a budget yield.
				++$result['deferred'];
				continue;
			}

			// Nothing of this file landed — bump it toward dead-letter.
			++$result['failed'];
			if ( $this->record_failure( $entry['path'] ) ) {
				++$result['dead_lettered'];
			}
		}
	}

	/**
	 * Drop the already-delivered prefix [0, $offset) from a batch file so a
	 * resumed run re-sends only the remainder. No-op when nothing was delivered
	 * ($offset 0) — the next attempt re-reads the whole file as before. The
	 * remainder is streamed to a temp file and atomically renamed over the
	 * original, so a crash mid-rewrite leaves the full batch intact; on any I/O
	 * error we bail and leave the original untouched — the worst case is the
	 * whole batch is re-sent and a few lines land twice (acceptable for
	 * diagnostics, the receiver does not dedup), never data loss.
	 */
	private function truncate_delivered_prefix( string $file, int $offset ): void {
		if ( $offset <= 0 ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$src = @fopen( $file, 'rb' );
		if ( false === $src ) {
			return;
		}
		if ( -1 === fseek( $src, $offset ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $src );
			return;
		}

		$tmp = $file . '.tmp';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$dst = @fopen( $tmp, 'wb' );
		if ( false === $dst ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $src );
			return;
		}

		$copied = stream_copy_to_stream( $src, $dst );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $src );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $dst );

		if ( false === $copied ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $tmp );
			return;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $tmp, $file ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
			@unlink( $tmp );
		}
	}

	/** Wall-clock now, in seconds (microsecond precision). Seam for deterministic tests. */
	protected function now(): float {
		return microtime( true );
	}

	/**
	 * Per-tick wall-clock budget in seconds. Mirroring {@see \Durabl\Plugin\Scanner\ScanTimer},
	 * it is half of PHP's hard execution limit (so the cooperative yield fires
	 * before PHP can kill the run mid-POST), capped via {@see self::MAX_INI_RUN_SECONDS}
	 * and bounded by {@see self::RUN_SECONDS}. Unlimited mode (max_execution_time = 0,
	 * e.g. CLI cron) falls back to RUN_SECONDS — the tick still yields and the next
	 * hourly run resumes from the committed offset. An explicit constructor
	 * override (including 0) wins, for tests.
	 */
	private function run_budget_seconds(): int {
		if ( null !== $this->run_budget_seconds ) {
			return $this->run_budget_seconds;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$ini = (int) @ini_get( 'max_execution_time' );
		if ( $ini <= 0 ) {
			return self::RUN_SECONDS;
		}
		$safe_ini = min( $ini, self::MAX_INI_RUN_SECONDS );
		return max( 1, min( self::RUN_SECONDS, (int) floor( $safe_ini / 2 ) ) );
	}

	/**
	 * POST one chunk of decoded log entries. Returns false on a delivery error so
	 * the caller leaves the batch queued for retry.
	 *
	 * Catches \Throwable, not just ApiException: a third-party plugin hooked into
	 * WP's HTTP layer (pre_http_request / http_request_args) can throw on the
	 * outbound request, and that must funnel into the normal fail → bump →
	 * dead-letter path rather than escape ship() uncaught. An uncaught throwable
	 * would abort the tick without recording a failure, so a deterministic one
	 * would wedge the never-purged outbox forever and grow it without bound. The
	 * dead-letter cap is the backstop, so a genuine bug surfaces as a dead-lettered
	 * batch (LogShipper must not log — that would feed back into the queue).
	 *
	 * @param array<int, array<string, mixed>> $chunk
	 */
	private function flush( array $chunk ): string {
		try {
			$this->connection->submit_logs( $chunk );
			return self::FLUSH_OK;
		} catch ( ApiException $e ) {
			// 429 is backpressure, not a verdict on the batch: the receiver's
			// per-IP limiter and daily file cap both answer it, and both clear on
			// their own. Only a non-429 rejection counts an attempt.
			return self::HTTP_TOO_MANY_REQUESTS === $e->status ? self::FLUSH_DEFER : self::FLUSH_FAILED;
		} catch ( \Throwable $e ) {
			return self::FLUSH_FAILED;
		}
	}

	/**
	 * Bump the attempt counter encoded in the filename. Once the budget is spent
	 * the batch moves to the dead-letter folder. Returns true when dead-lettered.
	 */
	private function record_failure( string $file ): bool {
		$attempts = $this->attempts_of( $file ) + 1;

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			$this->move_to_dead_letter( $file );
			return true;
		}

		$base = preg_replace( self::ATTEMPT_RE, '', basename( $file ) );
		$dest = dirname( $file ) . '/' . $base . '.a' . $attempts . '.log';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
		@rename( $file, $dest );

		return false;
	}

	/**
	 * Clear the `.aN` attempt marker after forward progress, so a batch that
	 * keeps shipping a chunk per run never marches toward dead-letter while it
	 * still shrinks. No-op on an already-unmarked (attempt-0) file.
	 */
	private function reset_attempts( string $file ): void {
		if ( 0 === $this->attempts_of( $file ) ) {
			return;
		}
		$dest = dirname( $file ) . '/' . preg_replace( self::ATTEMPT_RE, '.log', basename( $file ) );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
		@rename( $file, $dest );
	}

	/** Failed-attempt count parsed from the filename; 0 for a freshly-rotated file. */
	private function attempts_of( string $file ): int {
		return 1 === preg_match( self::ATTEMPT_RE, $file, $m ) ? (int) $m[1] : 0;
	}

	/** Move an exhausted batch into the dead-letter folder, stripping the attempt marker. */
	private function move_to_dead_letter( string $file ): void {
		$dir = self::dead_letter_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$base = preg_replace( self::ATTEMPT_RE, '.log', basename( $file ) );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
		@rename( $file, rtrim( $dir, '/' ) . '/' . $base );
	}

	/**
	 * Absolute paths of every batch file in the outbox, sorted for deterministic
	 * delivery order.
	 *
	 * @return string[]
	 */
	private function batch_files( string $dir ): array {
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$files = array();
		foreach ( new FilesystemIterator( $dir, FilesystemIterator::SKIP_DOTS ) as $entry ) {
			// Skip the transient remainder file an in-progress prefix-trim is
			// still writing — it's not a deliverable batch until renamed.
			if ( $entry instanceof SplFileInfo && $entry->isFile() && 'tmp' !== $entry->getExtension() ) {
				$files[] = $entry->getPathname();
			}
		}
		sort( $files );
		return $files;
	}

	/** Remove a successfully-delivered batch file. */
	private function delete( string $file ): void {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
		@unlink( $file );
	}

	private function outbox_dir(): string {
		return Logger::logs_root() . '/' . self::OUTBOX_SUB_DIR;
	}

	/**
	 * Absolute path of the dead-letter folder. Public so {@see LogsPurger} can
	 * age out exhausted batches without duplicating the directory name.
	 */
	public static function dead_letter_dir(): string {
		return Logger::logs_root() . '/' . self::DEAD_LETTER_SUB_DIR;
	}

	/**
	 * Book the recurring shipping job if it isn't already scheduled, on WP's
	 * built-in `hourly` interval. The event fires unconditionally; the consent
	 * gate lives in the hook handler (Plugin::handle_ship_logs) so toggling
	 * consent takes effect without rescheduling. Connection state is not a gate —
	 * an unconnected install ships too, over the public route — so this booking
	 * stays unconditional in the same way it always has. First run is deferred one
	 * interval so we don't compete with the activation request.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::SHIP_HOOK ) ) {
			wp_schedule_event( time() + self::SHIP_INTERVAL_SECONDS, 'hourly', self::SHIP_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::SHIP_HOOK );
	}
}
