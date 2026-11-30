<?php
namespace Durabl\Plugin\Scanner\Settings;

use Durabl\Plugin\Model\ScanIssue;

defined( 'ABSPATH' ) || exit;

/**
 * The scan-report email's severity ranking. It holds **no
 * settings**: whether the report is sent and its minimum severity are the
 * `scan.new_issues` event's switch and parameter in
 * {@see \Durabl\Plugin\Notifications\Events\EventSettings}, recipients and transport are
 * {@see \Durabl\Plugin\Notifications\NotificationSettingsService}, and the report is always
 * sent right after the scan.
 */
class ScanNotify {

	// Severity values mirror ScanIssue so the threshold never drifts.
	const SEVERITIES = array(
		ScanIssue::SEVERITY_LOW,
		ScanIssue::SEVERITY_MEDIUM,
		ScanIssue::SEVERITY_HIGH,
		ScanIssue::SEVERITY_CRITICAL,
	);

	// Low → Critical ordering for threshold comparison.
	const SEVERITY_RANK = array(
		ScanIssue::SEVERITY_LOW      => 0,
		ScanIssue::SEVERITY_MEDIUM   => 1,
		ScanIssue::SEVERITY_HIGH     => 2,
		ScanIssue::SEVERITY_CRITICAL => 3,
	);

	/**
	 * Whether a set of per-severity counts meets a minimum severity (i.e. there is at least
	 * one issue at or above it).
	 *
	 * @param array<string,int> $counts        e.g. ScanIssuesRepository::count_by_severity()
	 * @param string            $min_severity  One of {@see self::SEVERITIES}.
	 */
	public static function passes_threshold( array $counts, string $min_severity ): bool {
		$threshold = self::SEVERITY_RANK[ $min_severity ] ?? 0;
		foreach ( $counts as $severity => $count ) {
			if ( (int) $count > 0 && ( self::SEVERITY_RANK[ $severity ] ?? -1 ) >= $threshold ) {
				return true;
			}
		}
		return false;
	}

	public static function normalize_severity( string $severity ): string {
		return in_array( $severity, self::SEVERITIES, true ) ? $severity : ScanIssue::SEVERITY_LOW;
	}
}
