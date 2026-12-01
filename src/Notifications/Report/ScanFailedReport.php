<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * "Your scheduled scan didn’t finish": the `scan.failed` event's data for the
 * `scan-failed` email template.
 */
final class ScanFailedReport {

	/**
	 * Reads the event's data into the alert's facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'reason'     => 'time_limit' === ( $data['reason'] ?? '' ) ? 'time_limit' : 'internal_error',
			'scanned_at' => ReportFacts::from_mysql( $data['scanned_at'] ?? '' ),
		);
	}

	/**
	 * Builds the data of the `scan-failed` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$scanned_at = ReportFacts::timestamp( $facts['scanned_at'] ?? null );

		return array(
			'subject'       => sprintf(
				/* translators: %s: the site's host. */
				__( '[%s] Scheduled security scan could not be completed', 'durabl' ),
				ReportLinks::host()
			),
			'heading'       => __( 'Your scheduled scan didn’t finish', 'durabl' ),
			'intro'         => __( 'The scheduled security scan could not be completed. Run a new scan to obtain complete results', 'durabl' ),
			'footer_reason' => ReportLinks::footer(),
			'requested_at'  => $scanned_at > 0 ? ReportFormat::datetime( $scanned_at ) : '',
			'reason'        => self::reason( (string) ( $facts['reason'] ?? '' ) ),
			'settings_url'  => ReportLinks::page( ReportLinks::SCAN, 'settings' ),
			'scan_url'      => ReportLinks::page( ReportLinks::SCAN ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	private static function reason( string $reason ): string {
		return 'time_limit' === $reason
			? __( 'The scan exceeded the configured time limit', 'durabl' )
			: __( 'The scan stopped because of an internal error', 'durabl' );
	}
}
