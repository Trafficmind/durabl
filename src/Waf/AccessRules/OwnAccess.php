<?php

namespace Durabl\Plugin\Waf\AccessRules;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The addresses and countries the administrator making the current request may be seen
 * from, and whether an access rule would reach them. Every path that adds an access rule
 * asks it, so a rule cannot lock its own author out: the firewall exempts a signed-in
 * administrator, but not one who signed out, and the edge exempts no one.
 *
 * It errs towards "covered" for addresses: every one the request names, the resolved one,
 * the connection address and each forwarding header value ({@see Request::get_possible_ips()}),
 * since refusing to block a proxy's own address costs nothing. Countries are only those an
 * enforcement point can match the administrator by ({@see self::of_request()}), since a
 * proxy's country would refuse a block of a country the administrator is not in. A forged
 * value can only get its own sender refused.
 */
final class OwnAccess {

	/** The visitor's country, which the edge adds when the zone's IP geolocation is on. */
	private const EDGE_COUNTRY_HEADER = 'TM-IPCountry';

	/**
	 * The administrator's addresses, canonical.
	 *
	 * @var string[]
	 */
	private $ips;

	/**
	 * The administrator's countries, upper-case ISO 3166-1 alpha-2 codes.
	 *
	 * @var string[]
	 */
	private $countries;

	/**
	 * The administrator seen from these addresses and countries.
	 *
	 * @param string[] $ips       Addresses in any spelling; invalid ones are dropped.
	 * @param string[] $countries Country codes in any case; anything else is dropped.
	 */
	public function __construct( array $ips, array $countries ) {
		$this->ips = array();
		foreach ( $ips as $ip ) {
			$canonical = IpUtil::normalize( (string) $ip );
			if ( '' !== $canonical && ! in_array( $canonical, $this->ips, true ) ) {
				$this->ips[] = $canonical;
			}
		}

		$this->countries = array();
		foreach ( $countries as $country ) {
			$code = strtoupper( trim( (string) $country ) );
			if ( 1 === preg_match( '/^[A-Z]{2}$/', $code ) && ! in_array( $code, $this->countries, true ) ) {
				$this->countries[] = $code;
			}
		}
	}

	/**
	 * The administrator of the current request. The site's own firewall stands down once
	 * the edge serves the domain, which leaves the edge as the only one to match a country.
	 */
	public static function of_current_request(): self {
		return self::of_request( Request::instance(), ! AccessGate::domain_proxied(), array( GeoIpResolver::class, 'country_for' ) );
	}

	/**
	 * The administrator of `$request`. Every address it names counts. A country counts when
	 * an enforcement point can match the administrator by it: the one the edge stamps, the
	 * resolved address's while the site's own firewall runs (`$local_firewall`) — that
	 * firewall matches it even when it is a proxy's — and that of every other address,
	 * except a proxy's (a known one, or the connection address forwarding for others),
	 * whose country says nothing about the visitor behind it. Countries need the GeoIP
	 * consent and database, or the edge's header; without them the list is empty.
	 *
	 * @param callable(string): string $country_of The country of an address, '' when unknown.
	 */
	public static function of_request( Request $request, bool $local_firewall, callable $country_of ): self {
		$ips       = $request->get_possible_ips();
		$resolved  = IpUtil::normalize( $request->get_ip() );
		$countries = array( $request->get_header( self::EDGE_COUNTRY_HEADER ) );
		if ( $local_firewall ) {
			$countries[] = $request->get_country();
		}

		foreach ( $ips as $ip ) {
			if ( IpResolver::is_known_proxy( $ip ) || ( $ip === $resolved && $request->is_ip_forwarding_peer() ) ) {
				continue;
			}
			$countries[] = (string) $country_of( $ip );
		}

		return new self( $ips, $countries );
	}

	/**
	 * Whether anything is known to compare a rule of this type with: an address for
	 * `ips` and `subnets`, a country for `countries`.
	 */
	public function knows( string $config_type ): bool {
		return AccessRulesFirewall::CONFIG_COUNTRIES === $config_type ? array() !== $this->countries : array() !== $this->ips;
	}

	/**
	 * Whether a rule of this type and value matches one of the administrator's addresses
	 * or countries, as {@see AccessRulesFirewall} matches a request. Nothing known covers
	 * nothing; {@see self::knows()} tells that case apart.
	 */
	public function covers( string $config_type, string $value ): bool {
		if ( AccessRulesFirewall::CONFIG_COUNTRIES === $config_type ) {
			return in_array( strtoupper( trim( $value ) ), $this->countries, true );
		}

		if ( AccessRulesFirewall::CONFIG_IPS !== $config_type && AccessRulesFirewall::CONFIG_SUBNETS !== $config_type ) {
			return false;
		}

		foreach ( $this->ips as $ip ) {
			if ( IpUtil::in_ranges( $ip, array( trim( $value ) ) ) ) {
				return true;
			}
		}

		return false;
	}
}
