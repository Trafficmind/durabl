<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\ScannerConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanFileEntry;
use Durabl\Plugin\Model\ScanIncrementalFinding;
use Durabl\Plugin\Model\ScanPathQueueItem;
use Durabl\Plugin\Repository\MalwareAnalysisCacheRepository;
use Durabl\Plugin\Repository\ScanPathQueueRepository;
use Durabl\Plugin\Scanner\Checks\FileIndexCheck;
use Durabl\Plugin\Scanner\LocalSignatureScanner;
use Durabl\Plugin\Scanner\MalwareAnalysisService;
use Durabl\Plugin\Scanner\MalwareFileScanPolicy;
use Durabl\Plugin\Scanner\MalwareFindingFactory;
use Durabl\Plugin\Scanner\OfficialChecksumLookup;
use Durabl\Plugin\Scanner\ScanFileClassifier;
use Durabl\Plugin\Scanner\ScanPathPolicy;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Scanner\Notifications\ScanNotificationDispatcher;
use Durabl\Plugin\Scanner\Settings\ScanPerformance;

defined( 'ABSPATH' ) || exit;

/**
 * The incremental worker: takes paths off the queue, reads their current bytes,
 * hashes exactly those bytes and analyses them.
 *
 * Invariants:
 * - Integrity: the digests used for the official-checksum match, the cache lookup,
 *   the result lookup, the upload and the finding are those of the bytes read in
 *   this tick. No stored digest (file index, delta baseline, queue, hook) is ever
 *   used as the version.
 * - No false clean: a finding is resolved only by a clean/known verdict on the
 *   current version or by a proven deletion. Errors, gates, policy changes and
 *   stale verdicts never resolve anything.
 * - No silent drop: a queue row leaves only with a confirmed outcome (clean,
 *   known, malicious, deleted, out_of_scope, oversized_local); everything else
 *   returns it to `pending` with a backoff or keeps it `awaiting`.
 * - Privacy: nothing leaves the site — no result lookup, upload, checksum or
 *   signature fetch — unless the incremental remote opt-in is on *and* the full
 *   scan's own remote gates pass. Both are re-read every tick.
 *
 * Scheduler-agnostic: the caller holds the `scan_targeted` lock, which is also
 * what makes stale recovery safe (a live owner cannot be recovered).
 */
class TargetedScanService {

	/** Claim lease; longer than any tick (see FR-37). */
	public const LEASE_SECONDS = 900;

	/** Backoff per retry, then the last value (6 h cap). A row is never dropped by count. */
	public const RETRY_DELAYS_SECONDS = array( 60, 300, 900, 3600, 21600 );

	/**
	 * The retry code of a row the local engine could not decide for want of a
	 * signature pool — the one wait {@see self::resume_waiting_for_signatures()} ends.
	 */
	public const SIGNATURES_UNAVAILABLE = 'signatures_unavailable';

	/** Files at most this large are read into memory; larger ones are streamed. */
	public const MAX_MEMORY_BYTES = MalwareAnalysisService::UPLOAD_MAX_FILE_BYTES;

	/** Per-tick budgets (quartered under low_resource). */
	public const MAX_FILES_PER_TICK   = 200;
	public const MAX_BYTES_PER_TICK   = 64 * 1024 * 1024;
	public const MAX_SUBMITS_PER_TICK = 20;

	/** Rows claimed per round / polled per tick. */
	private const CLAIM_BATCH = 20;
	private const POLL_BATCH  = MalwareAnalysisService::BATCH_MAX_HASHES;

	/** @var ScanPathQueueRepository */
	private $queue;
	/** @var ScanPathPolicy */
	private $policy;
	/** @var ScanFileClassifier */
	private $classifier;
	/** @var OfficialChecksumLookup */
	private $checksums;
	/** @var LocalSignatureScanner */
	private $scanner;
	/** @var MalwareAnalysisService */
	private $analysis;
	/** @var MalwareFindingFactory */
	private $factory;
	/** @var MalwareFileScanPolicy */
	private $file_policy;
	/** @var MalwareAnalysisCacheRepository */
	private $cache;
	/** @var IncrementalFindingsService */
	private $findings;
	/** @var ScanNotificationDispatcher|null */
	private $notifier;

	/**
	 * This tick's counters.
	 *
	 * @var array<string,int>
	 */
	private $stats = array();

	/**
	 * The signature pool, loaded once per tick.
	 *
	 * @var array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}>|null
	 */
	private $pool;

	/** @var bool */
	private $remote = false;

	/** @var int */
	private $submits = 0;

