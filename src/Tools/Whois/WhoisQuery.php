<?php

namespace Durabl\Plugin\Tools\Whois;

use Durabl\Plugin\LoginSecurity\PublicSuffixList;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * What a Whois lookup may be asked for, and the one spelling it is asked under
 * (`contract/whois/query.json`, shared with the panel, which applies the same
 * rules to every request it receives): an IP address in canonical form, or a
 * domain reduced to its registrable domain in ASCII.
 *
 * Pure: the Public Suffix List arrives as an argument.
 */
final class WhoisQuery {

	public const KIND_IP     = 'ip';
	public const KIND_DOMAIN = 'domain';

	/** Neither an IP address nor a registrable domain. */
	public const REFUSED_INVALID = 'invalid';

	/** Well formed, but no public registry holds a record for it. */
	public const REFUSED_RESERVED = 'reserved';

	/** IPv4 ranges no registry answers for. */
	public const RESERVED_IPV4 = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
	);

	/** An IPv6 address is public only inside this block… */
	public const IPV6_PUBLIC = '2000::/3';

	/** …and outside these. */
	public const IPV6_RESERVED_INSIDE_PUBLIC = array( '2001:db8::/32' );

	/** Top-level domains no registry holds. */
	public const RESERVED_TLDS = array( 'arpa', 'example', 'internal', 'invalid', 'local', 'localhost', 'onion', 'test' );

	private const DOMAIN_MAX_LENGTH = 253;

	/** @var string */
	public $value;

	/** @var string */
	public $kind;

	private function __construct( string $value, string $kind ) {
		$this->value = $value;
		$this->kind  = $kind;
	}

	/**
	 * The normalised query, or one of the REFUSED_* reasons.
	 *
	 * @return self|self::REFUSED_*
	 */
	public static function normalize( string $input, PublicSuffixList $suffixes ) {
		$value = trim( $input );
		if ( '' === $value ) {
			return self::REFUSED_INVALID;
		}

		// FILTER_VALIDATE_IP refuses a zone index, brackets and a leading zero in an
		// IPv4 octet, all of which the contract refuses.
		if ( IpUtil::is_valid( $value ) ) {
			$address = IpUtil::normalize( $value );
			if ( '' === $address ) {
				return self::REFUSED_INVALID;
			}
			return self::is_reserved_address( $address ) ? self::REFUSED_RESERVED : new self( $address, self::KIND_IP );
		}

		return self::normalize_domain( $value, $suffixes );
	}

	/**
	 * Whether no public registry holds a record for an address.
	 */
	public static function is_reserved_address( string $address ): bool {
		$address = IpUtil::normalize( $address );
		if ( '' === $address ) {
			return true;
		}

		if ( false === strpos( $address, ':' ) ) {
			foreach ( self::RESERVED_IPV4 as $range ) {
				if ( IpUtil::cidr_contains( $range, $address ) ) {
					return true;
				}
			}
			return false;
		}

		if ( ! IpUtil::cidr_contains( self::IPV6_PUBLIC, $address ) ) {
			return true;
		}
		foreach ( self::IPV6_RESERVED_INSIDE_PUBLIC as $range ) {
			if ( IpUtil::cidr_contains( $range, $address ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A domain as its registrable domain in ASCII, or a REFUSED_* reason.
	 *
	 * @return self|self::REFUSED_*
	 */
	private static function normalize_domain( string $value, PublicSuffixList $suffixes ) {
		if ( '.' === substr( $value, -1 ) ) {
			$value = (string) substr( $value, 0, -1 );
		}
		$value = function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );

		$labels = explode( '.', $value );
		if ( count( $labels ) < 2 ) {
			return self::REFUSED_INVALID;
		}

		$ascii = array();
		foreach ( $labels as $label ) {
			// Only an internationalised label needs WordPress's IDNA encoder.
			$encoded = 1 === preg_match( '/[^\x00-\x7F]/', $label ) ? PublicSuffixList::ascii_label( $label ) : $label;
			if ( null === $encoded ) {
				return self::REFUSED_INVALID;
			}
			$encoded = strtolower( $encoded );
			if ( 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $encoded ) ) {
				return self::REFUSED_INVALID;
			}
			$ascii[] = $encoded;
		}

		$name = implode( '.', $ascii );
		if ( strlen( $name ) > self::DOMAIN_MAX_LENGTH ) {
			return self::REFUSED_INVALID;
		}

		$tld = (string) end( $ascii );
		if ( 1 !== preg_match( '/\A(?:[a-z]+|xn--[a-z0-9-]+)\z/', $tld ) ) {
			return self::REFUSED_INVALID;
		}
		if ( in_array( $tld, self::RESERVED_TLDS, true ) ) {
			return self::REFUSED_RESERVED;
		}

		$registrable = $suffixes->registrable_domain( $name );
		if ( '' === $registrable ) {
			return self::REFUSED_INVALID;
		}

		return new self( $registrable, self::KIND_DOMAIN );
	}
}
