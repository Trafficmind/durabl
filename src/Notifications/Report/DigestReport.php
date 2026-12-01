<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\NotificationSettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * "Hourly alert limit reached": the `digest.batched` summary's data for the
 * `digest-batched` email template.
 */
final class DigestReport {

	/** The alerts the table lists, newest first. */
	private const ALERTS = 10;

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
			// The limit that held the alerts back, when the event carries it; 0 when it does not. TODO(backend): the
			// `digest.batched` contract (shared with the panel, closed schema) has no such field yet. Add `alert_limit`
			// there and to `AlertDigest::data()` together, so a limit changed within the hour does not change the sentence.
			'limit'  => max( 0, (int) ( $data['alert_limit'] ?? 0 ) ),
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
		$host  = ReportLinks::host();
		$limit = (int) ( $facts['limit'] ?? 0 );
		if ( $limit < 1 ) {
			$limit = NotificationSettingsService::current_alert_limit_per_hour();
		}
		$total  = (int) ( $facts['total'] ?? 0 );
		$start  = ReportFacts::timestamp( $facts['start'] ?? null );
		$end    = ReportFacts::timestamp( $facts['end'] ?? null );
		$counts = ReportFacts::rows( $facts, 'counts' );
		$items  = ReportFacts::rows( $facts, 'items' );

		// Newest first, as the design lists them; the summary's counts give the rest.
		usort(
			$items,
			static function ( array $a, array $b ): int {
				return ReportFacts::timestamp( $b['at'] ?? null ) <=> ReportFacts::timestamp( $a['at'] ?? null );
			}
		);
		$items = array_slice( $items, 0, self::ALERTS );

		$summary = array();
		$period  = self::period( $start, $end );
		if ( '' !== $period ) {
			$summary[] = array( __( 'Period', 'durabl' ), $period );
		}
		foreach ( $counts as $row ) {
			$summary[] = array( self::count_label( (string) $row['event'] ), ReportFormat::number( (int) $row['count'] ) );
		}
		$alerts = array_map(
			static function ( array $row ): array {
				$at = ReportFacts::timestamp( $row['at'] ?? null );

				return array(
					$at > 0 ? ReportFormat::short_datetime( $at ) : '',
					self::event_label( (string) $row['event'] ),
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

		return array(
			'subject'       => sprintf(
				/* translators: 1: the site's host, 2: number of alerts. */
				_n( '[%1$s] %2$s alert over the hourly limit', '[%1$s] %2$s alerts over the hourly limit', $total, 'durabl' ),
				$host,
				ReportFormat::number( $total )
			),
			'heading'       => __( 'Hourly alert limit reached', 'durabl' ),
			'intro'         => sprintf(
				/* translators: %s: the configured number of security alerts per hour. */
				_n(
					'The configured limit of %s security alert per hour has been reached. A summary of additional security events is provided below',
					'The configured limit of %s security alerts per hour has been reached. A summary of additional security events is provided below',
					$limit,
					'durabl'
				),
				ReportFormat::number( $limit )
			),
			'footer_reason' => ReportLinks::report_footer(),
			'summary'       => $summary,
			'alerts'        => $alerts,
			'note'          => $note,
			'manage_url'    => ReportLinks::notifications(),
		);
	}

	/**
	 * The hour the summary covers: "Nov 10, 2026, 05:12–06:12 UTC", both dates when it spans midnight,
	 * '' without a valid period.
	 */
	private static function period( int $start, int $end ): string {
		if ( $start <= 0 || $end <= 0 ) {
			return '';
		}
		if ( gmdate( 'Y-m-d', $start ) === gmdate( 'Y-m-d', $end ) ) {
			return sprintf(
				/* translators: 1: date, 2: start time, 3: end time (UTC). */
				__( '%1$s, %2$s–%3$s UTC', 'durabl' ),
				ReportFormat::date( $start ),
				ReportFormat::time( $start ),
				ReportFormat::time( $end )
			);
		}

		return sprintf(
			/* translators: 1: start date, 2: start time, 3: end date, 4: end time (UTC). */
			__( '%1$s, %2$s – %3$s, %4$s UTC', 'durabl' ),
			ReportFormat::date( $start ),
			ReportFormat::time( $start ),
			ReportFormat::date( $end ),
			ReportFormat::time( $end )
		);
	}

	private static function batched( string $event ): bool {
		return EventCatalogue::FIREWALL_IP_BLOCKED === $event || EventCatalogue::LOGIN_IP_LOCKED_OUT === $event;
	}

	/** A summary row's label: what the alerts of the event counted. */
	private static function count_label( string $event ): string {
		return EventCatalogue::LOGIN_IP_LOCKED_OUT === $event ? __( 'IP addresses locked out', 'durabl' ) : __( 'IP addresses blocked', 'durabl' );
	}

	/** An alert's event in the table. */
	private static function event_label( string $event ): string {
		return EventCatalogue::LOGIN_IP_LOCKED_OUT === $event ? __( 'Locked out', 'durabl' ) : __( 'Blocked', 'durabl' );
	}
}
