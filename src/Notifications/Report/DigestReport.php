<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Notifications\Events\EventCatalogue;

defined( 'ABSPATH' ) || exit;

/**
 * "Alerts over the hourly limit": the `digest.batched` summary's data for the
 * `digest-batched` email template.
 */
final class DigestReport {

	/**
	 * Reads the summary's data into its facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		$counts = array();
		foreach ( ReportFacts::rows( $data, 'counts' ) as $row ) {
			$event = (string) ( $row['event'] ?? '' );
			if ( self::batched( $event ) ) {
				$counts[] = array(
					'event' => $event,
					'count' => max( 0, (int) ( $row['count'] ?? 0 ) ),
				);
			}
		}

		$items = array();
		foreach ( ReportFacts::rows( $data, 'items' ) as $row ) {
			$event = (string) ( $row['event'] ?? '' );
			if ( self::batched( $event ) ) {
				$items[] = array(
					'event' => $event,
					'ip'    => (string) ( $row['ip'] ?? '' ),
					'at'    => ReportFacts::from_mysql( $row['occurred_at'] ?? '' ),
				);
			}
		}

		return array(
			'start'  => ReportFacts::from_mysql( $data['period_start'] ?? '' ),
			'end'    => ReportFacts::from_mysql( $data['period_end'] ?? '' ),
			'total'  => max( 0, (int) ( $data['total'] ?? 0 ) ),
			'counts' => $counts,
			'items'  => $items,
		);
	}

	/**
	 * Builds the data of the `digest-batched` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$host   = ReportLinks::host();
		$total  = (int) ( $facts['total'] ?? 0 );
		$start  = ReportFacts::timestamp( $facts['start'] ?? null );
		$end    = ReportFacts::timestamp( $facts['end'] ?? null );
		$counts = ReportFacts::rows( $facts, 'counts' );
		$items  = ReportFacts::rows( $facts, 'items' );
		$events = array_column( $counts, 'event' );

		$summary = array_map(
			static function ( array $row ): array {
				return array( self::title( (string) $row['event'] ), ReportFormat::number( (int) $row['count'] ) );
			},
			$counts
		);
		$alerts  = array_map(
			static function ( array $row ): array {
				$at = ReportFacts::timestamp( $row['at'] ?? null );

				return array(
					$at > 0 ? ReportFormat::short_datetime( $at ) : '',
					self::title( (string) $row['event'] ),
					(string) $row['ip'],
				);
			},
			$items
		);

		$note = '';
		if ( $total > count( $items ) && array() !== $items ) {
			$note = sprintf(
				/* translators: 1: number of alerts listed, 2: number of alerts in the summary. */
				__( 'Showing %1$s of %2$s alerts', 'durabl' ),
				ReportFormat::number( count( $items ) ),
				ReportFormat::number( $total )
			);
		}

		$intro = $start > 0 && $end > 0
			? sprintf(
				/* translators: 1: the first alert's time, 2: the time the summary was sent. */
				__( 'These alerts went over the hourly limit for their type between %1$s and %2$s, so Durabl sent them together', 'durabl' ),
				ReportFormat::datetime( $start ),
				ReportFormat::datetime( $end )
			)
			: __( 'These alerts went over the hourly limit for their type, so Durabl sent them together', 'durabl' );

		return array(
			'subject'       => sprintf(
				/* translators: 1: the site's host, 2: number of alerts. */
				_n( '[%1$s] %2$s alert over the hourly limit', '[%1$s] %2$s alerts over the hourly limit', $total, 'durabl' ),
				$host,
				ReportFormat::number( $total )
			),
			'heading'       => __( 'Alerts over the hourly limit', 'durabl' ),
			'intro'         => $intro,
			'footer_reason' => ReportLinks::footer(),
			'summary'       => $summary,
			'alerts'        => $alerts,
			'note'          => $note,
			'blocked_url'   => in_array( EventCatalogue::FIREWALL_IP_BLOCKED, $events, true ) ? ReportLinks::page( ReportLinks::WAF, 'advanced' ) : '',
			'lockouts_url'  => in_array( EventCatalogue::LOGIN_IP_LOCKED_OUT, $events, true ) ? ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'activity' ) : '',
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	private static function batched( string $event ): bool {
		return EventCatalogue::FIREWALL_IP_BLOCKED === $event || EventCatalogue::LOGIN_IP_LOCKED_OUT === $event;
	}

	/** The alert's name as the settings page shows it. */
	private static function title( string $event ): string {
		return EventCatalogue::texts( $event )[0];
	}
}