	/** Set once this tick's submit budget is spent: no further rows are claimed.
	 *
	 * @var bool */
	private $submit_capped = false;

	/** @var int */
	private $bytes = 0;

	/** This tick's wall-clock deadline, handed to the local signature engine.
	 *
	 * @var float|null */
	private $deadline;

	public function __construct(
		ScanPathQueueRepository $queue,
		ScanPathPolicy $policy,
		ScanFileClassifier $classifier,
		OfficialChecksumLookup $checksums,
		LocalSignatureScanner $scanner,
		MalwareAnalysisService $analysis,
		MalwareFindingFactory $factory,
		MalwareFileScanPolicy $file_policy,
		MalwareAnalysisCacheRepository $cache,
		IncrementalFindingsService $findings,
		?ScanNotificationDispatcher $notifier = null
	) {
		$this->notifier    = $notifier;
		$this->queue       = $queue;
		$this->policy      = $policy;
		$this->classifier  = $classifier;
		$this->checksums   = $checksums;
		$this->scanner     = $scanner;
		$this->analysis    = $analysis;
		$this->factory     = $factory;
		$this->file_policy = $file_policy;
		$this->cache       = $cache;
		$this->findings    = $findings;
	}

	/** Whether background monitoring is switched on. */
	public function monitoring_enabled(): bool {
		return ScanAdvanced::incremental_monitoring();
	}

	/** The incremental remote opt-in AND the full remote analysis: a preview runs in a full scan only. */
	public function remote_allowed(): bool {
		return ScanAdvanced::incremental_monitoring() && ScanAdvanced::incremental_remote_analysis() && $this->file_policy->full_analysis_available();
	}

	/**
	 * One worker tick.
	 *
	 * @return array<string,int> Counters for the tick summary log.
	 */
	public function run_tick( int $budget_seconds ): array {
		$this->stats   = array();
		$this->pool    = null;
		$this->submits = 0;
		$this->bytes   = 0;

		$this->submit_capped = false;
		$this->deadline      = null;

		if ( ! $this->monitoring_enabled() || ! $this->any_engine_enabled() ) {
			return $this->stats;
		}

		$now          = $this->now();
		$this->remote = $this->remote_allowed();
		if ( ! $this->remote ) {
			$this->count( 'gate_closed', $this->queue->awaiting_to_pending( $now ) );
		}
		$this->count( 'recovered', $this->queue->recover_stale( $now ) );
		$woken = $this->resume_if_signatures_arrived( $now );
		if ( $woken > 0 ) {
			$this->count( 'woken', $woken );
		}

		$low      = ! empty( ScanPerformance::get()['low_resource'] );
		$deadline = microtime( true ) + max( 1, $budget_seconds );
		$files    = $low ? intdiv( self::MAX_FILES_PER_TICK, 4 ) : self::MAX_FILES_PER_TICK;
		$bytes    = $low ? intdiv( self::MAX_BYTES_PER_TICK, 4 ) : self::MAX_BYTES_PER_TICK;

		// The signature pass costs the file's size times the catalogue, so one file can
		// outlast the whole tick: the engine gets the same deadline this loop obeys.
		$this->deadline = $deadline;

		if ( $this->remote ) {
			$this->poll( $now );
		}

		$done = 0;
		// A row released for want of submit budget is due again at once, so claiming
		// more after the budget is spent would only re-read and re-look-up the same
		// files; the next tick is booked immediately while work is due.
		while ( ! $this->submit_capped && microtime( true ) < $deadline && $done < $files && $this->bytes < $bytes ) {
			$items = $this->queue->claim_pending( self::CLAIM_BATCH, $this->now(), self::LEASE_SECONDS );
			if ( empty( $items ) ) {
				break;
			}
			foreach ( $items as $item ) {
				if ( microtime( true ) >= $deadline || $done >= $files || $this->bytes >= $bytes ) {
					$this->queue->release_unstarted( $item->id, (string) $item->claim_token, $this->now() );
					continue;
				}
				++$done;
				$this->process( $item );
			}
		}

		$this->findings->purge_resolved( $this->now() );
		return $this->stats;
	}

	/** Whether the queue holds work due now. */
	public function has_due_work(): bool {
		return $this->queue->has_due( $this->now() );
	}

	/** Seconds until a queued row needs the worker; null for an empty queue. */
	public function seconds_until_due(): ?int {
		$at = $this->queue->next_due_at();

		return null === $at ? null : max( 0, $at - $this->now() );
	}

