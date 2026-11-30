<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * "Durabl was updated": the `site.plugin_updated` event's data for the
 * `plugin-updated` email template.
 */
final class PluginUpdatedReport {

	/**
	 * Reads the event's data into the alert's facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'from' => (string) ( $data['from_version'] ?? '' ),
			'to'   => (string) ( $data['to_version'] ?? '' ),
			'at'   => ReportFacts::from_mysql( $data['occurred_at'] ?? '' ),
		);
	}

	/**
	 * Builds the data of the `plugin-updated` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$host = ReportLinks::host();
		$from = (string) ( $facts['from'] ?? '' );
		$to   = (string) ( $facts['to'] ?? '' );
		$at   = ReportFacts::timestamp( $facts['at'] ?? null );

		$details = array();
		if ( '' !== $from ) {
			$details[] = array( __( 'Previous version', 'durabl' ), $from );
		}
		$details[] = array( __( 'New version', 'durabl' ), $to );
		if ( $at > 0 ) {
			$details[] = array( __( 'Time', 'durabl' ), ReportFormat::datetime( $at ) );
		}

		return array(
			'subject'       => sprintf(
				/* translators: 1: the site's host, 2: the new Durabl version. */
				__( '[%1$s] Durabl updated to version %2$s', 'durabl' ),
				$host,
				$to
			),
			'heading'       => sprintf(
				/* translators: %s: the new Durabl version. */
				__( 'Durabl was updated to %s', 'durabl' ),
				$to
			),
			'intro'         => sprintf(
				/* translators: %s: the site's host. */
				__( 'Durabl on %s was updated', 'durabl' ),
				$host
			),
			'footer_reason' => ReportLinks::footer(),
			'details'       => $details,
			'changelog_url' => ReportLinks::admin( 'plugin-install.php?tab=plugin-information&plugin=durabl&section=changelog' ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}
}
