<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\ScannerConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Repository\MalwareAnalysisCacheRepository;
use Durabl\Plugin\Repository\ScanFileEntriesRepository;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\MalwareAnalysisService;
use Durabl\Plugin\Scanner\MalwareFileScanPolicy;
use Durabl\Plugin\Scanner\MalwareFindingFactory;
use Durabl\Plugin\Scanner\RemoteAnalysisPreview;
use Durabl\Plugin\Scanner\ScanLockGuard;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Moves the retained scan's AI file analysis between its two forms when the
 * Deep File Inspection ({@see \Durabl\Plugin\Access\FeaturesState::FILE_INSPECTION})
 * is gained or lost (TM-2962), without a new scan and without a new analysis.
 *
 * - **Gained** ({@see self::upgrade()}): the preview's summary finding is
 *   replaced by one finding per file. The files are the ones the preview sent
 *   ({@see RemoteAnalysisPreview::state()}) — the preview was told only how many
 *   were flagged, never which — and their verdicts are asked from the panel by
 *   hash, which answers from the verdict it already holds, now with the
 *   explanation.
 * - **Lost** ({@see self::collapse()}): the per-file AI findings of the retained
 *   run are replaced by one summary finding with their counts, and the files are
 *   remembered for the next upgrade.
 * - **Settled** ({@see self::settle()}): a preview whose totals the panel had not
 *   sent when its run ended ({@see RemoteAnalysisPreview::state()} `awaiting`)
 *   reads them again later in its window and replaces the summary that checked
 *   nothing.
 *
 * Each runs from a single cron event — the first two booked by the feature
 * hooks, never inside the heartbeat that announces the change, the third by the
 * run that ended without totals — and each waits while a scan runs: the run in
 * progress reports its own results when it closes.
 */
class RemoteAnalysisTierService {

	/** Single event replacing the preview summary by per-file findings. */
	public const UPGRADE_HOOK = DURABL_PREFIX . 'remote_analysis_upgrade';

	/** Single event replacing per-file AI findings by the preview summary. */
	public const COLLAPSE_HOOK = DURABL_PREFIX . 'remote_analysis_collapse';

	/** Single event reading the totals a preview run ended without. */
	public const SETTLE_HOOK = DURABL_PREFIX . 'remote_analysis_settle';

	/**
	 * When the awaited totals are read: the first entry after the run that ended
	 * without them, entry N after the Nth read that brought none; the last entry
	 * repeats.
	 */
	public const SETTLE_DELAYS_SECONDS = array( 300, 900, 3600, 21600 );

	/**
	 * How early a settle event may fire and still read: WP-Cron runs an event
	 * on the first request after its time, and a second blog's event may be
	 * booked a few seconds off the shared due time.
	 */
	private const SETTLE_TOLERANCE_SECONDS = 30;

	/** Network lock serialising the transitions. */
	private const LOCK = 'scan_remote_tier';

	/** How long a transition waits for a running scan, or after a failed panel call. */
	private const RETRY_DELAY_SECONDS = 300;

	/** @var ScanRunsRepository */
	private $runs;
	/** @var ScanIssuesRepository */
	private $issues;
	/** @var ScanFileEntriesRepository */
	private $files;
	/** @var MalwareAnalysisCacheRepository */
	private $cache;
	/** @var ScannerConnection */
	private $connection;
	/** @var ScanIgnoreRuleService */
	private $ignore_rules;
	/** @var ScanRunRecount */
	private $recount;
	/** @var ScanLockGuard */
	private $lock;
	/** @var MalwareFileScanPolicy */
	private $policy;
	/** @var MalwareFindingFactory */
	private $factory;

