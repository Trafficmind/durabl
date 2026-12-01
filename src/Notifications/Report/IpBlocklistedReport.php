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
	 * Swatch background and text colour of the providers the design draws, by lower-case name.
	 * The panel's `wpBlocklistProviderSwatches` is the same list.
	 */
	private const PROVIDER_SWATCHES = array(
		'sorbs'        => array( '#E02C2B', '#FFFFFF' ),
		'mailspike'    => array( '#FF4B00', '#FFFFFF' ),
		'dronebl'      => array( '#242528', '#FFFFFF' ),
		'abuseipdb'    => array( '#0061FF', '#FFFFFF' ),
		'bitwire'      => array( '#0094B5', '#FFFFFF' ),
		'blocklist'    => array( '#FF9B00', '#242528' ),
		'dshield'      => array( '#8292A6', '#FFFFFF' ),
		'firehol'      => array( '#673AB7', '#FFFFFF' ),
		'spamhaus zen' => array( '#FFC700', '#242528' ),
	);

	/**
	 * Swatch background and text colour of any other provider, picked by `crc32( name ) & 7`.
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
	 * Swatch letters of a provider whose name does not show its two parts by letter case.
	 * The panel's `wpBlocklistInitialsByName` is the same list.
	 */
	private const INITIALS = array(
		'Mailspike' => 'MS',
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

		$summary = array();
		if ( '' !== $ip ) {
			$summary[] = array( __( 'IP address', 'durabl' ), $ip );
		}
		$summary[] = array( _n( 'Blocklist', 'Blocklists', max( 1, count( $lists ) ), 'durabl' ), $listed_on );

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
			'intro'          => __( 'Your server IP address has been added to a blocklist. Outgoing emails may be rejected or classified as spam', 'durabl' ),
			'footer_reason'  => ReportLinks::footer(),
			'summary'        => $summary,
			'checks'         => $checks,
			'reputation_url' => ReportLinks::page( ReportLinks::SCAN ),
			// TODO(backend): "Removal instructions" needs the URL of the removal guide for the listed blocklist (or a help
			// article of Durabl); until then it opens the scan screen, as "View IP reputation" does.
			'removal_url'    => ReportLinks::page( ReportLinks::SCAN ),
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
	 * The provider's swatch letters, from its first word: the first letter and the next capital letter
	 * ("DroneBL" is DB), else the first two letters ("Spamhaus ZEN" is SP). A name whose two parts the
	 * letter case does not show is listed in {@see self::INITIALS}.
	 */
	private static function initials( string $name ): string {
		if ( isset( self::INITIALS[ $name ] ) ) {
			return self::INITIALS[ $name ];
		}
		$words = preg_split( '/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || array() === $words ) {
			return '';
		}
		$word     = $words[0];
		$rest     = mb_substr( $word, 1 );
		$initials = 1 === preg_match( '/\p{Lu}/u', $rest, $capital )
			? mb_substr( $word, 0, 1 ) . $capital[0]
			: mb_substr( $word, 0, 2 );

		return mb_strtoupper( $initials );
	}

	/**
	 * The provider's swatch colours, the same for a name on every email: the design's colour for a known
	 * provider, else one picked from the name.
	 *
	 * @return array{0:string,1:string} Background and text colour.
	 */
	private static function swatch( string $name ): array {
		$key = strtolower( trim( $name ) );
		if ( isset( self::PROVIDER_SWATCHES[ $key ] ) ) {
			return self::PROVIDER_SWATCHES[ $key ];
		}

		return self::SWATCHES[ crc32( $name ) & 7 ];
	}
}
