<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * "Durabl was deactivated": the `site.plugin_deactivated` event's data for the
 * `plugin-deactivated` email template.
 */
final class PluginDeactivatedReport {

	/**
	 * Reads the event's data into the alert's facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return array(
			'actor'        => (string) ( $data['actor'] ?? '' ),
			'actor_name'   => (string) ( $data['actor_name'] ?? '' ),
			'ip'           => (string) ( $data['ip'] ?? '' ),
			'network_wide' => ! empty( $data['network_wide'] ),
			'cli'          => ! empty( $data['cli'] ),
			'at'           => ReportFacts::from_mysql( $data['occurred_at'] ?? '' ),
		);
	}

	/**
	 * Builds the data of the `plugin-deactivated` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$login = (string) ( $facts['actor'] ?? '' );
		$name  = (string) ( $facts['actor_name'] ?? '' );
		$ip    = (string) ( $facts['ip'] ?? '' );
		$at    = ReportFacts::timestamp( $facts['at'] ?? null );

		$summary = array();
		if ( '' !== $login ) {
			$summary[] = array( __( 'Deactivated by', 'durabl' ), '' === $name || $name === $login ? $login : $login . ' · ' . $name );
		}
		if ( $at > 0 ) {
			$summary[] = array( __( 'Time', 'durabl' ), ReportFormat::datetime( $at ) );
		}
		if ( '' !== $ip ) {
			$summary[] = array( __( 'IP address', 'durabl' ), $ip );
		}

		if ( '' !== $login ) {
			/* translators: 1: the site's host, 2: the username of who deactivated Durabl. */
			$subject = sprintf( __( '[%1$s] Durabl deactivated by %2$s', 'durabl' ), ReportLinks::host(), ReportFormat::subject_name( $login ) );
		} elseif ( ! empty( $facts['cli'] ) ) {
			/* translators: %s: the site's host. */
			$subject = sprintf( __( '[%s] Durabl deactivated from the command line', 'durabl' ), ReportLinks::host() );
		} else {
			/* translators: %s: the site's host. */
			$subject = sprintf( __( '[%s] Durabl deactivated', 'durabl' ), ReportLinks::host() );
		}

		$intro = empty( $facts['network_wide'] )
			? sprintf(
				/* translators: %s: the site's host name. */
				__( 'The Durabl plugin on %s was deactivated. The firewall, scans and sign-in protection are no longer running', 'durabl' ),
				ReportLinks::host()
			)
			: sprintf(
				/* translators: %s: the network's host name. */
				__( 'The Durabl plugin was deactivated for the whole network on %s. The firewall, scans and sign-in protection are no longer running on any of its sites', 'durabl' ),
				ReportLinks::host()
			);

		return array(
			'subject'       => $subject,
			'heading'       => __( 'Durabl was deactivated', 'durabl' ),
			'intro'         => $intro,
			'footer_reason' => ReportLinks::footer(),
			'summary'       => $summary,
			'plugins_url'   => ReportLinks::admin( 'plugins.php' ),
			'manage_url'    => ReportLinks::notifications(),
		);
	}
}