	public function __construct(
		ScanRunsRepository $runs,
		ScanIssuesRepository $issues,
		ScanFileEntriesRepository $files,
		MalwareAnalysisCacheRepository $cache,
		ScannerConnection $connection,
		ScanIgnoreRuleService $ignore_rules,
		ScanRunRecount $recount,
		ScanLockGuard $lock,
		?MalwareFileScanPolicy $policy = null,
		?MalwareFindingFactory $factory = null
	) {
		$this->runs         = $runs;
		$this->issues       = $issues;
		$this->files        = $files;
		$this->cache        = $cache;
		$this->connection   = $connection;
		$this->ignore_rules = $ignore_rules;
		$this->recount      = $recount;
		$this->lock         = $lock;
		$this->policy       = $policy ?? new MalwareFileScanPolicy();
		$this->factory      = $factory ?? new MalwareFindingFactory();
	}

	/**
	 * Books one transition event. An upgrade or a collapse replaces a booked one
	 * of the other direction: only the latest change of the subscription
	 * matters. The settle event is independent of both: booked again here only
	 * on this blog, while the network's due time stays where the last read put
	 * it ({@see self::book_settle()}).
	 */
	public static function book( string $hook, int $delay = 0 ): void {
		if ( self::SETTLE_HOOK === $hook ) {
			self::book_settle_event( time() + max( 0, $delay ) );
			return;
		}
		wp_clear_scheduled_hook( self::UPGRADE_HOOK === $hook ? self::COLLAPSE_HOOK : self::UPGRADE_HOOK );
		if ( false === wp_next_scheduled( $hook ) ) {
			wp_schedule_single_event( time() + max( 0, $delay ), $hook );
		}
	}

	/**
	 * Books the settle event in $delay seconds, or moves a booked one forward to
	 * then; a booking that is sooner already stays. The network record's due
	 * time moves forward with it, so a blog whose event fires first reads.
	 */
	public static function book_settle( int $delay ): void {
		$at    = time() + max( 0, $delay );
		$state = RemoteAnalysisPreview::state();
		if ( $state['awaiting'] && ( 0 === $state['settle_at'] || $at < $state['settle_at'] ) ) {
			RemoteAnalysisPreview::settle_at( $at );
		}
		self::book_settle_event( $at );
	}

	/**
	 * Books the first read of the totals a preview run ended without: on the
	 * backoff's first delay, and no earlier than the panel's own deferral
	 * (`retry_at`, from a 429 the run got). With no time left in the window the
	 * wait ends instead.
	 *
	 * @param int|null $now The run's clock; the current time when null.
	 * @return bool Whether a read was booked.
	 */
	public static function book_first_settle( ?int $now = null ): bool {
		$state = RemoteAnalysisPreview::state();
		$at    = max( ( null === $now ? time() : $now ) + self::SETTLE_DELAYS_SECONDS[0], $state['retry_at'] );
		if ( $at >= RemoteAnalysisPreview::settle_until( $state ) ) {
			Logger::log_info( 'Remote malware: no time is left in the preview window to read its totals; the summary stays.' );
			RemoteAnalysisPreview::await_summary( false );
			return false;
		}
		RemoteAnalysisPreview::await_summary( true );
		RemoteAnalysisPreview::settle_at( $at );
		self::book_settle_event( $at );
		return true;
	}

	/** Books this blog's settle event at $at, unless one is booked sooner. */
	private static function book_settle_event( int $at ): void {
		$booked = wp_next_scheduled( self::SETTLE_HOOK );
		if ( false !== $booked && (int) $booked <= $at ) {
			return;
		}
		if ( false !== $booked ) {
			wp_clear_scheduled_hook( self::SETTLE_HOOK );
		}
		wp_schedule_single_event( $at, self::SETTLE_HOOK );
	}

	/** Replaces the retained run's preview summary by per-file findings. */
	public function upgrade(): void {
		if ( ! $this->policy->full_analysis_available() ) {
			return;
		}
		$this->exclusively(
			self::UPGRADE_HOOK,
			function (): void {
				$this->run_upgrade();
			}
		);
	}

