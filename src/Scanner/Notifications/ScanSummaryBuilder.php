<?php

namespace Durabl\Plugin\Scanner\Notifications;

use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Service\IncrementalFindingsService;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the canonical {@see ScanSummary} for a completed scan run.
 *
 * Severity totals are read live from {@see ScanIssuesRepository::count_outstanding_by_severity()}
 * (status = `new`), **not** from the counters frozen on `ScanRun` at scan
 * finalisation — those still include issues the user later ignored, which must
 * never appear in a report.
 *
 * Only a single completed run is ever retained (each scan deletes the previous
 * run via `ScanRunService::delete_old_finished_runs()`), so there is no
 * multi-run aggregation here: a `daily`/`weekly` frequency just sends this same
 * single-run summary on a schedule.
 *
 * Site identity and the report link are resolved here so the summary is fully
 * self-contained and the renderer needs no environment access.
 */
class ScanSummaryBuilder {

	/** @var ScanRunsRepository */
	private $runs;
	/** @var ScanIssuesRepository */
	private $issues;
	/** @var IncrementalFindingsService|null */
	private $incremental;

	public function __construct(
		ScanRunsRepository $runs,
		ScanIssuesRepository $issues,
		?IncrementalFindingsService $incremental = null
	) {
		$this->runs        = $runs;
		$this->issues      = $issues;
		$this->incremental = $incremental;
	}

	/**
	 * Summary for a single scan run, or null if the run does not exist. Carries the findings
	 * background monitoring added beside the run's own, the way Scan Results lists them.
	 */
	public function for_run( int $run_id ): ?ScanSummary {
		$run = $this->runs->find( $run_id );
		if ( null === $run ) {
			return null;
		}

		$counts     = $this->with_monitoring( $this->issues->count_outstanding_by_severity( $run_id ), $run_id );
		$scanned_at = (string) ( $run->finished_at ?? $run->created_at );

		return $this->summary( $counts, $scanned_at );
	}

	/**
	 * Summary of the background findings alone, for a site with no scan yet: monitoring can
	 * detect a malicious file before the first scan has run, and that is still reportable.
	 */
	public function for_monitoring(): ?ScanSummary {
		if ( null === $this->incremental ) {
			return null;
		}

		return $this->summary( $this->with_monitoring( array_fill_keys( array( 'critical', 'high', 'medium', 'low' ), 0 ), null ), gmdate( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Adds the visible background findings to a run's severity counts.
	 *
	 * @param array{critical:int,high:int,medium:int,low:int} $counts
	 * @return array{critical:int,high:int,medium:int,low:int}
	 */
	private function with_monitoring( array $counts, ?int $run_id ): array {
		if ( null === $this->incremental ) {
			return $counts;
		}

		try {
			foreach ( $this->incremental->visible_severity_counts( $run_id ) as $severity => $n ) {
				$counts[ $severity ] += $n;
			}
		} catch ( \Throwable $e ) {
			// A report of the scan's own findings still goes out.
			return $counts;
		}

		return $counts;
	}

	/**
	 * The summary of the given severity counts, named for the installation.
	 *
	 * @param array{critical:int,high:int,medium:int,low:int} $counts
	 */
	private function summary( array $counts, string $scanned_at ): ScanSummary {
		// The installation's identity, not the blog the tick fired on: one scan covers
		// the whole install and one report goes out for it, so the report has to name
		// the same site the panel and the scan page do
		// ({@see \Durabl\Plugin\Scanner\ScanSites::network_identity()}).
		$identity = ScanSites::network_identity();

		return new ScanSummary(
			$identity['name'],
			OriginAuth::saved_host_url( (string) network_home_url() ),
			$scanned_at,
			self::format_timestamp( $scanned_at ),
			$counts['critical'] + $counts['high'] + $counts['medium'] + $counts['low'],
			$counts['critical'],
			$counts['high'],
			$counts['medium'],
			$counts['low'],
			ScanReportLink::mail_url()
		);
	}

	/**
	 * Format a UTC mysql timestamp for display in the site's timezone using the
	 * site's date/time format (`wp_date()`). Falls back to the raw value if the
	 * string is empty or cannot be parsed, so the email never shows a blank date.
	 *
	 * Timezone and format are a blog's options, and any blog's cron tick can close the
	 * run — so they are read from the main site, the same site the rest of this summary
	 * names and the recipients come from.
	 */
	private static function format_timestamp( string $utc_mysql ): string {
		if ( '' === $utc_mysql ) {
			return '';
		}

		$ts = strtotime( $utc_mysql . ' UTC' );
		if ( false === $ts ) {
			return $utc_mysql;
		}

		return ScanSites::within(
			ScanSites::main_site_id(),
			static function () use ( $ts, $utc_mysql ): string {
				$format = trim( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
				$date   = Time::date( '' !== $format ? $format : 'Y-m-d H:i', $ts );
				return false !== $date ? $date : $utc_mysql;
			}
		);
	}
}
