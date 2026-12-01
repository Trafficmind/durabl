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
			'location' => ReportFormat::country( (string) ( $data['country'] ?? '' ) ),
			'layer'    => (string) ( $data['layer'] ?? '' ),
			'rule'     => (string) ( $data['rule'] ?? '' ),
			'duration' => max( 0, (int) ( $data['duration'] ?? 0 ) ),
			// The event names the request that got the address blocked (path only, D8), as the panel's copy does.
			'requests' => '' !== (string) ( $data['path'] ?? '' ) ? array(
				array(
					'at'   => (string) ( $data['occurred_at'] ?? '' ),
					'path' => (string) $data['path'],
				),
			) : array(),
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
		$summary[] = array( __( 'Rule', 'durabl' ), self::rule( (string) ( $facts['rule'] ?? '' ), (string) ( $facts['layer'] ?? '' ) ) );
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
				static function ( array $row ): array {
					return self::request_row( $row );
				},
				ReportFacts::rows( $facts, 'requests' )
			),
			'requests_url'    => ReportLinks::page( ReportLinks::TOOLS, 'live-traffic' ),
			'blocked_ips_url' => ReportLinks::page( ReportLinks::WAF, 'advanced' ),
			// TODO(backend): "Unblock IP address" needs an action that removes this address's block (a signed, nonce-checked
			// link or a deep link to the rule); until then it opens the same screen, where the block is removed by hand.
			'unblock_url'     => ReportLinks::page( ReportLinks::WAF, 'advanced' ),
			'manage_url'      => ReportLinks::notifications(),
		);
	}

	/** "{layer} · {rule name}", or the layer alone without a name; a rate limit when no layer is known. */
	private static function rule( string $name, string $layer_type = '' ): string {
		$layer = ReportFormat::block_reason( '' !== $layer_type ? $layer_type : RequestLogType::SYSTEM_TYPE_BLOCK_BY_RATE_LIMIT );

		return '' !== $name ? $layer . ' · ' . $name : $layer;
	}

	/**
	 * One row of the recent requests table: time and path.
	 *
	 * @param array<string,mixed> $row A request of the facts.
	 * @return string[]
	 */
	private static function request_row( array $row ): array {
		$timestamp = ReportFacts::timestamp( $row['at'] ?? null );

		return array(
			$timestamp > 0 ? ReportFormat::short_datetime( $timestamp ) : '',
			(string) ( $row['path'] ?? '' ),
		);
	}
}