	/** Replaces the retained run's per-file AI findings by the preview summary. */
	public function collapse(): void {
		if ( MalwareFileScanPolicy::full_analysis_entitled() ) {
			return;
		}
		$this->exclusively(
			self::COLLAPSE_HOOK,
			function (): void {
				$this->run_collapse();
			}
		);
	}

	/**
	 * Reads the totals the retained preview ended without and replaces its
	 * summary with them, while the preview's window still runs.
	 */
	public function settle(): void {
		if ( $this->settle_ends( RemoteAnalysisPreview::state() ) ) {
			return;
		}
		$this->exclusively(
			self::SETTLE_HOOK,
			function (): void {
				$this->run_settle();
			}
		);
	}

	/**
	 * Runs one transition alone: not while a scan runs (the run in progress
	 * reports its own results), and never beside another transition, which
	 * a second blog's cron or a quick change of the subscription could start. A
	 * transition that has to wait is booked again.
	 *
	 * @param callable(): void $body The transition.
	 */
	private function exclusively( string $hook, callable $body ): void {
		if ( $this->lock->is_in_progress() ) {
			self::book( $hook, self::RETRY_DELAY_SECONDS );
			return;
		}

		$ran = NamedLock::with_network(
			self::LOCK,
			0,
			static function () use ( $body ): bool {
				$body();
				return true;
			}
		);
		if ( null !== $ran ) {
			return;
		}
		if ( NamedLock::held_network( self::LOCK ) ) {
			self::book( $hook, self::RETRY_DELAY_SECONDS );
			return;
		}
		// A server without advisory locks runs it unserialised rather than never.
		$body();
	}

	/** The body of upgrade(), under the transition lock. */
	private function run_upgrade(): void {
		$run = $this->runs->latest_closed();
		if ( null === $run ) {
			return;
		}
		// The run's preview is its record, not its summary row, which an ignore
		// keeps out of the run; the run's own per-file AI findings mean it is
		// upgraded already.
		$summaries = $this->issues->find_open_by_types( $run->id, array( CheckFinding::TYPE_REMOTE_ANALYSIS_PREVIEW ) );
		$state     = RemoteAnalysisPreview::state();
		if ( empty( $summaries ) && ( $state['run_id'] !== $run->id || ! empty( $this->per_file_findings( $run->id ) ) ) ) {
			return;
		}

		$flagged = $state['flagged'];
		$entries = $this->files->find_remote_candidates_by_abs_paths( $state['files'] );
		$hashes  = array();
		foreach ( $entries as $entry ) {
			$hashes[ $entry->sha256 ] = true;
		}

		try {
			$results = empty( $hashes ) ? array() : ( new MalwareAnalysisService( $this->connection ) )->results( array_keys( $hashes ) );
		} catch ( ApiException $e ) {
			Logger::log_warning(
				'Remote malware: reading the full results after a subscription started failed.',
				array( 'status' => $e->status )
			);
			self::book( self::UPGRADE_HOOK, self::RETRY_DELAY_SECONDS );
			return;
		}

		$findings = array();
		$resolved = array();
		$upserts  = array();
		$pending  = 0;
		foreach ( $entries as $entry ) {
			$result = $results[ $entry->sha256 ] ?? array();
			$status = (string) ( $result['status'] ?? '' );
			if ( ScannerConnection::STATUS_PENDING === $status ) {
				++$pending;
				continue;
			}
			if ( ScannerConnection::STATUS_READY !== $status ) {
				continue;
			}
			$score       = (float) ( $result['score'] ?? 0 );
			$summary     = (string) ( $result['summary'] ?? '' );
			$analyzed_at = (string) ( $result['analyzed_at'] ?? '' );

			$upserts[] = array(
				'rel_path_hash' => md5( $entry->rel_path ),
				'file_sha256'   => $entry->sha256,
				'score'         => $score,
				'summary'       => $summary,
				'analyzed_at'   => $analyzed_at,
			);
			$finding   = $this->factory->from_remote_score( $this->factory->context_from_entry( $entry ), $score, $summary, $analyzed_at );
			if ( null !== $finding ) {
				$findings[]                 = $finding;
				$resolved[ $entry->sha256 ] = true;
			}
		}

		$this->cache->upsert_batch( $upserts );

		// A verdict still being worked out is waited for. The summary goes only when
		// files replace it: a summary that counted findings must never turn into an
		// empty list that reads as a clean site. Files changed since the preview are
		// left to the next scan.
		if ( $pending > 0 ) {
			self::book( self::UPGRADE_HOOK, self::RETRY_DELAY_SECONDS );
			return;
		}
		if ( $flagged > 0 && empty( $findings ) ) {
			Logger::log_warning(
				'Remote malware: no flagged file of the preview could be resolved; the summary stays until the next scan.',
				array( 'reason' => sprintf( 'flagged:%d', $flagged ) )
			);
			return;
		}
		if ( count( $resolved ) < $flagged && count( $state['files'] ) >= RemoteAnalysisPreview::MAX_FILES ) {
			// The preview kept only the first MAX_FILES paths it sent, so the flagged
			// files missing here may be among those it dropped: the summary stays
			// rather than a list that hides them until the next scan.
			Logger::log_warning(
				'Remote malware: the preview sent more files than it recorded; the summary stays until the next scan.',
				array( 'reason' => sprintf( 'flagged:%d resolved:%d', $flagged, count( $resolved ) ) )
			);
			return;
		}
		if ( count( $resolved ) < $flagged ) {
			Logger::log_info(
				'Remote malware: some files of the preview changed since; the next scan analyses them.',
				array( 'reason' => sprintf( 'flagged:%d resolved:%d', $flagged, count( $resolved ) ) )
			);
		}

		if ( $this->replace( self::UPGRADE_HOOK, $run->id, $summaries, $findings ) ) {
			// Per-file findings replaced the summary the awaited totals were for.
			RemoteAnalysisPreview::await_summary( false );
		}
	}

