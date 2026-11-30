<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Repository\ScanLogsRepository;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Reputation\ProviderCatalogue;
use Durabl\Plugin\Scanner\Reputation\ReputationStore;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Browsing scan runs, issues, and activity logs, plus deleting an issue
 * outright, and reading the persistent reputation-card snapshots. Pure
 * read/pagination shaping over the scan repositories + reputation store — no
 * lifecycle or ignore-rule logic. Scan Results ({@see get_results()}) also lists
 * the background-monitoring findings beside a run's issues: merged on output only,
 * each source keeps its own model and table.
 */
class ScanResultsService {

	/** @var ScanRunsRepository */
	private $runs;
	/** @var ScanIssuesRepository */
	private $issues;
	/** @var ScanLogsRepository */
	private $logs;
	/** @var ProviderCatalogue */
	private $providers;
	/** @var IncrementalFindingsService|null */
	private $incremental;
	/** @var ScanRunRecount|null */
	private $recount;

	public function __construct(
		ScanRunsRepository $runs,
		ScanIssuesRepository $issues,
		ScanLogsRepository $logs,
		ProviderCatalogue $providers,
		?IncrementalFindingsService $incremental = null,
		?ScanRunRecount $recount = null
	) {
		$this->recount     = $recount;
		$this->runs        = $runs;
		$this->issues      = $issues;
		$this->logs        = $logs;
		$this->providers   = $providers;
		$this->incremental = $incremental;
	}

	/**
	 * Return a scan run by its ID.
	 *
	 * @return ScanRun|\WP_Error
	 */
	public function get_run( int $id ) {
		$run = $this->runs->find( $id );
		return null !== $run ? $run : ApiError::not_found( 'not_found', __( 'The requested security scan run could not be found', 'durabl' ) );
	}

