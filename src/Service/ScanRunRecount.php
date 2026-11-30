<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\FindingChecks;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Re-derives a closed run's totals after a finding action changed its rows outside a
 * scan: the run's `issue_count`/`count_*`, as `ScanRunService::close_run()` writes them,
 * and the checks' totals in the live status ({@see ScanStatus::refresh_checks()}), which
 * the stage cards and the Dashboard read.
 *
 * Best-effort: the action has already happened, so a failure here is logged and the
 * totals stay as they were until the next scan.
 */
class ScanRunRecount {

	/** @var ScanIssuesRepository */
	private $issues;

	/** @var ScanRunsRepository */
	private $runs;

	/** @var ScanStatus|null */
	private $scan_status;

	public function __construct( ScanIssuesRepository $issues, ScanRunsRepository $runs, ?ScanStatus $scan_status = null ) {
		$this->issues      = $issues;
		$this->runs        = $runs;
		$this->scan_status = $scan_status;
	}

	/**
	 * Recounts the run and sets one check's totals in the live status to counts
	 * the caller worked out, for a check whose findings share a type with another
	 * check's (the AI file analysis writes `malware`, as the signature scan does).
	 *
	 * @param array<string,int> $check_counts Severity → count.
	 */
	public function recount_counts( int $run_id, string $check_id, array $check_counts ): void {
		try {
			$total = $this->recount_totals( $run_id );
			if ( null !== $this->scan_status ) {
				$this->scan_status->refresh_check_findings( $run_id, $check_id, $check_counts, $total );
			}
		} catch ( \Throwable $e ) {
			self::log_failure( $run_id, $e );
		}
	}

	/**
	 * Recounts the run and every check's totals in the live status from the stored rows —
	 * for an action that can change findings of several checks at once (a repaired file closes
	 * every finding on it), or one whose check cannot be named from the finding. Counts the
	 * open findings, so an ignored or fixed one drops out of its stage at once.
	 */
	public function recount_run( int $run_id ): void {
		if ( $run_id <= 0 ) {
			return;
		}

		try {
			// Counted under the status lock, so parallel actions cannot save older counts last.
			$counted = null !== $this->scan_status && $this->scan_status->refresh_checks(
				$run_id,
				function () use ( $run_id ): array {
					$total = $this->recount_totals( $run_id );

					return array( $this->open_counts_by_check( $run_id ), $total );
				}
			);
			if ( ! $counted ) {
				$this->recount_totals( $run_id );
			}
		} catch ( \Throwable $e ) {
			self::log_failure( $run_id, $e );
		}
	}

	/**
	 * Open findings of the run as each check reports them: severity → count, zero-filled for
	 * every check so one that lost its last finding is brought to zero. A check whose total
	 * cannot be known is left out, so the live status keeps its value: while the run holds a
	 * `config_issue` stored before its check was recorded, every check writing that type.
	 *
	 * @return array<string, array<string,int>>
	 */
	private function open_counts_by_check( int $run_id ): array {
		$zero = array(
			'critical' => 0,
			'high'     => 0,
			'medium'   => 0,
			'low'      => 0,
		);
		$by   = array_fill_keys( FindingChecks::checks(), $zero );

		$ai_malware = array_merge( $zero, $this->issues->count_outstanding_ai_malware( $run_id ) );

		foreach ( $this->issues->count_outstanding_by_type_and_severity( $run_id ) as $type => $severities ) {
			foreach ( $severities as $severity => $n ) {
				if ( CheckFinding::TYPE_MALWARE === $type ) {
					// Shared by the signature scan and the AI analysis: the AI rows are
					// counted on their own, the rest are the signature scan's.
					$by[ ScanSettings::CHECK_FILE_CONTENT_MALWARE ][ $severity ] += $n - $ai_malware[ $severity ];
				} elseif ( FindingChecks::REMOTE_ONLY_TYPE === $type ) {
					$by[ ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS ][ $severity ] += $n;
				} elseif ( in_array( $type, FindingChecks::FILE_MALWARE_LOCAL_TYPES, true ) ) {
					$by[ ScanSettings::CHECK_FILE_CONTENT_MALWARE ][ $severity ] += $n;
				} elseif ( isset( FindingChecks::BY_TYPE[ $type ] ) ) {
					$by[ FindingChecks::BY_TYPE[ $type ] ][ $severity ] += $n;
				}
			}
		}
		foreach ( $ai_malware as $severity => $n ) {
			$by[ ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS ][ $severity ] += $n;
		}

		// A type several checks share belongs to the check stored with the finding. A row
		// stored before that was recorded names none: it could be any of those checks', so
		// none of them is recounted until a run that records it replaces this one.
		$unattributed = false;
		foreach ( $this->issues->outstanding_unmapped( $run_id, FindingChecks::mapped_types() ) as $row ) {
			$check = $row['context'][ CheckFinding::CONTEXT_CHECK ] ?? null;
			if ( ! is_string( $check ) || '' === $check ) {
				$unattributed = true;
				continue;
			}
			if ( ! isset( $zero[ $row['severity'] ] ) ) {
				continue;
			}
			$by[ $check ]                      = $by[ $check ] ?? $zero;
			$by[ $check ][ $row['severity'] ] += 1;
		}

		if ( $unattributed ) {
			$by = array_diff_key( $by, array_flip( FindingChecks::SHARED_TYPE_CHECKS ) );
		}

		return $by;
	}

	/**
	 * Writes the run's `issue_count`/`count_*` from every stored row, as `close_run()` does,
	 * and answers the total.
	 */
	private function recount_totals( int $run_id ): int {
		$counts = $this->issues->count_by_severity( $run_id );
		$total  = (int) array_sum( $counts );
		$this->runs->update(
			$run_id,
			array(
				'issue_count'    => $total,
				'count_critical' => $counts['critical'],
				'count_high'     => $counts['high'],
				'count_medium'   => $counts['medium'],
				'count_low'      => $counts['low'],
			)
		);

		return $total;
	}

	private static function log_failure( int $run_id, \Throwable $e ): void {
		Logger::log_warning(
			'Scanner: recounting a run after a finding action failed.',
			array(
				'run_id'    => $run_id,
				'exception' => get_class( $e ),
			)
		);
	}
}