	/**
	 * A signature catalogue has just been cached: every row backing off under
	 * {@see self::SIGNATURES_UNAVAILABLE} is due now instead of after its backoff,
	 * which reaches 6 h for a site whose first full scan came late. Nothing is
	 * resolved or dropped — the rows are read again and decided on their current
	 * bytes, like any other due row; a full scan that ran meanwhile is no verdict
	 * on them.
	 *
	 * @return int Rows made due.
	 */
	public function resume_waiting_for_signatures(): int {
		return $this->queue->wake( self::SIGNATURES_UNAVAILABLE, $this->now() );
	}

	/**
	 * The worker's own half of {@see self::resume_waiting_for_signatures()}: the
	 * event-driven wake misses the rows a tick already running holds — the pool is
	 * loaded once per tick, so rows claimed after the catalogue landed mid-tick are
	 * still retried against the empty pool and booked up to 6 h out. The next tick
	 * finds them here, a minute later. Steady state costs one indexed read: the
	 * cache is read only while a row waits for it. The cache alone, never the
	 * remote pool — what this answers is whether the cache filled, the question the
	 * event answers too, and with the remote opt-in on `pool()` would fetch the
	 * catalogue on every tick for as long as the download keeps failing.
	 */
	private function resume_if_signatures_arrived( int $now ): int {
		if ( ! $this->queue->has_backing_off( self::SIGNATURES_UNAVAILABLE, $now ) || empty( $this->scanner->signatures( false ) ) ) {
			return 0;
		}
		return $this->queue->wake( self::SIGNATURES_UNAVAILABLE, $now );
	}

	// ─── pending items ───────────────────────────────────────────────────────

