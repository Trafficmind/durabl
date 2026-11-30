<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PlatformConnection;

defined( 'ABSPATH' ) || exit;

/**
 * The round trip from a probe in each visitor country to this blog's own server,
 * beside the round trip to the edge — both measured by the panel.
 *
 * Answered unavailable without a panel call while the installation is not
 * connected or the blog has no host; the plan, the CDN included, does not
 * matter. Behind the edge the panel pings the origin address the zone's DNS
 * record points the edge at.
 */
class SiteLatencyService {

	const MAX_COUNTRIES = 10;

	/** Packets one probe sends; a longer list from the panel is cut to it. */
	const MAX_REPLIES = 4;

	/** @var PlatformConnection */
	private $connection;

	public function __construct( PlatformConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * The round trips for this blog, from the panel.
	 *
	 * @param string[] $countries ISO 3166-1 alpha-2 codes, busiest first.
	 * @param bool     $refresh   Measure this blog's server again past the panel's cache;
	 *                            `refresh_limited` reports one the hourly budget refused.
	 * @return array{available:bool, pending:bool, countries:array<int, array<string, mixed>>, refresh_in:int, refresh_limited?:bool}
	 * @throws ApiException When the panel cannot be reached or refuses the read.
	 */
	public function for_countries( array $countries, bool $refresh = false ): array {
		if ( ! AccessGate::connected() ) {
			return self::answer( false, false, array() );
		}
		$countries = self::normalize_countries( $countries );
		$host      = self::host();
		if ( '' === $host ) {
			return self::answer( false, false, array() );
		}
		if ( array() === $countries ) {
			return self::answer( true, false, array() );
		}

		$payload = $this->connection->site_latency( $host, $countries, $refresh );
		$rows    = isset( $payload['countries'] ) && is_array( $payload['countries'] ) ? $payload['countries'] : array();

		$refresh_in = isset( $payload['refresh_in'] ) && is_numeric( $payload['refresh_in'] ) ? max( 0, (int) $payload['refresh_in'] ) : 0;

		$answer                    = self::answer( true, ! empty( $payload['pending'] ), self::rows( $rows ), $refresh_in );
		$answer['refresh_limited'] = $refresh && ! empty( $payload['refresh_limited'] );

		return $answer;
	}

	/**
	 * This blog's own host, lower-cased and without a trailing dot.
	 */
	private static function host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) ? rtrim( strtolower( $host ), '.' ) : '';
	}

	/**
	 * Upper-cased, de-duplicated ISO codes, at most MAX_COUNTRIES, in the given order.
	 *
	 * @param array<int, mixed> $countries
	 * @return string[]
	 */
	private static function normalize_countries( array $countries ): array {
		$normalized = array();
		foreach ( $countries as $country ) {
			$code = strtoupper( trim( (string) $country ) );
			if ( 1 === preg_match( '/^[A-Z]{2}$/', $code ) && ! in_array( $code, $normalized, true ) ) {
				$normalized[] = $code;
			}
		}

		return array_slice( $normalized, 0, self::MAX_COUNTRIES );
	}

	/**
	 * Keep the panel's rows in the shape this route answers with.
	 *
	 * @param array<int, mixed> $rows
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( array $rows ): array {
		$normalized = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['country'] ) ) {
				continue;
			}
			$normalized[] = array(
				'country' => (string) $row['country'],
				'origin'  => isset( $row['origin'] ) && is_array( $row['origin'] ) ? self::value( $row['origin'] ) : null,
				'edge'    => isset( $row['edge'] ) && is_array( $row['edge'] ) ? self::value( $row['edge'] ) : null,
			);
		}

		return $normalized;
	}

	/**
	 * One measured value: its state and, when measured, the round trip. When the
	 * panel reports packets one by one it also carries the share of packets lost
	 * and each packet's round trip (null for a lost one); otherwise both keys are
	 * left out. `measured_at` is when the panel measured it, in UTC, and is left
	 * out when the panel sends no valid instant.
	 *
	 * @param mixed $value
	 * @return array{state:string, rtt_ms:float|null, loss_pct?:float, replies_ms?:array<int, float|null>, measured_at?:string}
	 */
	private static function value( $value ): array {
		$state = is_array( $value ) && isset( $value['state'] ) ? (string) $value['state'] : 'failed';
		$rtt   = is_array( $value ) && isset( $value['rtt_ms'] ) && is_numeric( $value['rtt_ms'] ) ? (float) $value['rtt_ms'] : null;

		$answer = array(
			'state'  => $state,
			'rtt_ms' => $rtt,
		);

		$replies = is_array( $value ) ? self::replies( $value['replies_ms'] ?? null ) : null;
		if ( null !== $replies && isset( $value['loss_pct'] ) && is_numeric( $value['loss_pct'] ) ) {
			$answer['loss_pct']   = max( 0.0, min( 100.0, (float) $value['loss_pct'] ) );
			$answer['replies_ms'] = $replies;
		}

		$measured_at = is_array( $value ) && isset( $value['measured_at'] ) && is_string( $value['measured_at'] )
			? self::normalize_timestamp( $value['measured_at'] )
			: null;
		if ( null !== $measured_at ) {
			$answer['measured_at'] = $measured_at;
		}

		return $answer;
	}

	/**
	 * An RFC 3339 instant re-emitted in UTC (`Y-m-d\TH:i:s\Z`), or null for
	 * anything else — relative or partial date strings included.
	 */
	private static function normalize_timestamp( string $value ): ?string {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/i', $value ) ) {
			return null;
		}

		// The panel is Go and sends up to nine fractional digits, while PHP before
		// 8.0 cannot parse more than six; the canonical form drops the fraction anyway.
		$value = (string) preg_replace( '/(\.\d{6})\d+/', '$1', $value );

		try {
			$date = new \DateTimeImmutable( $value );
		} catch ( \Exception $e ) {
			return null;
		}

		// DateTimeImmutable rolls an impossible date over (Feb 30 into March).
		if ( $date->format( 'Y-m-d\TH:i:s' ) !== strtoupper( (string) substr( $value, 0, 19 ) ) ) {
			return null;
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Each packet's round trip, null for a lost one; null for an answer that is
	 * not a list.
	 *
	 * @param mixed $replies
	 * @return array<int, float|null>|null
	 */
	private static function replies( $replies ): ?array {
		if ( ! is_array( $replies ) ) {
			return null;
		}

		$normalized = array();
		foreach ( array_slice( array_values( $replies ), 0, self::MAX_REPLIES ) as $reply ) {
			$normalized[] = is_numeric( $reply ) ? (float) $reply : null;
		}

		return $normalized;
	}

	/**
	 * The route's answer. `refresh_in` is the seconds until this blog's server
	 * can be measured again past the panel's cache, 0 when it can be now.
	 *
	 * @param array<int, array<string, mixed>> $countries
	 * @return array{available:bool, pending:bool, countries:array<int, array<string, mixed>>, refresh_in:int}
	 */
	private static function answer( bool $available, bool $pending, array $countries, int $refresh_in = 0 ): array {
		return array(
			'available'  => $available,
			'pending'    => $pending,
			'countries'  => $countries,
			'refresh_in' => $refresh_in,
		);
	}
}
