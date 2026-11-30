<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Model\ScanIssue;

defined( 'ABSPATH' ) || exit;

/**
 * "Your security scan found N new issues": the `scan.new_issues` event's data for the
 * `scan-issues` email template, after a completed scan, after findings added between scans,
 * or for background monitoring's findings before the first scan.
 *
 * A row is worded from the finding's facts alone (type, component, version, path, vulnerability
 * count); the panel's `wpScanIssuesReport` words the same facts the same way.
 */
final class ScanIssuesReport {

	/** The most issues one report lists. */
	public const MAX_ROWS = 25;

	/**
	 * Reads the event's data into the report's facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		$totals = is_array( $data['totals'] ?? null ) ? $data['totals'] : array();
		$counts = array();
		foreach ( ScanIssue::SEVERITIES as $severity ) {
			$counts[ $severity ] = max( 0, (int) ( $totals[ $severity ] ?? 0 ) );
		}
		$kind = (string) ( $data['kind'] ?? '' );

		return array(
			'kind'         => in_array( $kind, array( 'out_of_scan', 'monitoring' ), true ) ? $kind : 'scan',
			'completed_at' => ReportFacts::from_mysql( $data['scanned_at'] ?? '' ),
			'total'        => max( 0, (int) ( $totals['issue_count'] ?? 0 ) ),
			'counts'       => $counts,
			'issues'       => ReportFacts::rows( $data, 'issues' ),
			'report_url'   => (string) ( $data['report_url'] ?? '' ),
		);
	}

	/**
	 * Builds the data of the `scan-issues` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$kind     = (string) ( $facts['kind'] ?? 'scan' );
		$total    = max( 0, (int) ( $facts['total'] ?? 0 ) );
		$counts   = is_array( $facts['counts'] ?? null ) ? $facts['counts'] : array();
		$finished = ReportFacts::timestamp( $facts['completed_at'] ?? null );
		$heading  = self::heading( $kind, $total );
		$issues   = self::issue_rows( ReportFacts::rows( $facts, 'issues' ) );

		$dots = array();
		foreach ( ScanIssue::SEVERITIES as $severity ) {
			$dots[] = array(
				'severity' => $severity,
				'text'     => sprintf(
					/* translators: 1: number of new issues, 2: their severity (Critical, High, Medium or Low). */
					__( '%1$s %2$s', 'durabl' ),
					ReportFormat::number( (int) ( $counts[ $severity ] ?? 0 ) ),
					self::severity_label( $severity )
				),
			);
		}

		$summary = array( array( __( 'New issues found', 'durabl' ), array( 'dots' => $dots ) ) );
		if ( 'monitoring' !== $kind && $finished > 0 ) {
			$summary[] = array( __( 'Scan completed', 'durabl' ), ReportFormat::datetime( $finished ) );
		}

		$note = '';
		if ( array() !== $issues && $total > count( $issues ) ) {
			$note = sprintf(
				/* translators: 1: number of issues listed, 2: number of new issues. */
				__( 'Showing %1$s of %2$s new issues. The scan results list them all.', 'durabl' ),
				ReportFormat::number( count( $issues ) ),
				ReportFormat::number( $total )
			);
		}

		$report_url = (string) ( $facts['report_url'] ?? '' );

		return array(
			'subject'       => sprintf(
				/* translators: 1: the site's host, 2: number of new issues. */
				_n( '[%1$s] Security scan detected %2$s new issue', '[%1$s] Security scan detected %2$s new issues', $total, 'durabl' ),
				ReportLinks::host(),
				ReportFormat::number( $total )
			),
			'heading'       => $heading,
			'intro'         => self::intro( $kind, $finished ),
			'footer_reason' => ReportLinks::footer(),
			'summary'       => $summary,
			'issues'        => $issues,
			'issues_note'   => $note,
			'settings_url'  => ReportLinks::page( ReportLinks::SCAN, 'settings' ),
			'issues_url'    => '' !== $report_url ? $report_url : ReportLinks::page( ReportLinks::SCAN ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	private static function heading( string $kind, int $total ): string {
		$count = ReportFormat::number( $total );
		if ( 'monitoring' === $kind ) {
			/* translators: %s: number of new issues. */
			return sprintf( _n( 'Background monitoring found %s new issue', 'Background monitoring found %s new issues', $total, 'durabl' ), $count );
		}
		if ( 'out_of_scan' === $kind ) {
			/* translators: %s: number of new issues. */
			return sprintf( _n( 'Durabl found %s new issue since the last scan', 'Durabl found %s new issues since the last scan', $total, 'durabl' ), $count );
		}

		/* translators: %s: number of new issues. */
		return sprintf( _n( 'Your security scan found %s new issue', 'Your security scan found %s new issues', $total, 'durabl' ), $count );
	}

	private static function intro( string $kind, int $finished ): string {
		$host = ReportLinks::host();
		if ( 'monitoring' === $kind ) {
			return sprintf(
				/* translators: %s: the site's host name. */
				__( 'Background file monitoring found issues on %s. No security scan has run yet', 'durabl' ),
				$host
			);
		}
		if ( 'out_of_scan' === $kind ) {
			return $finished > 0
				? sprintf(
					/* translators: 1: the site's host name, 2: when the last scan completed. */
					__( 'Security scan results for %1$s changed after the last scan, which completed on %2$s', 'durabl' ),
					$host,
					ReportFormat::datetime( $finished )
				)
				: sprintf(
					/* translators: %s: the site's host name. */
					__( 'Security scan results for %s changed after the last scan', 'durabl' ),
					$host
				);
		}

		return sprintf(
			/* translators: %s: the site's host name. */
			__( 'Durabl finished a scan of %s and found issues that weren’t there in the last scan', 'durabl' ),
			$host
		);
	}

	/**
	 * The table rows: a severity badge, and the finding's type with what it is about under it.
	 *
	 * @param array<int,array<string,mixed>> $issues
	 * @return array<int,array<int,mixed>>
	 */
	private static function issue_rows( array $issues ): array {
		$rows = array();
		foreach ( array_slice( $issues, 0, self::MAX_ROWS ) as $issue ) {
			$severity = (string) ( $issue['severity'] ?? '' );
			if ( ! in_array( $severity, ScanIssue::SEVERITIES, true ) ) {
				continue;
			}
			$rows[] = array(
				array(
					'text'  => self::severity_label( $severity ),
					'badge' => $severity,
				),
				array(
					'text'      => self::type_label( (string) ( $issue['type'] ?? '' ) ),
					'secondary' => self::subject( $issue ),
				),
			);
		}

		return $rows;
	}

	/**
	 * What the finding is about: the component and its version (with the number of known
	 * vulnerabilities for a vulnerability), else the file path, else nothing.
	 *
	 * @param array<string,mixed> $issue
	 */
	private static function subject( array $issue ): string {
		$component = (string) ( $issue['component'] ?? '' );
		$name      = (string) ( $issue['name'] ?? '' );
		if ( 'core' === $component ) {
			$name = 'WordPress';
		} elseif ( 'php' === $component ) {
			$name = 'PHP';
		}
		$path = (string) ( $issue['path'] ?? '' );

		if ( '' === $name ) {
			return $path;
		}

		$subject = trim( $name . ' ' . (string) ( $issue['version'] ?? '' ) );
		if ( isset( $issue['count'] ) && 'vulnerability' === ( $issue['type'] ?? '' ) ) {
			$count    = max( 0, (int) $issue['count'] );
			$subject .= ' · ' . sprintf(
				/* translators: %s: number of known vulnerabilities. */
				_n( '%s known vulnerability', '%s known vulnerabilities', $count, 'durabl' ),
				ReportFormat::number( $count )
			);
		}

		return $subject;
	}

	private static function severity_label( string $severity ): string {
		$labels = array(
			ScanIssue::SEVERITY_CRITICAL => __( 'Critical', 'durabl' ),
			ScanIssue::SEVERITY_HIGH     => __( 'High', 'durabl' ),
			ScanIssue::SEVERITY_MEDIUM   => __( 'Medium', 'durabl' ),
			ScanIssue::SEVERITY_LOW      => __( 'Low', 'durabl' ),
		);

		return $labels[ $severity ] ?? $severity;
	}

	/**
	 * The finding type's label; the panel's `wpScanIssueTypes` is the same list. A type not listed
	 * reads as a security issue.
	 */
	private static function type_label( string $type ): string {
		$labels = array(
			'core_file'               => __( 'Modified WordPress core file', 'durabl' ),
			'plugin_file'             => __( 'Modified plugin file', 'durabl' ),
			'theme_file'              => __( 'Modified theme file', 'durabl' ),
			'malware'                 => __( 'Malware', 'durabl' ),
			'suspicious_content'      => __( 'Suspicious content', 'durabl' ),
			'bad_post_title'          => __( 'Suspicious post title', 'durabl' ),
			'public_file'             => __( 'Publicly accessible file', 'durabl' ),
			'weak_password'           => __( 'Weak password', 'durabl' ),
			'suspicious_user'         => __( 'Suspicious administrator account', 'durabl' ),
			'config_issue'            => __( 'Configuration issue', 'durabl' ),
			'core_update'             => __( 'WordPress update available', 'durabl' ),
			'plugin_update'           => __( 'Plugin update available', 'durabl' ),
			'theme_update'            => __( 'Theme update available', 'durabl' ),
			'inactive_plugin'         => __( 'Inactive plugin', 'durabl' ),
			'inactive_theme'          => __( 'Inactive theme', 'durabl' ),
			'php_outdated'            => __( 'Outdated PHP version', 'durabl' ),
			'vulnerability'           => __( 'Known vulnerabilities', 'durabl' ),
			'suspected_file'          => __( 'Suspected file', 'durabl' ),
			'disk_space'              => __( 'Low disk space', 'durabl' ),
			'waf_status'              => __( 'Firewall is off', 'durabl' ),
			'skipped_paths'           => __( 'Paths the scan skipped', 'durabl' ),
			'blocklisted_url'         => __( 'Blocklisted URL', 'durabl' ),
			'blocklisted_file_url'    => __( 'Blocklisted URL in a file', 'durabl' ),
			'directory_listing'       => __( 'Directory listing enabled', 'durabl' ),
			'version_disclosure'      => __( 'Version disclosure', 'durabl' ),
			'security_header'         => __( 'Missing security header', 'durabl' ),
			'remote_analysis_preview' => __( 'File sent for remote analysis', 'durabl' ),
			'unscanned_file'          => __( 'File not scanned', 'durabl' ),
			'listed'                  => __( 'Server IP address on a spam blocklist', 'durabl' ),
		);

		return $labels[ $type ] ?? __( 'Security issue', 'durabl' );
	}
}
