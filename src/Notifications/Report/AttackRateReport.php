<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * The attack-rate alert: the `firewall.attack_threshold` event's data for the
 * `attack-rate` email template. {@see self::facts()} reads the event's `data`,
 * {@see self::template()} words it.
 */
final class AttackRateReport {

	/**
	 * The facts of the alert from the `firewall.attack_threshold` event's data.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		$minutes = max( 0, (int) ( $data['window_minutes'] ?? 0 ) );
		$end     = ReportFacts::timestamp( ( $data['occurred_at'] ?? '' ) . ' UTC' );
		$layers  = array();
		foreach ( ReportFacts::rows( $data, 'top_layers' ) as $row ) {
			$layers[] = array(
				'type'     => (string) ( $row['layer'] ?? '' ),
				'requests' => (int) ( $row['count'] ?? 0 ),
			);
		}
		$ips = array();
		foreach ( ReportFacts::rows( $data, 'top_ips' ) as $row ) {
			$ips[] = array(
				'ip'           => (string) ( $row['ip'] ?? '' ),
				'country_code' => strtoupper( (string) ( $row['country'] ?? '' ) ),
				'country'      => '' !== (string) ( $row['country'] ?? '' ) ? ReportFormat::country( (string) $row['country'] ) : __( 'Unknown', 'durabl' ),
				'requests'     => (int) ( $row['count'] ?? 0 ),
			);
		}

		return array(
			'window_start'      => ReportFacts::time( $end - $minutes * MINUTE_IN_SECONDS ),
			'window_end'        => ReportFacts::time( $end ),
			'threshold'         => max( 0, (int) ( $data['threshold'] ?? 0 ) ),
			'window_minutes'    => $minutes,
			'blocked'           => max( 0, (int) ( $data['attacks'] ?? 0 ) ),
			'source_ips'        => isset( $data['source_ips'] ) ? max( 0, (int) $data['source_ips'] ) : null,
			'countries'         => max( 0, (int) ( $data['countries'] ?? 0 ) ),
			'top_type'          => isset( $layers[0] ) ? $layers[0]['type'] : '',
			'top_type_requests' => isset( $layers[0] ) ? $layers[0]['requests'] : 0,
			'attack_types'      => $layers,
			'top_ips'           => $ips,
			'top_urls'          => ReportFacts::rows( $data, 'top_urls' ),
			'recent_blocked'    => ReportFacts::rows( $data, 'recent_blocked' ),
		);
	}

	/**
	 * Builds the data of the `attack-rate` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$host = ReportLinks::host();

		return array(
			'site'                => $host,
			'footer_reason'       => ReportLinks::footer(),
			'blocked'             => (int) ( $facts['blocked'] ?? 0 ),
			'window_start'        => ReportFormat::time( ReportFacts::timestamp( $facts['window_start'] ?? null ) ),
			'window_end'          => ReportFormat::time( ReportFacts::timestamp( $facts['window_end'] ?? null ) ),
			'threshold'           => (int) ( $facts['threshold'] ?? 0 ),
			'window_minutes'      => (int) ( $facts['window_minutes'] ?? 0 ),
			'source_ips'          => $facts['source_ips'] ?? null,
			'countries'           => (int) ( $facts['countries'] ?? 0 ),
			'top_type'            => '' !== (string) ( $facts['top_type'] ?? '' ) ? array(
				'name'     => ReportFormat::block_reason( (string) $facts['top_type'] ),
				'requests' => (int) ( $facts['top_type_requests'] ?? 0 ),
			) : array(),
			'attack_types'        => array_map(
				static function ( array $row ): array {
					return array(
						'type'     => ReportFormat::block_reason( (string) ( $row['type'] ?? '' ) ),
						'requests' => (int) ( $row['requests'] ?? 0 ),
					);
				},
				ReportFacts::rows( $facts, 'attack_types' )
			),
			'top_ips'             => ReportFacts::rows( $facts, 'top_ips' ),
			'top_urls'            => array_map(
				static function ( array $row ) use ( $host ): array {
					return array(
						'url'      => SecurityReportRows::url( $host, (string) ( $row['path'] ?? '' ) ),
						'requests' => (int) ( $row['count'] ?? 0 ),
					);
				},
				ReportFacts::rows( $facts, 'top_urls' )
			),
			'recent_requests'     => array_map(
				static function ( array $row ): array {
					return array(
						// The window is minutes long: the time alone, as the design draws it.
						'time'  => ReportFormat::time( ReportFacts::timestamp( $row['at'] ?? null ) ),
						'lines' => explode( "\n", SecurityReportRows::request_cell( $row ) ),
					);
				},
				ReportFacts::rows( $facts, 'recent_blocked' )
			),
			'settings_url'        => ReportLinks::notifications(),
			'events_url'          => ReportLinks::page( ReportLinks::WAF, 'events' ),
			'top_ips_url'         => ReportLinks::page( ReportLinks::ANALYTICS, 'security' ),
			'top_urls_url'        => ReportLinks::page( ReportLinks::ANALYTICS, 'security' ),
			'recent_requests_url' => ReportLinks::page( ReportLinks::TOOLS, 'live-traffic' ),
			'manage_url'          => ReportLinks::notifications(),
		);
	}
}
