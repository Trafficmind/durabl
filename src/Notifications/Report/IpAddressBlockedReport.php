<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\RequestLog\RequestLogType;

defined( 'ABSPATH' ) || exit;

/**
 * "IP address blocked": the `firewall.ip_blocked` event's data for the `ip-rule-blocked` email
 * template. {@see self::facts()} reads the event's `data`, {@see self::template()} words it.
 */
final class IpAddressBlockedReport {

	/**
	 * The facts of the alert from the `firewall.ip_blocked` event's data.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		$ip = (string) ( $data['ip'] ?? '' );

		return array(
			'ip'       => $ip,
			'network'  => (string) ( $data['network'] ?? '' ),
			'country'  => strtoupper( (string) ( $data['country'] ?? '' ) ),
			'location' => ReportFormat::location( (string) ( $data['country'] ?? '' ), (string) ( $data['city'] ?? '' ), (string) ( $data['region'] ?? '' ) ),
			'layer'    => (string) ( $data['layer'] ?? '' ),
			'rule'     => (string) ( $data['rule'] ?? '' ),
			'duration' => max( 0, (int) ( $data['duration'] ?? 0 ) ),
			'browser'  => (string) ( $data['browser'] ?? '' ),
			'os'       => (string) ( $data['os'] ?? '' ),
			'requests' => self::requests_of( $data ),
		);
	}

	/**
	 * The latest requests of the address (`requests`, paths only, D8); without them the request
	 * that got the address blocked, as the event names it.
	 *
	 * @param array<string,mixed> $data
	 * @return array<int,array<string,mixed>>
	 */
	private static function requests_of( array $data ): array {
		$requests = array();
		foreach ( is_array( $data['requests'] ?? null ) ? $data['requests'] : array() as $row ) {
			if ( ! is_array( $row ) || '' === (string) ( $row['path'] ?? '' ) ) {
				continue;
			}
			$requests[] = array(
				'at'     => (string) ( $row['at'] ?? '' ),
				'method' => (string) ( $row['method'] ?? '' ),
				'path'   => (string) $row['path'],
				'status' => is_int( $row['status'] ?? null ) ? $row['status'] : 0,
			);
		}
		if ( array() !== $requests || '' === (string) ( $data['path'] ?? '' ) ) {
			return $requests;
		}

		return array(
			array(
				'at'     => (string) ( $data['occurred_at'] ?? '' ),
				'method' => '',
				'path'   => (string) $data['path'],
				'status' => 0,
			),
		);
	}

	/**
	 * Builds the data of the `ip-rule-blocked` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$ip       = (string) ( $facts['ip'] ?? '' );
		$network  = (string) ( $facts['network'] ?? '' );
		$location = (string) ( $facts['location'] ?? '' );
		$duration = (int) ( $facts['duration'] ?? 0 );

		$summary = array( array( __( 'IP address', 'durabl' ), $ip ) );
		if ( '' !== $network ) {
			$summary[] = array( __( 'Network', 'durabl' ), $network );
		}
		if ( '' !== $location ) {
			$summary[] = array(
				__( 'Location', 'durabl' ),
				array(
					'text' => $location,
					'flag' => (string) ( $facts['country'] ?? '' ),
				),
			);
		}
		$requests = ReportFacts::rows( $facts, 'requests' );
		$status   = array() !== array_filter(
			$requests,
			static function ( array $row ): bool {
				return (int) ( $row['status'] ?? 0 ) > 0;
			}
		);

		$summary[] = array( __( 'Rule', 'durabl' ), self::rule( (string) ( $facts['rule'] ?? '' ), (string) ( $facts['layer'] ?? '' ) ) );
		$device    = ReportFormat::device( (string) ( $facts['browser'] ?? '' ), (string) ( $facts['os'] ?? '' ) );
		if ( '' !== $device ) {
			$summary[] = array( __( 'User agent', 'durabl' ), $device );
		}
		if ( $duration > 0 ) {
			$summary[] = array( __( 'Duration', 'durabl' ), ReportFormat::duration( $duration ) );
		}

		return array(
			'subject'         => sprintf(
				/* translators: 1: the site's host, 2: the blocked IP address. */
				__( '[%1$s] Firewall blocked IP address %2$s', 'durabl' ),
				ReportLinks::host(),
				$ip
			),
			'heading'         => __( 'IP address blocked', 'durabl' ),
			'intro'           => __( 'Requests from this IP address have been blocked in accordance with your firewall rules', 'durabl' ),
			'footer_reason'   => ReportLinks::footer(),
			'summary'         => $summary,
			'requests'        => array_map(
				static function ( array $row ) use ( $status ): array {
					return self::request_row( $row, $status );
				},
				$requests
			),
			'requests_status' => $status,
			'requests_url'    => ReportLinks::page( ReportLinks::TOOLS, 'live-traffic' ),
			'blocked_ips_url' => ReportLinks::page( ReportLinks::WAF, 'advanced' ),
			'manage_url'      => ReportLinks::notifications(),
		);
	}

	/** "{layer} · {rule name}", or the layer alone without a name; a rate limit when no layer is known. */
	private static function rule( string $name, string $layer_type = '' ): string {
		$layer = ReportFormat::block_reason( '' !== $layer_type ? $layer_type : RequestLogType::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT );

		return '' !== $name ? $layer . ' · ' . $name : $layer;
	}

	/**
	 * One row of the recent requests table: time, "GET /path" (the path alone without a method)
	 * and, when the table has the column, the status ('' when not known).
	 *
	 * @param array<string,mixed> $row    A request of the facts.
	 * @param bool                $status Whether the table has the Status column.
	 * @return string[]
	 */
	private static function request_row( array $row, bool $status ): array {
		$timestamp = ReportFacts::timestamp( $row['at'] ?? null );
		$method    = (string) ( $row['method'] ?? '' );
		$path      = (string) ( $row['path'] ?? '' );

		$cells = array(
			$timestamp > 0 ? ReportFormat::short_datetime( $timestamp ) : '',
			'' !== $method ? $method . ' ' . $path : $path,
		);
		if ( $status ) {
			$code    = (int) ( $row['status'] ?? 0 );
			$cells[] = $code > 0 ? (string) $code : '';
		}

		return $cells;
	}
}
