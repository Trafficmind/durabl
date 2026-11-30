<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * "Your server’s IP address was added to a blocklist": the `scan.ip_blocklisted`
 * event's data for the `ip-blocklisted` email template.
 */
final class IpBlocklistedReport {

	/** The most providers one alert lists. */
	public const MAX_ROWS = 50;

	/** The statuses a provider's answer can have. */
	private const STATUSES = array( 'listed', 'clean', 'unchecked' );

	/**
	 * Swatch background and text colour of a provider, picked by `crc32( name ) & 7`.
	 * The panel's `wpBlocklistSwatches` is the same list in the same order.
	 */
	private const SWATCHES = array(
		array( '#FFC700', '#242528' ),
		array( '#FF4B00', '#FFFFFF' ),
		array( '#242528', '#FFFFFF' ),
		array( '#0061FF', '#FFFFFF' ),
		array( '#0094B5', '#FFFFFF' ),
		array( '#FF9B00', '#242528' ),
		array( '#8292A6', '#FFFFFF' ),
		array( '#673AB7', '#FFFFFF' ),
	);

	/**
	 * Reads the event's data into the alert's facts.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		$lists = array_values(
			array_filter(
				(array) ( $data['blocklists'] ?? array() ),
				static function ( $name ): bool {
					return is_string( $name ) && '' !== $name;
				}
			)
		);

		$checks = array();
		foreach ( ReportFacts::rows( $data, 'checks' ) as $check ) {
			$name   = (string) ( $check['name'] ?? '' );
			$status = (string) ( $check['status'] ?? '' );
			if ( '' !== $name && in_array( $status, self::STATUSES, true ) ) {
				$checks[] = array(
					'name'   => $name,
					'status' => $status,
				);
			}
		}

		return array(
			'ip'           => (string) ( $data['server_ip'] ?? '' ),
			'blocklists'   => $lists,
			'checks'       => $checks,
			'completed_at' => ReportFacts::from_mysql( $data['scanned_at'] ?? '' ),
		);
	}

	/**
	 * Builds the data of the `ip-blocklisted` email template.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$lists     = array_values( array_map( 'strval', (array) ( $facts['blocklists'] ?? array() ) ) );
		$listed_on = implode( ', ', $lists );
		$ip        = (string) ( $facts['ip'] ?? '' );
		$finished  = ReportFacts::timestamp( $facts['completed_at'] ?? null );

		$summary = array();
		if ( '' !== $ip ) {
			$summary[] = array( __( 'IP address', 'durabl' ), $ip );
		}
		$summary[] = array( __( 'Listed on', 'durabl' ), $listed_on );
		if ( $finished > 0 ) {
			$summary[] = array( __( 'Scan completed', 'durabl' ), ReportFormat::datetime( $finished ) );
		}

		$checks = array();
		foreach ( array_slice( ReportFacts::rows( $facts, 'checks' ), 0, self::MAX_ROWS ) as $check ) {
			$name                       = (string) ( $check['name'] ?? '' );
			list( $background, $color ) = self::swatch( $name );
			$checks[]                   = array(
				'name'       => $name,
				'initials'   => self::initials( $name ),
				'background' => $background,
				'color'      => $color,
				'status'     => (string) ( $check['status'] ?? '' ),
			);
		}

		return array(
			'subject'        => self::subject( $lists ),
			'heading'        => __( 'Your server’s IP address was added to a blocklist', 'durabl' ),
			'intro'          => sprintf(
				/* translators: 1: the blocklists' names, comma-separated, 2: the site's host name. */
				_n(
					'%1$s now lists the IP address %2$s is hosted on. If your site’s emails are sent from this server, mail providers that use this list may reject them or mark them as spam',
					'%1$s now list the IP address %2$s is hosted on. If your site’s emails are sent from this server, mail providers that use these lists may reject them or mark them as spam',
					max( 1, count( $lists ) ),
					'durabl'
				),
				$listed_on,
				ReportLinks::host()
			),
			'footer_reason'  => ReportLinks::footer(),
			'summary'        => $summary,
			'checks'         => $checks,
			'reputation_url' => ReportLinks::page( ReportLinks::SCAN ),
			'manage_url'     => ReportLinks::notifications(),
		);
	}

	/**
	 * The subject: the first blocklist by name and how many more list the address.
	 *
	 * @param string[] $lists The blocklists' names.
	 */
	private static function subject( array $lists ): string {
		$first = ReportFormat::subject_name( (string) ( $lists[0] ?? '' ) );
		$more  = count( $lists ) - 1;
		if ( $more > 0 ) {
			/* translators: 1: the site's host, 2: the first blocklist's name, 3: number of other blocklists. */
			return sprintf( __( '[%1$s] Server IP address listed on %2$s and %3$s more', 'durabl' ), ReportLinks::host(), $first, ReportFormat::number( $more ) );
		}

		/* translators: 1: the site's host, 2: the blocklist's name. */
		return sprintf( __( '[%1$s] Server IP address listed on %2$s', 'durabl' ), ReportLinks::host(), $first );
	}

	/**
	 * The provider's swatch letters: the first letters of its first two words, or the first two letters of a
	 * one-word name.
	 */
	private static function initials( string $name ): string {
		$words = preg_split( '/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || array() === $words ) {
			return '';
		}
		$initials = count( $words ) > 1
			? mb_substr( $words[0], 0, 1 ) . mb_substr( $words[1], 0, 1 )
			: mb_substr( $words[0], 0, 2 );

		return mb_strtoupper( $initials );
	}

	/**
	 * The provider's swatch colours, the same for a name on every email.
	 *
	 * @return array{0:string,1:string} Background and text colour.
	 */
	private static function swatch( string $name ): array {
		return self::SWATCHES[ crc32( $name ) & 7 ];
	}
}