	private function process( ScanPathQueueItem $item ): void {
		try {
			$verdict = $this->validate( $item );
			if ( null === $verdict ) {
				return;
			}
			list( $logical_abs, $real, $linked ) = $verdict;

			clearstatcache( true, $real );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed stat is a retryable read error.
			$before = @stat( $real );
			if ( false === $before ) {
				$this->retry( $item, 'read_failed' );
				return;
			}
			$size = (int) $before['size'];
			if ( $size > FileIndexCheck::MAX_FILE_SIZE ) {
				$this->close( $item, 'oversized_local' );
				return;
			}

			$read = $size <= self::MAX_MEMORY_BYTES ? $this->read_whole( $real, $size ) : $this->read_stream( $real, $size, $logical_abs );
			if ( null === $read ) {
				$this->retry( $item, 'read_failed' );
				return;
			}
			if ( $read['timed_out'] ) {
				// The signature pass did not finish, so there is no verdict to apply —
				// and "nothing matched yet" must never complete the row as clean.
				$this->retry( $item, 'scan_deadline' );
				return;
			}
			$this->bytes += $size;

			$outcome = $this->analyse( $item, $logical_abs, $read, $linked );

			clearstatcache( true, $real );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A vanished file after the read is a change like any other.
			$after = @stat( $real );
			$stale = false === $after || (int) $after['size'] !== $size || (int) $after['mtime'] !== (int) $before['mtime'];
			if ( $stale && ! $this->queue->enqueue( array( $item->rel_path ), ScanPathQueueItem::SOURCE_DELTA, $this->now() ) ) {
				// The change could not be recorded; completing now would forget it.
				$this->retry( $item, 'db_error' );
				return;
			}

			$this->apply( $item, $outcome, $read['md5'], $stale, $read['sha256'] );
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Incremental scan: targeted analysis failed; the path stays queued.',
				array( 'exception' => get_class( $e ) )
			);
			$this->retry( $item, 'other' );
		}
	}

	/**
	 * Level A and B path checks. Handles every terminal or retry answer itself
	 * and returns null then; otherwise the logical path, the real path to open and
	 * whether the file itself is a symlink.
	 *
	 * @return array{0:string,1:string,2:bool}|null
	 */
	private function validate( ScanPathQueueItem $item ): ?array {
		$logical = $this->policy->validate_logical( $item->rel_path );
		if ( ! $logical['ok'] ) {
			$this->out_of_scope( $item, '' !== $logical['detail'] ? $logical['detail'] : 'out_of_scope' );
			return null;
		}

		$missing = $this->policy->confirm_missing( $logical['logical_abs'] );
		if ( ScanPathPolicy::MISSING_CONFIRMED === $missing ) {
			if ( ! $this->queue->refresh_lease( $item->id, (string) $item->claim_token, $this->now(), self::LEASE_SECONDS ) ) {
				$this->count( 'lost' );
				return null;
			}
			if ( ! $this->findings->resolve_deleted( $item->rel_path, $this->now() ) ) {
				$this->retry( $item, 'db_error' );
				return null;
			}
			$this->close( $item, 'deleted' );
			return null;
		}
		if ( ScanPathPolicy::MISSING_UNVERIFIABLE === $missing ) {
			$this->retry( $item, 'parent_unverifiable' );
			return null;
		}

		$real = $this->policy->resolve_existing( $logical['logical_abs'] );
		if ( null === $real ) {
			$this->out_of_scope( $item, ScanPathPolicy::DETAIL_OUTSIDE_ROOTS );
			return null;
		}

		// A symlinked file is read through its target but was checked under its own
		// name, so the target must pass the exclusion rules too — and analyse() keeps
		// it local, since the manifest that classified it describes the link's path.
		$linked = is_link( $logical['logical_abs'] );
		if ( $linked && $this->classifier->is_excluded( $this->classifier->relative_path( $real ), $real ) ) {
			$this->out_of_scope( $item, ScanPathPolicy::DETAIL_NOT_SCANNABLE );
			return null;
		}
		return array( $logical['logical_abs'], $real, $linked );
	}

	/**
	 * Decides the engine and runs it on the bytes already read.
	 *
	 * @param array{bytes:?string,md5:string,sha256:string,stream_match:?array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string},matched:bool,timed_out:bool} $read
	 * @param bool                                                           $linked The file is a symlink: never sent remotely.
	 * @return array{kind:string,finding?:\Durabl\Plugin\Scanner\Checks\CheckFinding,engine?:string,code?:string,cache?:array{score:float,summary:string,analyzed_at:string}}
	 */
	private function analyse( ScanPathQueueItem $item, string $logical_abs, array $read, bool $linked ): array {
		$class = $this->checksums->lookup( $logical_abs, $read['md5'], $read['sha256'], $this->remote, $read['bytes'] );
		if ( OfficialChecksumLookup::KNOWN === $class['status'] ) {
			return array( 'kind' => 'known' );
		}

		$file = array(
			'rel_path'    => $item->rel_path,
			'abs_path'    => $logical_abs,
			'file_status' => $this->file_status( $class['status'] ),
			'component'   => $class['component'],
		);

		if ( OfficialChecksumLookup::MODIFIED === $class['status'] ) {
			if ( $this->remote && ! $linked && null !== $read['bytes'] && ! MalwareFileScanPolicy::is_sensitive_file( $item->rel_path ) ) {
				$remote = $this->analyse_remote( $item, $file, $read );
				if ( null !== $remote ) {
					return $remote;
				}
			}
			// Remote not allowed or not possible for this file: local fallback,
			// whatever the ordinary code/non-code toggles say.
			return $this->analyse_local( $file, $read );
		}

		if ( ! $this->file_policy->signature_scan_enabled_for( $item->rel_path ) ) {
			return array(
				'kind' => 'out_of_scope',
				'code' => ScanPathPolicy::DETAIL_NOT_SCANNABLE,
			);
		}
		return $this->analyse_local( $file, $read );
	}

	/**
	 * Local signature verdict on the bytes (or stream) already read.
	 *
	 * Whether there is an engine at all is decided by the **merged pool** — the
	 * platform catalogue plus the operator's own `ScanAdvanced` patterns — which is
	 * the predicate FileContentMalwareCheck scans on. Asking the catalogue's
	 * availability beside it made this stricter than the full scan over one
	 * question: with user-defined signatures and no cached catalogue (a fresh
	 * install before its first scan), the scan matched and the worker refused.
	 *
	 * @param array<string,mixed>                                                        $file
	 * @param array{bytes:?string,md5:string,sha256:string,stream_match:?array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string},matched:bool,timed_out:bool} $read
	 * @return array{kind:string,finding?:\Durabl\Plugin\Scanner\Checks\CheckFinding,engine?:string,code?:string,cache?:array{score:float,summary:string,analyzed_at:string}}
	 */
	private function analyse_local( array $file, array $read ): array {
		$pool = $this->pool();
		if ( empty( $pool ) ) {
			return array(
				'kind' => 'retry',
				'code' => self::SIGNATURES_UNAVAILABLE,
			);
		}
		if ( null !== $read['bytes'] ) {
			$scan = $this->scanner->scan_bytes( $read['bytes'], $pool, $this->deadline, (string) ( $file['abs_path'] ?? '' ) );
			if ( ! $scan['complete'] ) {
				// Out of tick budget before the last window: no verdict either way.
				return array(
					'kind' => 'retry',
					'code' => 'scan_deadline',
				);
			}
			$match = $scan['match'];
		} else {
			// The stream path already matched under the same deadline while reading.
			$match = $read['stream_match'];
		}
		if ( null === $match ) {
			return array( 'kind' => 'clean' );
		}
		return array(
			'kind'    => 'malicious',
			'finding' => $this->factory->from_signature_match( $file, $match ),
			'engine'  => ScanIncrementalFinding::ENGINE_SIGNATURE,
		);
	}

	/**
	 * Remote verdict for a modified file within the upload limit. Null means
	 * "remote cannot decide this file" — the caller falls back to local.
	 *
	 * @param array<string,mixed>                                           $file
	 * @param array{bytes:?string,md5:string,sha256:string,stream_match:?array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string},matched:bool,timed_out:bool} $read
	 * @return array{kind:string,finding?:\Durabl\Plugin\Scanner\Checks\CheckFinding,engine?:string,code?:string,cache?:array{score:float,summary:string,analyzed_at:string}}|null
	 */
	private function analyse_remote( ScanPathQueueItem $item, array $file, array $read ): ?array {
		$sha256 = $read['sha256'];
		$cached = $this->cache->find_batch( array( md5( $item->rel_path ) ) )[ md5( $item->rel_path ) ] ?? null;
		if ( null !== $cached && $cached->file_sha256 === $sha256 ) {
			return $this->remote_verdict( $file, (float) $cached->score, (string) $cached->summary, (string) $cached->analyzed_at );
		}

		try {
			$results = $this->analysis->results( array( $sha256 ) );
		} catch ( ApiException $e ) {
			if ( $this->analysis->is_transient( $e ) ) {
				return $this->remote_retry( $e );
			}
			$this->log_remote_fallback( 'results_rejected', $e->status );
			return null;
		}

		$status = (string) ( $results[ $sha256 ]['status'] ?? ScannerConnection::STATUS_NOT_FOUND );
		if ( ScannerConnection::STATUS_READY === $status ) {
			$score   = (float) ( $results[ $sha256 ]['score'] ?? 0 );
			$summary = (string) ( $results[ $sha256 ]['summary'] ?? '' );
			return $this->remote_verdict( $file, $score, $summary, (string) ( $results[ $sha256 ]['analyzed_at'] ?? '' ), true );
		}
		if ( ScannerConnection::STATUS_PENDING === $status ) {
			return array( 'kind' => 'awaiting' );
		}
		if ( ScannerConnection::STATUS_FAILED === $status ) {
			$this->log_remote_fallback( 'analysis_failed' );
			return null;
		}

		if ( $this->submits >= self::MAX_SUBMITS_PER_TICK ) {
			$this->submit_capped = true;
			return array( 'kind' => 'release' );
		}
		++$this->submits;
		$submitted = $this->analysis->submit( array( $sha256 => (string) $read['bytes'] ) );
		if ( in_array( $sha256, $submitted['accepted'], true ) ) {
			return array( 'kind' => 'awaiting' );
		}
		if ( $submitted['transient_error'] ) {
			return array(
				'kind' => 'retry',
				'code' => 'remote_transient',
			);
		}
		$this->log_remote_fallback( 'submit_rejected' );
		return null;
	}

	/**
	 * Remote cannot decide this file (a permanent refusal or a failed analysis);
	 * the caller falls back to local signatures on the same bytes. Reason and
	 * status only — never the path or a response body.
	 */
	private function log_remote_fallback( string $reason, ?int $status = null ): void {
		Logger::log_warning(
			'Incremental scan: remote analysis could not decide a file; it is analysed locally.',
			array_filter(
				array(
					'reason' => $reason,
					'status' => $status,
				),
				static function ( $value ): bool {
					return null !== $value;
				}
			)
		);
	}

	/**
	 * A remote score as an outcome: clean for 0, malicious otherwise. A fresh
	 * server answer ($cache) is stored in the verdict cache by apply(), once the
	 * claim is confirmed.
	 *
	 * @param array<string,mixed> $file
	 * @return array{kind:string,finding?:\Durabl\Plugin\Scanner\Checks\CheckFinding,engine?:string,code?:string,cache?:array{score:float,summary:string,analyzed_at:string}}
	 */
	private function remote_verdict( array $file, float $score, string $summary, string $analyzed_at, bool $cache = false ): array {
		$finding = $this->factory->from_remote_score( $file, $score, $summary, $analyzed_at );
		$outcome = null === $finding
			? array( 'kind' => 'clean' )
			: array(
				'kind'    => 'malicious',
				'finding' => $finding,
				'engine'  => ScanIncrementalFinding::ENGINE_REMOTE,
			);
		if ( $cache ) {
			$outcome['cache'] = array(
				'score'       => $score,
				'summary'     => $summary,
				'analyzed_at' => $analyzed_at,
			);
		}
		return $outcome;
	}

	/**
	 * A transient remote failure: retry later.
	 *
	 * @return array{kind:string,code:string}
	 */
	private function remote_retry( ApiException $e ): array {
		Logger::log_warning( 'Incremental scan: remote analysis temporarily unavailable.', array( 'status' => $e->status ) );
		return array(
			'kind' => 'retry',
			'code' => 'remote_transient',
		);
	}

	/**
	 * Applies an outcome to the finding and the queue row.
	 *
	 * The stale-version rule: a malicious verdict on the version read is always
	 * recorded; a clean/known verdict resolves only when the file did not change
	 * during the read *and* the row is still not dirty — which is exactly when
	 * clean completion deletes it, so the resolution follows that deletion.
	 *
	 * @param array<string,mixed> $outcome
	 */
	private function apply( ScanPathQueueItem $item, array $outcome, string $md5, bool $stale, string $sha256 ): void {
		$token = (string) $item->claim_token;
		switch ( $outcome['kind'] ) {
			case 'retry':
				$this->retry( $item, (string) $outcome['code'] );
				return;
			case 'release':
				$this->queue->release_unstarted( $item->id, $token, $this->now() );
				return;
			case 'out_of_scope':
				$this->out_of_scope( $item, (string) $outcome['code'] );
				return;
			case 'awaiting':
				$now = $this->now();
				if ( $this->queue->to_awaiting( $item->id, $token, $sha256, $now, $now + MalwareAnalysisService::POLL_DELAYS_SECONDS[0], $md5 ) ) {
					$this->count( 'awaiting' );
				}
				return;
		}

		if ( ! $this->queue->refresh_lease( $item->id, $token, $this->now(), self::LEASE_SECONDS ) ) {
			$this->count( 'lost' );
			return;
		}
		if ( isset( $outcome['cache'] ) ) {
			$this->cache->upsert( md5( $item->rel_path ), $sha256, (float) $outcome['cache']['score'], (string) $outcome['cache']['summary'], (string) $outcome['cache']['analyzed_at'] );
		}

		if ( 'malicious' === $outcome['kind'] ) {
			$is_news = $this->findings->is_reportable_detection( $outcome['finding'], $sha256 );
			if ( ! $this->findings->record_malicious( $outcome['finding'], $item->rel_path, (string) $outcome['engine'], $sha256, $this->now() ) ) {
				$this->retry( $item, 'db_error' );
				return;
			}
			$this->close( $item, 'malicious' );
			if ( $is_news ) {
				$this->report( $outcome['finding']->severity );
			}
			return;
		}

		// clean or known
		$this->findings->mark_monitored( $item->rel_path, $this->now() );
		$result = $this->close( $item, (string) $outcome['kind'] );
		if ( 'deleted' === $result && ! $stale ) {
			$resolved = 'known' === $outcome['kind']
				? $this->findings->resolve_known( $item->rel_path, $this->now() )
				: $this->findings->resolve_clean( $item->rel_path, $this->now() );
			if ( ! $resolved ) {
				// The row is gone; queue the path again so the verdict is retried.
				Logger::log_warning( 'Incremental scan: a clean verdict could not be recorded; the path is queued again.' );
				$this->queue->enqueue( array( $item->rel_path ), ScanPathQueueItem::SOURCE_RECONCILE, $this->now() );
			}
		}
	}

	/**
	 * Reports a malicious file monitoring just detected, by the scan report's own settings
	 * (on/off, minimum severity, immediately or in the digest). Best-effort: the finding is
	 * recorded and the path closed, and a failure here must never retry or fail the row.
	 */
	private function report( string $severity ): void {
		if ( null === $this->notifier ) {
			return;
		}

		try {
			$this->notifier->on_out_of_scan_finding( 0, $severity );
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Incremental scan: reporting a detected file failed.',
				array( 'exception' => get_class( $e ) )
			);
		}
	}

	// ─── awaiting items ──────────────────────────────────────────────────────

	/** Polls awaiting rows whose next poll is due. */
	private function poll( int $now ): void {
		$items = $this->queue->claim_polls( self::POLL_BATCH, $now, self::LEASE_SECONDS );
		if ( empty( $items ) ) {
			return;
		}

		try {
			$results = $this->analysis->results(
				array_map(
					static function ( ScanPathQueueItem $i ): string {
						return (string) $i->analysis_sha256;
					},
					$items
				)
			);
		} catch ( ApiException $e ) {
			$transient = $this->analysis->is_transient( $e );
			foreach ( $items as $item ) {
				if ( $transient ) {
					$this->queue->poll_backoff( $item->id, (string) $item->claim_token, $now + $this->analysis->poll_delay( $item->attempts + 1 ) );
				} else {
					$this->retry( $item, 'other' );
				}
			}
			return;
		}

		foreach ( $items as $item ) {
			$sha256    = (string) $item->analysis_sha256;
			$submitted = null !== $item->submitted_at ? (int) strtotime( $item->submitted_at . ' UTC' ) : $now;
			$status    = (string) ( $results[ $sha256 ]['status'] ?? ScannerConnection::STATUS_PENDING );

			try {
				if ( ScannerConnection::STATUS_READY === $status ) {
					$this->apply_polled( $item, (float) ( $results[ $sha256 ]['score'] ?? 0 ), (string) ( $results[ $sha256 ]['summary'] ?? '' ), (string) ( $results[ $sha256 ]['analyzed_at'] ?? '' ) );
				} elseif ( $this->analysis->deadline_exceeded( $submitted, $now ) ) {
					$this->retry( $item, 'remote_deadline' );
				} elseif ( ScannerConnection::STATUS_PENDING === $status ) {
					$this->queue->poll_backoff( $item->id, (string) $item->claim_token, $now + $this->analysis->poll_delay( $item->attempts + 1 ) );
				} else {
					// failed / not_found after submission: re-read and decide again (local fallback on failure).
					$this->retry( $item, 'other' );
				}
			} catch ( \Throwable $e ) {
				// One bad item must not strand the rest of the batch as claimed.
				Logger::log_warning(
					'Incremental scan: applying a remote verdict failed; the path stays queued.',
					array( 'exception' => get_class( $e ) )
				);
				$this->retry( $item, 'other' );
			}
		}
	}

	/** A remote verdict for the version that was submitted (analysis_sha256). */
	private function apply_polled( ScanPathQueueItem $item, float $score, string $summary, string $analyzed_at ): void {
		$logical = $this->policy->validate_logical( $item->rel_path );
		if ( ! $logical['ok'] ) {
			$this->out_of_scope( $item, '' !== $logical['detail'] ? $logical['detail'] : 'out_of_scope' );
			return;
		}
		$sha256  = (string) $item->analysis_sha256;
		$file    = array(
			'rel_path'    => $item->rel_path,
			'abs_path'    => $logical['logical_abs'],
			'file_status' => ScanFileEntry::STATUS_MODIFIED,
			'component'   => $this->classifier->resolve_component( $logical['logical_abs'] ),
		);
		$outcome = $this->remote_verdict( $file, $score, $summary, $analyzed_at, true );

		// A malicious verdict is for the bytes that were submitted. If the file is no longer
		// those bytes — repaired, replaced or deleted since, from a finding's own action
		// included — recording it would list a file the site has already dealt with. The path
		// is judged again as it is now instead.
		if ( 'malicious' === $outcome['kind'] && ! $this->submitted_bytes_current( $item, $logical['logical_abs'], $sha256 ) ) {
			if ( ! $this->queue->enqueue( array( $item->rel_path ), ScanPathQueueItem::SOURCE_DELTA, $this->now() ) ) {
				$this->retry( $item, 'db_error' );
				return;
			}
			$this->close( $item, 'stale_verdict' );
			return;
		}

		// A dirty row (changed since the submission) is stale: completion requeues it.
		$this->apply( $item, $outcome, (string) $item->analysis_md5, $item->dirty, $sha256 );
	}

	/**
	 * Whether the file still holds the bytes a remote verdict was asked for: present, not
	 * flagged changed since the submission, and with the same SHA-256.
	 */
	private function submitted_bytes_current( ScanPathQueueItem $item, string $logical_abs, string $sha256 ): bool {
		if ( $item->dirty ) {
			return false;
		}

		$real = $this->policy->resolve_existing( $logical_abs );
		if ( null === $real ) {
			return false;
		}
		clearstatcache( true, $real );

		return hash_file( 'sha256', $real ) === $sha256;
	}

	// ─── reading ─────────────────────────────────────────────────────────────

	/**
	 * Reads a small file whole; null unless exactly `$size` bytes were read. The
	 * matching happens later, in analyse_local(), which owns the deadline here.
	 *
	 * @return array{bytes:string,md5:string,sha256:string,stream_match:null,matched:bool,timed_out:bool}|null
	 */
	private function read_whole( string $real, int $size ): ?array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- The worker reads local file bytes; a failed read is retried.
		$bytes = @file_get_contents( $real );
		if ( false === $bytes || strlen( $bytes ) !== $size ) {
			return null;
		}
		return array(
			'bytes'        => $bytes,
			'md5'          => md5( $bytes ),
			'sha256'       => hash( 'sha256', $bytes ),
			'stream_match' => null,
			'matched'      => false,
			'timed_out'    => false,
		);
	}

	/**
	 * One sequential pass: MD5 of the whole file and the local match on the
	 * same chunks, under this tick's deadline. Too large for remote analysis by
	 * construction. Null is a failed read; `timed_out` is a pass the budget cut
	 * short — no verdict either way, but a different answer from the caller.
	 *
	 * @return array{bytes:null,md5:string,sha256:string,stream_match:?array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string},matched:bool,timed_out:bool}|null
	 */
	private function read_stream( string $real, int $size, string $logical_abs ): ?array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Streaming read of a local file; a failed open is retried.
		$handle = @fopen( $real, 'rb' );
		if ( false === $handle ) {
			return null;
		}
		try {
			$scan = $this->scanner->scan_stream( $handle, $this->pool(), $size, $this->deadline, $logical_abs );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs the fopen above.
			fclose( $handle );
		}
		if ( ! $scan['complete'] ) {
			return empty( $scan['timed_out'] ) ? null : array(
				'bytes'        => null,
				'md5'          => '',
				'sha256'       => '',
				'stream_match' => null,
				'matched'      => false,
				'timed_out'    => true,
			);
		}
		return array(
			'bytes'        => null,
			'md5'          => $scan['md5'],
			'sha256'       => $scan['sha256'],
			'stream_match' => $scan['match'],
			'matched'      => null !== $scan['match'],
			'timed_out'    => false,
		);
	}

	// ─── queue outcomes ──────────────────────────────────────────────────────

	/**
	 * Confirmed terminal outcome.
	 *
	 * @return string The completion result (`deleted`, `requeued`, `lost`).
	 */
	private function close( ScanPathQueueItem $item, string $outcome ): string {
		$result = $this->queue->complete( $item->id, (string) $item->claim_token, $this->now() );
		$this->count( $outcome );
		if ( 'lost' === $result ) {
			Logger::log_warning( 'Incremental scan: a queue claim was lost before completion.' );
		}
		return $result;
	}

	/** The path is outside the monitoring scope: queue item done, finding kept active. */
	private function out_of_scope( ScanPathQueueItem $item, string $detail ): void {
		$this->findings->mark_unmonitored( $item->rel_path, $this->now() );
		Logger::log_info( 'Incremental scan: path outside the monitoring scope.', array( 'reason' => $detail ) );
		$this->close( $item, 'out_of_scope' );
	}

	private function retry( ScanPathQueueItem $item, string $code ): void {
		$delays = self::RETRY_DELAYS_SECONDS;
		// The column is unsigned, so the lower bound only states what the row already holds.
		$delay = $delays[ max( 0, min( $item->retry_count, count( $delays ) - 1 ) ) ];
		$this->queue->retry( $item->id, (string) $item->claim_token, $code, $this->now() + $delay, $this->now() );
		$this->count( 'retried' );
	}

	// ─── helpers ─────────────────────────────────────────────────────────────

	private function any_engine_enabled(): bool {
		return $this->file_policy->code_scan_enabled() || $this->file_policy->non_code_scan_enabled() || $this->file_policy->remote_analysis_enabled();
	}

	/**
	 * The signature pool — from the cache alone when remote is not allowed.
	 *
	 * @return array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}>
	 */
	private function pool(): array {
		if ( null === $this->pool ) {
			$this->pool = $this->scanner->signatures( $this->remote );
		}
		return $this->pool;
	}

	private function file_status( string $classification ): string {
		switch ( $classification ) {
			case OfficialChecksumLookup::MODIFIED:
				return ScanFileEntry::STATUS_MODIFIED;
			case OfficialChecksumLookup::ADDED:
				return ScanFileEntry::STATUS_ADDED;
			case OfficialChecksumLookup::VENDOR:
				return ScanFileEntry::STATUS_VENDOR;
			default:
				return ScanFileEntry::STATUS_UNCHECKED;
		}
	}

	private function count( string $key, int $by = 1 ): void {
		$this->stats[ $key ] = ( $this->stats[ $key ] ?? 0 ) + $by;
	}

	protected function now(): int {
		return time();
	}
}
