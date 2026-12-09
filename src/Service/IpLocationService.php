<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Client\IpLocationConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * The city of an address, for the notification emails: the panel's IP location lookup
 * ({@see IpLocationConnection}) behind the country detection consent, a day's cache per address
 * and a pause after a failed request.
 *
 * Nothing is asked while the consent is off, the installation is not connected or it is a possible
 * copy of the site, and only public unicast addresses are sent. Callers ask while an email is being
 * prepared — a deferred send or a cron tick — never in the request of the visitor the address
 * belongs to. A failed lookup is an absent city, never an error: the email goes out with the
 * country it already has.
 */
class IpLocationService {

	/** Site transient per address (md5 of its canonical form): the answer, or {@see self::NOT_FOUND}. */
	public const CACHE_TRANSIENT = DURABL_PREFIX . 'ip_location_';

	/** Site transient set after a failed request; while it stands, only the cache answers. */
	public const PAUSE_TRANSIENT = DURABL_PREFIX . 'ip_location_paused';

	public const CACHE_TTL = DAY_IN_SECONDS;

	public const PAUSE_TTL = 15 * MINUTE_IN_SECONDS;

	/** The countries whose locations name a region (state, province, territory). */
	public const REGION_COUNTRIES = array( 'US', 'CA', 'AU' );

	/** The addresses one email may look up. */
	public const MAX_IPS = IpLocationConnection::MAX_IPS;

	/** Byte limit of a city or region name kept from an answer. */
	private const NAME_BYTES = 100;

	private const NOT_FOUND = 'none';

	/** @var IpLocationConnection */
	private $connection;

	public function __construct( IpLocationConnection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Whether a lookup may be made at all: the consent is granted, the installation is connected and
	 * it is not a possible copy of the site ({@see InstallationTokenState::ownership_unproven()}).
	 */
	public function available(): bool {
		return ConsentService::granted( ConsentService::AGREEMENT_GEO_IP )
			&& $this->connection->has_credentials()
			&& ! InstallationTokenState::ownership_unproven();
	}

	/**
	 * The locations of the addresses, from the cache or one request to the panel.
	 *
	 * @param string[] $ips Addresses in any spelling; duplicates, non-addresses and non-public addresses are skipped, and only the first {@see self::MAX_IPS} distinct ones are looked up.
	 * @return array<string, array{country:string, city:string, region:string, latitude_e4:?int, longitude_e4:?int}>
	 *         Keyed by the canonical address ({@see IpUtil::normalize()}); an address with no known city is absent.
	 */
	public function locate( array $ips ): array {
		if ( ! $this->available() ) {
			return array();
		}

		$wanted = array();
		foreach ( $ips as $ip ) {
			$canonical = IpUtil::normalize( (string) $ip );
			if ( '' === $canonical || isset( $wanted[ $canonical ] ) || ! IpUtil::is_public_unicast( $canonical ) ) {
				continue;
			}
			$wanted[ $canonical ] = true;
			if ( count( $wanted ) >= self::MAX_IPS ) {
				break;
			}
		}

		$found   = array();
		$missing = array();
		foreach ( array_keys( $wanted ) as $ip ) {
			$cached = get_site_transient( self::cache_key( $ip ) );
			if ( self::NOT_FOUND === $cached ) {
				continue;
			}
			if ( is_array( $cached ) ) {
				$location = self::location( $cached );
				if ( null !== $location ) {
					$found[ $ip ] = $location;
				}
				continue;
			}
			$missing[] = $ip;
		}

		if ( array() === $missing || false !== get_site_transient( self::PAUSE_TRANSIENT ) ) {
			return $found;
		}

		try {
			$items = $this->connection->locate( $missing );
		} catch ( \Throwable $throwable ) {
			set_site_transient( self::PAUSE_TRANSIENT, 1, self::PAUSE_TTL );
			Logger::log_warning(
				'[messages] The IP location lookup failed; the emails show the country only for a while.',
				array(
					'exception' => get_class( $throwable ),
					'status'    => $throwable instanceof \Durabl\Plugin\Client\ApiException ? $throwable->status : null,
				)
			);

			return $found;
		}

		$answered = array();
		foreach ( $items as $item ) {
			$ip = IpUtil::normalize( is_string( $item['ip'] ?? null ) ? $item['ip'] : '' );
			if ( '' === $ip || ! in_array( $ip, $missing, true ) || isset( $answered[ $ip ] ) ) {
				continue;
			}
			$answered[ $ip ] = true;
			$location        = self::location( $item );
			if ( null === $location ) {
				set_site_transient( self::cache_key( $ip ), self::NOT_FOUND, self::CACHE_TTL );
				continue;
			}
			set_site_transient( self::cache_key( $ip ), $location, self::CACHE_TTL );
			$found[ $ip ] = $location;
		}
		foreach ( $missing as $ip ) {
			if ( ! isset( $answered[ $ip ] ) ) {
				set_site_transient( self::cache_key( $ip ), self::NOT_FOUND, self::CACHE_TTL );
			}
		}

		return $found;
	}

	/**
	 * A location from an answer or a cache entry, or null when it names no city.
	 *
	 * The region is kept only for {@see self::REGION_COUNTRIES}, the coordinates only as a pair of
	 * integers in range.
	 *
	 * @param array<string, mixed> $item
	 * @return array{country:string, city:string, region:string, latitude_e4:?int, longitude_e4:?int}|null
	 */
	private static function location( array $item ): ?array {
		$country = is_string( $item['country'] ?? null ) ? strtoupper( $item['country'] ) : '';
		$city    = self::name( $item['city'] ?? null );
		if ( 1 !== preg_match( '/^[A-Z]{2}$/', $country ) || '' === $city ) {
			return null;
		}

		$region    = in_array( $country, self::REGION_COUNTRIES, true ) ? self::name( $item['region'] ?? null ) : '';
		$latitude  = $item['latitude_e4'] ?? null;
		$longitude = $item['longitude_e4'] ?? null;
		$placed    = is_int( $latitude ) && is_int( $longitude )
			&& $latitude >= -900000 && $latitude <= 900000
			&& $longitude >= -1800000 && $longitude <= 1800000;

		return array(
			'country'      => $country,
			'city'         => $city,
			'region'       => $region,
			'latitude_e4'  => $placed ? $latitude : null,
			'longitude_e4' => $placed ? $longitude : null,
		);
	}

	/**
	 * A place name as plain text on one line, cut to {@see self::NAME_BYTES} on a character boundary.
	 *
	 * @param mixed $value
	 */
	private static function name( $value ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
			return '';
		}
		$name = trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\s]+/u', ' ', wp_strip_all_tags( $value ) ) );
		if ( strlen( $name ) <= self::NAME_BYTES ) {
			return $name;
		}

		return rtrim( Utf8::cut( $name, self::NAME_BYTES ) );
	}

	private static function cache_key( string $canonical_ip ): string {
		return self::CACHE_TRANSIENT . md5( $canonical_ip );
	}
}