	/**
	 * Whether a settle has nothing left to do, ending the wait when it cannot
	 * succeed: the record holds counts already (a write replaced the summary
	 * the totals were for), remote analysis is no longer permitted, Deep File
	 * Inspection is held (the upgrade replaces the summary instead), or the
	 * window is too close to its end for the panel to still count it.
	 *
	 * @param array{analyzed_at:int,checked:int,awaiting:bool} $state
	 */
	private function settle_ends( array $state ): bool {
		if ( ! $state['awaiting'] ) {
			return true;
		}
		if ( $state['checked'] > 0 || ! $this->policy->remote_analysis_permitted() || MalwareFileScanPolicy::full_analysis_entitled() ) {
			RemoteAnalysisPreview::await_summary( false );
			return true;
		}
		if ( time() >= RemoteAnalysisPreview::settle_until( $state ) ) {
			$this->end_wait( 'the preview totals did not arrive within the preview window' );
			return true;
		}
		return false;
	}

	/** Ends the wait for the preview totals; the summary that checked nothing stays. */
	private function end_wait( string $reason ): void {
		Logger::log_info( 'Remote malware: ' . $reason . '; the summary stays.' );
		RemoteAnalysisPreview::await_summary( false );
	}

	/** The body of settle(), under the transition lock. */
	private function run_settle(): void {
		// Read again under the lock: another blog's event may have settled it.
		$state = RemoteAnalysisPreview::state();
		if ( $this->settle_ends( $state ) ) {
			return;
		}
		// Every blog holds its own event; only one due at the shared time reads.
		// An early one books itself for that time, so the wait does not depend on
		// the cron of a blog that may get no traffic.
		if ( time() < $state['settle_at'] - self::SETTLE_TOLERANCE_SECONDS ) {
			self::book_settle_event( $state['settle_at'] );
			return;
		}

		// A free installation is answered over its whole window whatever the body
		// names; a panel that granted Deep File Inspection meanwhile reads it, and
		// refuses an empty list as a client error, which ends the wait.
		$hashes = array();
		foreach ( $this->files->find_remote_candidates_by_abs_paths( $state['files'] ) as $entry ) {
			$hashes[ $entry->sha256 ] = true;
		}

		$analysis = new MalwareAnalysisService( $this->connection );
		try {
			$summary = $analysis->preview_summary( array_map( 'strval', array_keys( $hashes ) ) );
		} catch ( ApiException $e ) {
			Logger::log_warning(
				'Remote malware: reading the preview totals again failed.',
				array( 'status' => $e->status )
			);
			if ( 429 === $e->status ) {
				// The run treats a 429 without Retry-After as the whole window; the
				// next preview window stays the run's business, not the settle's.
				$retry_after = (int) $e->retry_after;
				if ( $retry_after <= 0 ) {
					$this->end_wait( 'the panel refused the preview totals for the window' );
					return;
				}
				$this->settle_later( $state, $retry_after );
				return;
			}
			if ( ! $analysis->is_transient( $e ) ) {
				$this->end_wait( 'the panel refused the preview totals' );
				return;
			}
			$this->settle_later( $state, 0 );
			return;
		}

		if ( null === $summary ) {
			// Answered per hash: Deep File Inspection started, and the upgrade
			// replaces the summary with per-file findings.
			RemoteAnalysisPreview::await_summary( false );
			return;
		}
		if ( $summary['pending'] ) {
			$this->settle_later( $state, 0 );
			return;
		}
		if ( 0 === $summary['checked'] ) {
			// Nothing could be analysed: the summary that checked nothing is the answer.
			RemoteAnalysisPreview::await_summary( false );
			return;
		}

		$counts = array(
			'total'   => max( $state['total'], $summary['checked'] ),
			'checked' => $summary['checked'],
			'flagged' => $summary['flagged'],
		);

		// The summary is rewritten only in the run that holds the record, and only
		// one that checked nothing; an ignored one, or one an upgrade or a
		// collapse replaced, is not brought back.
		$run = $this->runs->latest_closed();
		if ( null !== $run && $run->id === $state['run_id'] ) {
			$open       = $this->issues->find_open_by_types( $run->id, array( CheckFinding::TYPE_REMOTE_ANALYSIS_PREVIEW ) );
			$unanswered = array_values(
				array_filter(
					$open,
					static function ( ScanIssue $issue ): bool {
						return 0 === (int) ( $issue->context['checked'] ?? 0 );
					}
				)
			);
			if ( count( $unanswered ) < count( $open ) ) {
				$this->end_wait( 'the run holds a summary that checked files already' );
				return;
			}
			if ( ! empty( $unanswered )
				&& ! $this->replace( self::SETTLE_HOOK, $run->id, $unanswered, array( $this->factory->preview_summary( $counts, $state['analyzed_at'] ) ) ) ) {
				return;
			}
		}

		RemoteAnalysisPreview::remember_settled( $state['run_id'], $counts, $state['files'] );
	}

