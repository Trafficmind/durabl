<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Model\ScanIssue;

defined( 'ABSPATH' ) || exit;

/**
 * "Changes found in WordPress core files": the `scan.core_files` event's data
 * for the `core-files-changed` email template.
 */
final class CoreFilesChangedReport {

	/** The most files one report lists. */
	public const MAX_ROWS = 25;

	/**
	 * Reads the event's data into the alert's facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'completed_at' => ReportFacts::from_mysql( $data['scanned_at'] ?? '' ),
			'version'      => (string) ( $data['version'] ?? '' ),
			'total'        => max( 0, (int) ( $data['files_count'] ?? 0 ) ),
			'files'        => ReportFacts::rows( $data, 'files' ),
		);
	}

	/**
	 * Builds the data of the `core-files-changed` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$count    = max( 0, (int) ( $facts['total'] ?? 0 ) );
		$version  = (string) ( $facts['version'] ?? '' );
		$finished = ReportFacts::timestamp( $facts['completed_at'] ?? null );
		$files    = self::file_rows( $facts );
		$summary  = array( array( __( 'Changed files', 'durabl' ), ReportFormat::number( $count ) ) );
		if ( $finished > 0 ) {
			$summary[] = array( __( 'Scan completed', 'durabl' ), ReportFormat::datetime( $finished ) );
		}

		$note = '';
		if ( array() !== $files && $count > count( $files ) ) {
			$note = sprintf(
				/* translators: 1: number of files listed, 2: number of changed files. */
				__( 'Showing %1$s of %2$s changed files. The scan results list them all.', 'durabl' ),
				ReportFormat::number( count( $files ) ),
				ReportFormat::number( $count )
			);
		}

		return array(
			'subject'       => sprintf(
				/* translators: 1: the site's host, 2: number of changed core files. */
				_n( '[%1$s] Changes detected in %2$s WordPress core file', '[%1$s] Changes detected in %2$s WordPress core files', $count, 'durabl' ),
				ReportLinks::host(),
				ReportFormat::number( $count )
			),
			'heading'       => __( 'Changes found in WordPress core files', 'durabl' ),
			'intro'         => self::intro( $count, $version ),
			'footer_reason' => ReportLinks::footer(),
			'summary'       => $summary,
			'files'         => $files,
			'files_note'    => $note,
			'review_url'    => ReportLinks::page( ReportLinks::SCAN ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	private static function intro( int $count, string $version ): string {
		if ( '' !== $version ) {
			return sprintf(
				/* translators: 1: number of files, 2: the site's host, 3: WordPress version. */
				_n(
					'%1$s file in the WordPress installation on %2$s doesn’t match the official copy of WordPress %3$s. Unexpected changes to core files are a common sign of a compromised site',
					'%1$s files in the WordPress installation on %2$s don’t match the official copies of WordPress %3$s. Unexpected changes to core files are a common sign of a compromised site',
					$count,
					'durabl'
				),
				ReportFormat::number( $count ),
				ReportLinks::host(),
				$version
			);
		}

		return sprintf(
			/* translators: 1: number of files, 2: the site's host. */
			_n(
				'%1$s file in the WordPress installation on %2$s doesn’t match the official WordPress release. Unexpected changes to core files are a common sign of a compromised site',
				'%1$s files in the WordPress installation on %2$s don’t match the official WordPress release. Unexpected changes to core files are a common sign of a compromised site',
				$count,
				'durabl'
			),
			ReportFormat::number( $count ),
			ReportLinks::host()
		);
	}

	/**
	 * The bounded table rows of the changed files.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<int,array<int,mixed>>
	 */
	private static function file_rows( array $facts ): array {
		$rows = array();
		foreach ( array_slice( ReportFacts::rows( $facts, 'files' ), 0, self::MAX_ROWS ) as $file ) {
			$path     = (string) ( $file['path'] ?? '' );
			$severity = (string) ( $file['severity'] ?? '' );
			if ( '' === $path || ! in_array( $severity, ScanIssue::SEVERITIES, true ) ) {
				continue;
			}

			$kind   = (string) ( $file['kind'] ?? 'modified' );
			$detail = array();
			if ( 'missing' !== $kind ) {
				if ( isset( $file['size'] ) ) {
					$detail[] = ReportFormat::bytes( max( 0, (int) $file['size'] ) );
				}
				$modified = ReportFacts::timestamp( $file['modified'] ?? null );
				if ( $modified > 0 ) {
					$detail[] = sprintf(
						/* translators: %s: the time the file was last modified, such as "Nov 8, 2026, 21:47 UTC". */
						__( 'Modified %s', 'durabl' ),
						ReportFormat::datetime( $modified )
					);
				}
			}

			$rows[] = array(
				array(
					'text'  => self::severity_label( $severity ),
					'badge' => $severity,
				),
				array(
					'text'      => self::kind_label( $kind ) . ': ' . $path,
					'secondary' => implode( ' · ', $detail ),
				),
			);
		}

		return $rows;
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

	private static function kind_label( string $kind ): string {
		$labels = array(
			'modified'   => __( 'Unexpected change', 'durabl' ),
			'missing'    => __( 'Missing file', 'durabl' ),
			'unverified' => __( 'Not verified, too large', 'durabl' ),
			'unknown'    => __( 'Unrecognized file', 'durabl' ),
		);

		return $labels[ $kind ] ?? $labels['modified'];
	}
}
