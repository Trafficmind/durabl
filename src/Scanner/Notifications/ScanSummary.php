<?php

namespace Durabl\Plugin\Scanner\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical scan-report summary: site identity, the scan timestamp, severity
 * totals and the report link, with no per-finding detail in this value object.
 * {@see ScanNotificationDispatcher} adds the report kind and up to 25 issue rows
 * to make the `scan.new_issues` event's data. Each issue row carries severity,
 * type and, when available, component, name, version, path and a vulnerability
 * count — never the finding's sentence. Both transports render the complete event.
 *
 * The totals count only **outstanding** issues (status = `new`): issues the
 * user has ignored must never be mentioned in the report, so the builder reads
 * them from a live status-filtered query rather than the run's stored counters
 * (which are frozen at scan finalisation and never drop ignored issues).
 *
 * Values are held raw (unescaped) — this is a built-once value object, not a
 * mutable entity. Escaping happens at the output sink: the HTML renderer
 * escapes each value at substitution time (see Scanner/CLAUDE.md "Finding
 * Output & Escaping"). Keeping the values raw lets one instance feed a
 * plain-text body, an HTML body, and a JSON payload without double-encoding.
 */
class ScanSummary {

	/** @var string */
	public $site_name;
	/** @var string */
	public $site_url;
	/** @var string */
	public $scanned_at;
	/** @var string */
	public $scanned_at_display;
	/** @var int */
	public $issue_count;
	/** @var int */
	public $count_critical;
	/** @var int */
	public $count_high;
	/** @var int */
	public $count_medium;
	/** @var int */
	public $count_low;
	/** @var string */
	public $report_url;

	/**
	 * Build a summary from already-resolved values (see {@see ScanSummaryBuilder}).
	 *
	 * @param string $site_name          Site title as plain text (entities decoded, unescaped).
	 * @param string $site_url           Public site URL.
	 * @param string $scanned_at         UTC mysql timestamp of the scan (machine-readable; for to_array()).
	 * @param string $scanned_at_display Same instant formatted in the site timezone/format, for display in the email body.
	 * @param int    $issue_count        Total outstanding issues.
	 * @param int    $count_critical
	 * @param int    $count_high
	 * @param int    $count_medium
	 * @param int    $count_low
	 * @param string $report_url         Canonical wp-admin link to the report.
	 */
	public function __construct(
		string $site_name,
		string $site_url,
		string $scanned_at,
		string $scanned_at_display,
		int $issue_count,
		int $count_critical,
		int $count_high,
		int $count_medium,
		int $count_low,
		string $report_url
	) {
		$this->site_name          = $site_name;
		$this->site_url           = $site_url;
		$this->scanned_at         = $scanned_at;
		$this->scanned_at_display = $scanned_at_display;
		$this->issue_count        = $issue_count;
		$this->count_critical     = $count_critical;
		$this->count_high         = $count_high;
		$this->count_medium       = $count_medium;
		$this->count_low          = $count_low;
		$this->report_url         = $report_url;
	}

	/**
	 * The same summary over other severity counts (the findings the report announces).
	 *
	 * @param array{critical:int,high:int,medium:int,low:int} $counts
	 */
	public function with_counts( array $counts ): self {
		return new self(
			$this->site_name,
			$this->site_url,
			$this->scanned_at,
			$this->scanned_at_display,
			$counts['critical'] + $counts['high'] + $counts['medium'] + $counts['low'],
			$counts['critical'],
			$counts['high'],
			$counts['medium'],
			$counts['low'],
			$this->report_url
		);
	}

	/**
	 * Structured projection of the summary fields, for a JSON consumer (e.g. the
	 * connected mailer). Finding rows are added by {@see ScanNotificationDispatcher},
	 * not held in this value object.
	 *
	 * This is NOT the full connected wire contract: the dispatcher adds `kind` and
	 * up to 25 `issues` rows, and the notification layer adds the event id and locale.
	 * `scanned_at` is the raw UTC mysql timestamp.
	 *
	 * @return array{site_name:string,site_url:string,scanned_at:string,totals:array{issue_count:int,critical:int,high:int,medium:int,low:int},report_url:string}
	 */
	public function to_array(): array {
		return array(
			'site_name'  => $this->site_name,
			'site_url'   => $this->site_url,
			'scanned_at' => $this->scanned_at,
			'totals'     => array(
				'issue_count' => $this->issue_count,
				'critical'    => $this->count_critical,
				'high'        => $this->count_high,
				'medium'      => $this->count_medium,
				'low'         => $this->count_low,
			),
			'report_url' => $this->report_url,
		);
	}
}