	/**
	 * Books the next read of the awaited totals on the backoff, and no earlier
	 * than the panel's Retry-After; with no time left in the window the wait
	 * ends. The due time is recorded for the network, so every blog's event
	 * defers to it.
	 *
	 * @param array{analyzed_at:int} $state
	 * @param int                    $retry_after Seconds the panel asked to wait, 0 for none.
	 */
	private function settle_later( array $state, int $retry_after ): void {
		$attempts = RemoteAnalysisPreview::count_settle_attempt();
		$delays   = self::SETTLE_DELAYS_SECONDS;
		$now      = time();
		$until    = RemoteAnalysisPreview::settle_until( $state );
		$backoff  = $delays[ max( 0, min( $attempts, count( $delays ) - 1 ) ) ];
		$at       = max( min( $now + $backoff, $until - 1 ), $now + max( 0, $retry_after ) );
		if ( $at <= $now || $at >= $until ) {
			$this->end_wait( 'no time is left in the preview window to read its totals' );
			return;
		}
		RemoteAnalysisPreview::settle_at( $at );
		self::book_settle_event( $at );
	}

	/** The body of collapse(), under the transition lock. */
	private function run_collapse(): void {
		$run = $this->runs->latest_closed();
		if ( null === $run ) {
			return;
		}

		$per_file = $this->per_file_findings( $run->id );
		if ( empty( $per_file ) ) {
			return;
		}

		$files = array();
		foreach ( $per_file as $issue ) {
			$file = (string) ( $issue->context['real_file'] ?? '' );
			if ( '' !== $file ) {
				$files[] = $file;
			}
		}

		$state  = RemoteAnalysisPreview::state();
		$counts = array(
			'total'   => count( $per_file ),
			'checked' => count( $per_file ),
			'flagged' => count( $per_file ),
		);
		if ( $state['run_id'] === $run->id && $state['checked'] >= $counts['checked'] ) {
			$counts['total']   = $state['total'];
			$counts['checked'] = $state['checked'];
		}

		if ( $this->replace( self::COLLAPSE_HOOK, $run->id, $per_file, array( $this->factory->preview_summary( $counts ) ) ) ) {
			// The summary now counts the flagged files: no preview totals replace it.
			RemoteAnalysisPreview::remember_settled( $run->id, $counts, $files );
		}
	}

