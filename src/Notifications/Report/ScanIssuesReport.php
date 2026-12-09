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

	/** The finding types of an installed component with a newer release: "<name> <version> · Outdated". */
	private const UPDATE_TYPES = array( 'core_update', 'plugin_update', 'theme_update' );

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

		return __( 'A scheduled security scan identified new issues requiring your attention', 'durabl' );
	}

	/**
	 * The table rows, the most severe first (the order of the Vulnerability Scanner page; a stable sort keeps
	 * the event's order within a severity): a severity badge, then the finding's whole sentence when its facts
	 * name it fully ({@see self::title()}), else what the finding is about with its source under it.
	 *
	 * @param array<int,array<string,mixed>> $issues
	 * @return array<int,array<int,mixed>>
	 */
	private static function issue_rows( array $issues ): array {
		$ranked = array();
		foreach ( $issues as $index => $issue ) {
			$rank = array_search( (string) ( $issue['severity'] ?? '' ), ScanIssue::SEVERITIES, true );
			if ( false !== $rank ) {
				$ranked[] = array( (int) $rank, (int) $index, $issue );
			}
		}
		usort(
			$ranked,
			static function ( array $a, array $b ): int {
				return array( $a[0], $a[1] ) <=> array( $b[0], $b[1] );
			}
		);

		$rows = array();
		foreach ( array_slice( $ranked, 0, self::MAX_ROWS ) as $entry ) {
			$issue    = $entry[2];
			$severity = (string) $issue['severity'];
			$title    = self::title( $issue );
			$rows[]   = array(
				array(
					'text'  => self::severity_label( $severity ),
					'badge' => $severity,
				),
				array(
					'text'      => $title ?? self::item( $issue ),
					'secondary' => null === $title ? self::source( $issue ) : '',
				),
			);
		}

		return $rows;
	}

	/**
	 * The finding's whole sentence, worded as Scan Results words it, for a finding whose facts
	 * name it fully: a vulnerable component, an update, a security header, the firewall's state.
	 * Null for any other finding, which reads as {@see self::item()} with {@see self::source()} under it.
	 *
	 * @param array<string,mixed> $issue
	 */
	private static function title( array $issue ): ?string {
		$type      = (string) ( $issue['type'] ?? '' );
		$component = (string) ( $issue['component'] ?? '' );
		$name      = (string) ( $issue['name'] ?? '' );
		$version   = (string) ( $issue['version'] ?? '' );
		$available = (string) ( $issue['available'] ?? '' );

		switch ( $type ) {
			case 'vulnerability':
				if ( ! isset( $issue['count'] ) ) {
					return null;
				}
				$labels = array(
					'core'   => __( 'WordPress core', 'durabl' ),
					'php'    => __( 'PHP', 'durabl' ),
					'plugin' => __( 'Plugin', 'durabl' ),
					'theme'  => __( 'Theme', 'durabl' ),
				);
				if ( ! isset( $labels[ $component ] ) ) {
					return null;
				}
				$label = $labels[ $component ];
				if ( '' !== $name && 'core' !== $component && 'php' !== $component ) {
					$label .= ' ' . $name;
				}
				$count = max( 0, (int) $issue['count'] );

				return sprintf(
					/* translators: 1: the component (PHP 8.2.29, Plugin akismet 5.5), 2: number of known vulnerabilities. */
					_n( '%1$s — %2$s known vulnerability', '%1$s — %2$s known vulnerabilities', $count, 'durabl' ),
					trim( $label . ' ' . $version ),
					ReportFormat::number( $count )
				);
			case 'core_update':
				if ( '' === $available ) {
					return null;
				}

				return sprintf(
					/* translators: %s: the installed and the available WordPress version (6.8.3 → 7.1.5). */
					__( 'WordPress core update available (%s)', 'durabl' ),
					self::version_range( $version, $available )
				);
			case 'plugin_update':
			case 'theme_update':
				if ( '' === $available || '' === $name ) {
					return null;
				}

				return sprintf(
					'plugin_update' === $type
						/* translators: 1: plugin name, 2: the installed and the available version (5.5 → 5.7.2). */
						? __( 'Plugin update available: %1$s (%2$s)', 'durabl' )
						/* translators: 1: theme name, 2: the installed and the available version (1.3 → 1.5). */
						: __( 'Theme update available: %1$s (%2$s)', 'durabl' ),
					$name,
					self::version_range( $version, $available )
				);
			case 'security_header':
				$headers = array(
					'x-content-type-options'    => __( 'X-Content-Type-Options header is missing', 'durabl' ),
					'x-frame-options'           => __( 'X-Frame-Options header is missing', 'durabl' ),
					'referrer-policy'           => __( 'Referrer-Policy header is missing', 'durabl' ),
					'x-xss-protection'          => __( 'X-XSS-Protection header uses an outdated value', 'durabl' ),
					'strict-transport-security' => __( 'Strict-Transport-Security header is missing', 'durabl' ),
				);

				return $headers[ (string) ( $issue['header'] ?? '' ) ] ?? null;
			case 'waf_status':
				$states = array(
					'off'      => __( 'The firewall is switched off', 'durabl' ),
					'inactive' => __( 'The firewall is not protecting this site', 'durabl' ),
					'log_only' => __( 'OWASP firewall is in log-only mode', 'durabl' ),
					'edge_off' => __( 'OWASP firewall is off at the Trafficmind edge', 'durabl' ),
				);

				return $states[ (string) ( $issue['firewall'] ?? '' ) ] ?? null;
		}

		return null;
	}

	private static function version_range( string $installed, string $available ): string {
		return '' === $installed ? $available : $installed . ' → ' . $available;
	}

	/**
	 * The first line, what the finding is about: the file with the finding's type ("Publicly accessible file:
	 * /.user.ini", a public file by its address on the site), else the component and its version (with the
	 * number of known vulnerabilities for a vulnerability, "· Outdated" for an available update), else the
	 * finding's type alone.
	 *
	 * @param array<string,mixed> $issue
	 */
	private static function item( array $issue ): string {
		$type = (string) ( $issue['type'] ?? '' );
		$path = (string) ( $issue['path'] ?? '' );
		if ( '' !== $path ) {
			if ( 'public_file' === $type ) {
				// A publicly accessible file is named by its address on the site: "/.user.ini".
				$path = '/' . ltrim( $path, '/' );
			}

			/* translators: 1: the type of a scan finding, such as "Publicly accessible file", 2: the file's path. */
			return sprintf( __( '%1$s: %2$s', 'durabl' ), self::type_label( $type ), $path );
		}

		$name = self::component_name( $issue );
		if ( '' === $name ) {
			return self::type_label( $type );
		}

		$item = trim( $name . ' ' . (string) ( $issue['version'] ?? '' ) );
		if ( isset( $issue['count'] ) && 'vulnerability' === $type ) {
			$count = max( 0, (int) $issue['count'] );
			$item .= ' · ' . sprintf(
				/* translators: %s: number of known vulnerabilities. */
				_n( '%s known vulnerability', '%s known vulnerabilities', $count, 'durabl' ),
				ReportFormat::number( $count )
			);
		}

		if ( in_array( $type, self::UPDATE_TYPES, true ) ) {
			/* translators: %s: a component and its installed version, such as "WP Crontrol 1.21.0". */
			$item = sprintf( __( '%s · Outdated', 'durabl' ), $item );
		}

		return $item;
	}

	/**
	 * The second line, where the finding comes from: the component ("WordPress core", "PHP", the plugin's or
	 * theme's name), with its version under a file, "· Update available" under an available update and the
	 * finding's type under any other component without a vulnerability count; '' when the finding names no
	 * component.
	 *
	 * @param array<string,mixed> $issue
	 */
	private static function source( array $issue ): string {
		$component = (string) ( $issue['component'] ?? '' );
		if ( 'core' === $component ) {
			$source = __( 'WordPress core', 'durabl' );
		} elseif ( 'php' === $component ) {
			$source = 'PHP';
		} else {
			$source = self::component_name( $issue );
		}
		if ( '' === $source ) {
			return '';
		}

		if ( '' !== (string) ( $issue['path'] ?? '' ) ) {
			return trim( $source . ' ' . (string) ( $issue['version'] ?? '' ) );
		}
		if ( 'vulnerability' === ( $issue['type'] ?? '' ) ) {
			return $source;
		}

		if ( in_array( $issue['type'] ?? '', self::UPDATE_TYPES, true ) ) {
			/* translators: %s: the component an update is available for, such as "WordPress core" or a plugin's name. */
			return sprintf( __( '%s · Update available', 'durabl' ), $source );
		}

		return $source . ' · ' . self::type_label( (string) ( $issue['type'] ?? '' ) );
	}

	/**
	 * The component's name: WordPress for core, PHP, else the plugin's or theme's name from the finding.
	 *
	 * @param array<string,mixed> $issue
	 */
	private static function component_name( array $issue ): string {
		$component = (string) ( $issue['component'] ?? '' );
		if ( 'core' === $component ) {
			return 'WordPress';
		}
		if ( 'php' === $component ) {
			return 'PHP';
		}

		return (string) ( $issue['name'] ?? '' );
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
