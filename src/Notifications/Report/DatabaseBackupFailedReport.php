<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * "Your database backup failed": the `site.backup_failed` event's data for the
 * `backup-failed` email template. {@see self::facts()} reads the event's `data`,
 * {@see self::template()} words it.
 */
final class DatabaseBackupFailedReport {

	/**
	 * The facts of the alert from the `site.backup_failed` event's data.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'failed_at'    => ReportFacts::from_mysql( $data['occurred_at'] ?? '' ),
			'reason'       => (string) ( $data['reason'] ?? '' ),
			'last_success' => ReportFacts::from_mysql( $data['last_success'] ?? '' ),
		);
	}

	/**
	 * Builds the data of the `backup-failed` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$host = ReportLinks::host();
		$at   = ReportFacts::timestamp( $facts['failed_at'] ?? null );
		$last = ReportFacts::timestamp( $facts['last_success'] ?? null );

		return array(
			'subject'       => sprintf(
				/* translators: %s: the site's host. */
				__( '[%s] Database backup failed', 'durabl' ),
				$host
			),
			'heading'       => __( 'Your database backup failed', 'durabl' ),
			'intro'         => sprintf(
				/* translators: %s: the site's host. */
				__( 'The scheduled backup of %s didn’t finish', 'durabl' ),
				$host
			),
			'footer_reason' => ReportLinks::footer(),
			'failed_at'     => $at > 0 ? ReportFormat::datetime( $at ) : '',
			'reason'        => self::reason( (string) ( $facts['reason'] ?? '' ) ),
			'last_success'  => $last > 0 ? ReportFormat::datetime( $last ) : __( 'None yet', 'durabl' ),
			'settings_url'  => ReportLinks::page( ReportLinks::TOOLS, 'database' ),
			'backup_url'    => ReportLinks::page( ReportLinks::TOOLS, 'database' ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	/**
	 * The sentence of a reason code; an unknown or missing code reads as an unexpected stop.
	 *
	 * @param string $code The event's `reason`.
	 */
	private static function reason( string $code ): string {
		switch ( $code ) {
			case 'disk_full':
				return __( 'The backup file could not be written. The disk may be full.', 'durabl' );
			case 'write_failed':
				return __( 'The backup file could not be written or saved.', 'durabl' );
			case 'stalled':
				return __( 'The backup stopped making progress. The server may be ending each step before it finishes.', 'durabl' );
			case 'cron_not_running':
				return __( 'The backup made no progress for hours and was stopped. Check that WP-Cron runs on this site.', 'durabl' );
			default:
				return __( 'The backup stopped unexpectedly.', 'durabl' );
		}
	}
}