	/**
	 * The run's open per-file AI findings.
	 *
	 * @return ScanIssue[]
	 */
	private function per_file_findings( int $run_id ): array {
		return array_values(
			array_filter(
				$this->issues->find_open_by_types( $run_id, array( CheckFinding::TYPE_MALWARE ) ),
				static function ( ScanIssue $issue ): bool {
					return 'remote_analysis' === ( $issue->context['malware_type'] ?? null );
				}
			)
		);
	}

	/**
	 * Swaps one set of the run's open issues for new findings and recounts the
	 * run. The new findings go through the ignore rules first, as a scan's do.
	 * A scan that started meanwhile wins: nothing is written and the transition
	 * is booked again.
	 *
	 * @param ScanIssue[]    $old
	 * @param CheckFinding[] $findings
	 * @return bool Whether the swap was written.
	 */
	private function replace( string $hook, int $run_id, array $old, array $findings ): bool {
		if ( $this->lock->is_in_progress() ) {
			self::book( $hook, self::RETRY_DELAY_SECONDS );
			return false;
		}

		$rows   = array();
		$counts = array(
			CheckFinding::SEVERITY_CRITICAL => 0,
			CheckFinding::SEVERITY_HIGH     => 0,
			CheckFinding::SEVERITY_MEDIUM   => 0,
			CheckFinding::SEVERITY_LOW      => 0,
		);
		foreach ( $this->ignore_rules->filter_already_ignored( $findings ) as $finding ) {
			++$counts[ $finding->severity ];
			$rows[] = array(
				'scan_run_id'   => $run_id,
				'type'          => $finding->type,
				'severity'      => $finding->severity,
				'short_message' => $finding->title,
				'long_message'  => $finding->description,
				'context'       => $finding->with_file_md5()->data,
				'rel_path_hash' => isset( $finding->data['file'] ) ? md5( (string) $finding->data['file'] ) : '',
			);
		}

		if ( ! empty( $rows ) ) {
			$this->issues->insert_batch( $rows );
		}
		$this->issues->delete_by_ids(
			array_map(
				static function ( ScanIssue $issue ): int {
					return $issue->id;
				},
				$old
			)
		);

		// `malware` is shared with the local signature check, so the remote check's
		// totals are the rows written here rather than a count by type.
		$this->recount->recount_counts( $run_id, ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS, $counts );
		return true;
	}
}