	/**
	 * One page of scan runs.
	 *
	 * @param array<string,mixed> $filters
	 * @return array<string,mixed>
	 */
	public function list_runs( array $filters, int $page, int $per_page ): array {
		$result = $this->runs->find_all( $filters, $page, $per_page );
		return array(
			'data'     => $result['data'],
			'total'    => $result['total'],
			'pages'    => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * A page of a run's issues; with `$with_counts`, also the run's counts per area
	 * under `counts_by_component`.
	 *
	 * @param array<string,mixed> $filters
	 * @return array<string,mixed>
	 */
	public function get_issues( int $run_id, array $filters, int $page, int $per_page, bool $with_counts = false ): array {
		$result = $this->issues->find_by_run( $run_id, $filters, $page, $per_page );
		$answer = array(
			'data'     => $result['data'],
			'total'    => $result['total'],
			'pages'    => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
		);
		if ( $with_counts ) {
			$answer['counts_by_component'] = $this->issues->count_by_component( $run_id, $filters['status'] ?? null );
		}

		return $answer;
	}

	/**
	 * A page of Scan Results: a run's issues and the visible background-monitoring
	 * findings in one list. Order is severity first and, within a severity, the
	 * monitoring findings (detected since the scan) before the run's issues, so the
	 * page is cut from segments — monitoring and scan per severity — and each scan
	 * segment is read with its own offset. Monitoring findings are open by nature,
	 * so they join only a list of `new` issues (or of every status). Without a run
	 * the list is the monitoring findings alone. With `$with_counts`, the per-area
	 * counts of both sources are summed under `counts_by_component`. `truncated` is set when the
	 * monitoring findings exceeded the read limit. A failed read of
	 * the monitoring findings is logged and leaves the run's issues listed.
	 *
	 * @param array<string,mixed> $filters severity / status / component
	 * @return array<string,mixed>
	 */
	public function get_results( ?int $run_id, array $filters, int $page, int $per_page, bool $with_counts = false ): array {
		$severity  = isset( $filters['severity'] ) ? (string) $filters['severity'] : null;
		$component = isset( $filters['component'] ) ? (string) $filters['component'] : null;
		$status    = isset( $filters['status'] ) ? (string) $filters['status'] : null;
		$per_page  = max( 1, $per_page );
		$page      = max( 1, $page );

		$monitoring = null;
		if ( null !== $this->incremental && ( null === $status || ScanIssue::STATUS_NEW === $status ) ) {
			try {
				$monitoring = $this->incremental->results( $run_id, $severity, $component );
			} catch ( \Throwable $e ) {
				Logger::log_warning( 'Scan Results: background findings read failed.', array( 'exception' => get_class( $e ) ) );
			}
		}

		$by_severity = array();
		foreach ( null !== $monitoring ? $monitoring['items'] : array() as $finding ) {
			$by_severity[ $finding->severity ][] = $finding;
		}
		$scan_counts = null !== $run_id ? $this->issues->count_by_severity_where( $run_id, $filters ) : array();

		$segments = array();
		foreach ( ScanIssue::SEVERITIES as $level ) {
			if ( null !== $severity && $severity !== $level ) {
				continue;
			}
			$segments[] = array( 'monitoring', $level, count( $by_severity[ $level ] ?? array() ) );
			$segments[] = array( 'scan', $level, $scan_counts[ $level ] ?? 0 );
		}

		$total  = 0;
		$data   = array();
		$offset = ( $page - 1 ) * $per_page;
		foreach ( $segments as list( $source, $level, $size ) ) {
			$total += $size;
			$room   = $per_page - count( $data );
			if ( $room <= 0 || $offset >= $size ) {
				$offset = max( 0, $offset - $size );
				continue;
			}
			$take = min( $size - $offset, $room );
			if ( 'monitoring' === $source ) {
				$shown = array_slice( $by_severity[ $level ], $offset, $take );
				// Only a read through the service fills a monitoring segment.
				if ( null !== $this->incremental ) {
					$this->incremental->with_messages( $shown );
				}
				foreach ( $shown as $finding ) {
					$data[] = $finding->to_result_row();
				}
			} else {
				$slice = $this->issues->find_slice_by_run( (int) $run_id, array( 'severity' => $level ) + $filters, $offset, $take );
				$data  = array_merge( $data, $slice );
			}
			$offset = 0;
		}

		$answer = array(
			'data'     => $data,
			'total'    => $total,
			'pages'    => (int) ceil( $total / $per_page ),
			'page'     => $page,
			'per_page' => $per_page,
		);
		if ( null !== $monitoring && ! empty( $monitoring['truncated'] ) ) {
			$answer['truncated'] = true;
		}
		if ( $with_counts ) {
			$counts = null !== $run_id ? $this->issues->count_by_component( $run_id, $status ) : ScanIssue::empty_component_counts();
			foreach ( null !== $monitoring ? $monitoring['counts_by_component'] : array() as $area => $added ) {
				foreach ( $added as $key => $n ) {
					$counts[ $area ][ $key ] += $n;
				}
			}
			$answer['counts_by_component'] = $counts;
		}

		return $answer;
	}

	/**
	 * Returns activity-log entries for a run, ordered ascending by id, plus the
	 * highest id returned so the caller can poll incrementally with after_id.
	 *
	 * @param array<string,mixed> $filters level / check_id / event
	 * @return array{data:\Durabl\Plugin\Model\ScanLog[],last_id:int}|\WP_Error
	 */
	public function get_logs( int $run_id, array $filters, int $limit, ?int $after_id = null ) {
		if ( null === $this->runs->find( $run_id ) ) {
			return ApiError::not_found( 'not_found', __( 'The requested security scan run could not be found', 'durabl' ) );
		}

		$entries = $this->logs->find_by_run( $run_id, $filters, $limit, $after_id );
		$last_id = 0;
		foreach ( $entries as $log ) {
			if ( $log->id > $last_id ) {
				$last_id = $log->id;
			}
		}

		return array(
			'data'    => $entries,
			'last_id' => $last_id,
		);
	}

	/**
	 * Returns all activity-log entries for a run.
	 *
	 * @return array<int,\Durabl\Plugin\Model\ScanLog>|\WP_Error
	 */
	public function get_all_logs( int $run_id ) {
		if ( null === $this->runs->find( $run_id ) ) {
			return ApiError::not_found( 'not_found', __( 'The requested security scan run could not be found', 'durabl' ) );
		}

		$entries = array();
		$after   = 0;
		$page    = ScanLogsRepository::MAX_LIMIT;

		do {
			$batch       = $this->logs->find_by_run( $run_id, array(), $page, $after );
			$batch_count = count( $batch );
			foreach ( $batch as $log ) {
				$after     = $log->id;
				$entries[] = $log;
			}
		} while ( $batch_count === $page );

		return $entries;
	}

	/**
	 * List ignored / ignored_until issues across all scan runs — the
	 * frontend "Ignored Results" tab uses this so users see their full
	 * ignore-list, not just the rules they made during the current run.
	 * `$severity` narrows the list and its `total` to one severity.
	 *
	 * @return array<string,mixed>
	 */
	public function get_ignored_issues( int $page, int $per_page, ?string $severity = null ): array {
		$result = $this->issues->find_ignored_all_runs( $page, $per_page, $severity );
		return array(
			'data'     => $result['data'],
			'total'    => $result['total'],
			'pages'    => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Latest reputation-card snapshot for each scored check, backing the
	 * Spamvertising and Spam Check cards on the scan page. The stored snapshot
	 * is returned as-is (carrying its producing `run_id`), including one left
	 * over from a prior run; run-matching lives entirely on the frontend, which
	 * needs the previous snapshot to keep showing Spamvertising's last score and
	 * Spam Check's pending source names while the current run has no fresh
	 * result yet (`useSpamvertisingCard` / `useSpamCheckCard` via
	 * `scanCardHelpers.belongsToCurrentRun()`). Null means the check has never
	 * recorded a snapshot.
	 *
	 * `catalogue` names the providers the panel consults for this installation
	 * ({@see ProviderCatalogue}), which the cards list while the shown run has no
	 * result of its own, on every installation, connected or not; null when the
	 * panel could not name them.
	 *
	 * `permitted` says whether both checks may run at all
	 * ({@see ConsentService::AGREEMENT_SITE_REPUTATION});
	 * while false the cards show that the checks are off.
	 *
	 * @return array{spamvertising:?array<string,mixed>,spam_check:?array<string,mixed>,catalogue:?array<string,mixed>,permitted:bool}
	 */
	public function get_reputation(): array {
		return array(
			'spamvertising' => ReputationStore::get( ScanSettings::CHECK_SPAMVERTISING ),
			'spam_check'    => ReputationStore::get( ScanSettings::CHECK_SPAM_CHECK ),
			'catalogue'     => $this->providers->get(),
			'permitted'     => ConsentService::granted( ConsentService::AGREEMENT_SITE_REPUTATION ),
		);
	}

	/**
	 * How many critical findings the site owner still has to act on, and which
	 * run reported them — the backing read for the wp-admin notice
	 * ({@see \Durabl\Plugin\Admin\CriticalFindingsNotice}).
	 *
	 * Scoped to the newest **closed** run ({@see ScanRunsRepository::latest_closed()})
	 * and to status `new`, which is what makes the notice self-clearing with no
	 * stored state of its own:
	 *   - a newer scan that no longer reproduces a finding simply has no row for
	 *     it, and the previous run's rows are deleted when that run closes
	 *     ({@see ScanRunService::delete_old_finished_runs()});
	 *   - ignoring or fixing a finding moves it off `new`, so it drops out here;
	 *   - a run still in progress is ignored, so the notice never flickers on a
	 *     half-written result set.
	 *
	 * "Closed" has to match what retention prunes by, not just complete/timed-out:
	 * with no complete run to fall back on, a stopped run is the one retained, so
	 * reading only complete/timed-out runs would silence the notice while its
	 * criticals are still listed on the scan page.
	 *
	 * Returns a count rather than the rows: the notice only states a number and
	 * links to the full list, so hydrating models would be wasted work. The
	 * `run_id` is what the notice's dismissal is keyed on — a later run gets a
	 * new id, which is what re-shows an acknowledged notice.
	 *
	 * @return array{run_id:int,count:int}|null Null when no closed run exists or nothing is outstanding.
	 */
	public function outstanding_critical_summary(): ?array {
		$run = $this->runs->latest_closed();
		if ( null === $run ) {
			return null;
		}

		// The run's own stored count covers every status (new + ignored + fixed), so
		// zero there means there is nothing for the per-severity query to find —
		// skip it, since this read runs on every admin page load.
		if ( $run->count_critical < 1 ) {
			return null;
		}

		$count = $this->issues->count_outstanding_by_severity( $run->id )[ ScanIssue::SEVERITY_CRITICAL ] ?? 0;
		if ( $count < 1 ) {
			return null;
		}

		return array(
			'run_id' => $run->id,
			'count'  => (int) $count,
		);
	}

	public function delete_issue( int $id ): ?\WP_Error {
		$issue = $this->issues->find( $id );
		if ( null === $issue ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}

		$this->issues->delete( $id );
		if ( null !== $this->recount ) {
			$this->recount->recount_run( $issue->scan_run_id );
		}

		return null;
	}
}
