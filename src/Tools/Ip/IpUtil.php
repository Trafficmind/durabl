<?php

namespace Durabl\Plugin\Tools\Ip;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Pure IP helpers shared by the WAF IP resolver and the proxy-detection
 * callback. No WordPress calls here — option reads live in the callers so this
 * stays trivially unit-testable.
 *
 * The resolution core ({@see self::resolve()}) walks a forwarding chain from
 * the hop closest to the server outward, skips trusted-proxy hops, and defers
 * private addresses to a last resort. This is what makes a client-supplied
 * `X-Forwarded-For` non-spoofable: the left-most (attacker-controlled) value is
 * only trusted once every hop to its right is a configured trusted proxy.
 */
class IpUtil {

	/** The 12-byte prefix of an IPv4-mapped IPv6 address (`::ffff:0:0/96`). */
	private const MAPPED_V4_PREFIX = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";

	/** Width of the IPv6 prefix {@see self::subject()} folds an address into. */
	public const IPV6_SUBJECT_PREFIX = 64;

	/** The widest subnet an access rule takes, the same limits the panel applies. */
	public const MIN_SUBNET_BITS_V4 = 8;
	public const MIN_SUBNET_BITS_V6 = 32;

	/**
	 * Resolve the real client IP from an ordered list of candidate header
	 * values. Earlier candidates win; within a single comma/space-delimited
	 * value the chain is walked right-to-left (closest hop first).
	 *
	 * @param string[] $candidates Raw header values in priority order.
	 * @param string[] $trusted    Trusted-proxy IPs/CIDRs (v4 + v6).
	 * @return string The resolved IP, or '' if none was usable.
	 */
	public static function resolve( array $candidates, array $trusted ): string {
		$privates = array();

		foreach ( $candidates as $raw ) {
			$raw = trim( (string) $raw );
			if ( '' === $raw ) {
				continue;
			}

			$parts = preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
			if ( empty( $parts ) ) {
				continue;
			}

			// Single value: no proxy chain to walk — take it (private deferred).
			if ( count( $parts ) === 1 ) {
				$ip = self::normalize( $parts[0] );
				if ( '' === $ip ) {
					continue;
				}
				if ( self::is_private( $ip ) ) {
					$privates[] = $ip;
					continue;
				}
				return $ip;
			}

			// Forwarding chain: walk right-to-left (the right-most entry is the
			// hop nearest our server). Skip trusted proxies until we reach the
			// originating (left-most) value, which is never skipped.
			$parts = array_reverse( $parts );
			$count = count( $parts );
			foreach ( $parts as $index => $token ) {
				$ip = self::normalize( $token );
				if ( '' === $ip ) {
					continue;
				}
				if ( $index < $count - 1 && self::in_ranges( $ip, $trusted ) ) {
					continue;
				}
				if ( self::is_private( $ip ) ) {
					$privates[] = $ip;
					continue;
				}
				return $ip;
			}
		}

		// Last resort: respect the order private addresses were encountered.
		return $privates[0] ?? '';
	}

	/**
	 * Parse a user-entered trusted-proxy list (newline- or comma-separated)
	 * into validated IP/CIDR entries. Invalid entries are dropped.
	 *
	 * @return string[]
	 */
	public static function parse_proxy_list( string $raw ): array {
		$out = array();
		foreach ( self::proxy_list_entries( $raw ) as $entry ) {
			if ( self::is_valid_range( $entry ) ) {
				$out[] = $entry;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The entries of a user-entered trusted-proxy list that are not a valid IP or CIDR
	 * range, split the way {@see self::parse_proxy_list()} splits them, each once and in
	 * the order entered. Empty for a list whose every entry is valid, and for an empty
	 * list.
	 *
	 * @return string[]
	 */
	public static function invalid_proxy_entries( string $raw ): array {
		$out = array();
		foreach ( self::proxy_list_entries( $raw ) as $entry ) {
			if ( ! self::is_valid_range( $entry ) ) {
				$out[] = $entry;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * A trusted-proxy list's entries: split at line breaks and commas, trimmed, blank
	 * entries dropped.
	 *
	 * @return string[]
	 */
	private static function proxy_list_entries( string $raw ): array {
		$parts = preg_split( '/[\r\n,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $parts ) {
			return array();
		}

		$out = array();
		foreach ( $parts as $entry ) {
			$entry = trim( $entry );
			if ( '' !== $entry ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * True when $entry is a valid single IP or a valid CIDR range.
	 */
	public static function is_valid_range( string $entry ): bool {
		if ( ! Str::contains( $entry, '/' ) ) {
			return self::is_valid( $entry );
		}

		[ $subnet, $bits ] = array_pad( explode( '/', $entry, 2 ), 2, null );
		if ( null === $bits || null === $subnet || '' === $subnet || ! self::is_valid( $subnet ) || ! ctype_digit( (string) $bits ) ) {
			return false;
		}

		$max = ( false !== filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) ? 128 : 32;
		return (int) $bits >= 0 && (int) $bits <= $max;
	}

	/**
	 * A subnet in its canonical spelling: the network address, then the prefix
	 * length (`10.1.2.3/8` becomes `10.0.0.0/8`). Returns '' when $cidr is not
	 * `address/bits`, or is an IPv6 subnet that overlaps the IPv4-mapped range
	 * (`::ffff:0:0/96`, so `::/80` too), which the panel refuses.
	 */
	public static function normalize_subnet( string $cidr ): string {
		[ $address, $bits ] = array_pad( explode( '/', trim( $cidr ), 2 ), 2, null );
		if ( null === $bits || ! ctype_digit( $bits ) ) {
			return '';
		}

		$packed = self::pton( (string) $address );
		if ( null === $packed || (int) $bits > strlen( $packed ) * 8 ) {
			return '';
		}

		$network = self::mask( $packed, (int) $bits );

		// Two prefixes overlap when they agree on the bits of the shorter one. /0 is
		// left to the width check, which names the actual problem.
		$shared = min( (int) $bits, 96 );
		if ( 16 === strlen( $packed ) && $shared > 0
			&& self::mask( $network, $shared ) === self::mask( self::MAPPED_V4_PREFIX . "\x00\x00\x00\x00", $shared ) ) {
			return '';
		}

		return inet_ntop( $network ) . '/' . (int) $bits;
	}

	/** The packed address with every bit past the first $bits cleared. */
	private static function mask( string $packed, int $bits ): string {
		$masked = '';
		foreach ( str_split( $packed ) as $index => $byte ) {
			$kept    = max( 0, min( 8, $bits - $index * 8 ) );
			$masked .= chr( ord( $byte ) & ( 0xff << ( 8 - $kept ) ) & 0xff );
		}

		return $masked;
	}

	/** Whether a canonical subnet is wider than an access rule may be. */
	public static function is_subnet_too_wide( string $subnet ): bool {
		[ $address, $bits ] = explode( '/', $subnet, 2 );
		$min                = Str::contains( $address, ':' ) ? self::MIN_SUBNET_BITS_V6 : self::MIN_SUBNET_BITS_V4;

		return (int) $bits < $min;
	}

	/**
	 * True when $ip falls within any of the given IPs/CIDR ranges.
	 *
	 * @param string[] $ranges
	 */
	public static function in_ranges( string $ip, array $ranges ): bool {
		$canonical = null;

		foreach ( $ranges as $range ) {
			$range = (string) $range;
			if ( '' === $range ) {
				continue;
			}
			if ( Str::contains( $range, '/' ) ) {
				if ( self::cidr_contains( $range, $ip ) ) {
					return true;
				}
				continue;
			}

			// An exact entry matches any spelling of the same address. The client side is
			// normalised once per call, and only when the list holds an exact entry.
			$canonical = $canonical ?? self::normalize( $ip );
			if ( '' !== $canonical && self::normalize( $range ) === $canonical ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Binary-prefix CIDR membership test. Works for both IPv4 and IPv6;
	 * mismatched families never match (different packed lengths).
	 */
	public static function cidr_contains( string $cidr, string $ip ): bool {
		[ $subnet, $bits ] = array_pad( explode( '/', $cidr, 2 ), 2, null );
		$bits              = null === $bits ? null : (int) $bits;

		if ( null === $bits || null === $subnet || '' === $subnet ) {
			return false;
		}

		$subnet_bin = self::pton( $subnet );
		$ip_bin     = self::pton( $ip );

		if ( null === $subnet_bin || null === $ip_bin || strlen( $subnet_bin ) !== strlen( $ip_bin ) ) {
			return false;
		}

		$max_bits = strlen( $subnet_bin ) * 8;
		if ( $bits < 0 || $bits > $max_bits ) {
			return false;
		}

		$full_bytes = intdiv( $bits, 8 );
		$rem_bits   = $bits % 8;

		if ( $full_bytes > 0 && 0 !== substr_compare( $subnet_bin, $ip_bin, 0, $full_bytes ) ) {
			return false;
		}

		if ( 0 === $rem_bits ) {
			return true;
		}

		$mask = chr( ( 0xff << ( 8 - $rem_bits ) ) & 0xff );
		return ( $subnet_bin[ $full_bytes ] & $mask ) === ( $ip_bin[ $full_bytes ] & $mask );
	}

	/**
	 * Normalize a single token: unwrap bracketed IPv6 (with an optional
	 * trailing :port), else strip a trailing :port, collapse an IPv6-mapped
	 * IPv4 address (::ffff:1.2.3.4 → 1.2.3.4), validate, and return the
	 * canonical spelling (`inet_ntop()` of the packed address). Returns '' when
	 * the token is not a usable IP.
	 *
	 * Canonical because the result is compared and keyed as a string: exact-IP
	 * Access Rules, the IP blacklist cache, rate-limit and lockout keys. An IPv6
	 * address has many spellings (`2001:0DB8:0:0::0001`, `2001:db8::1`), and a
	 * header value that kept the client's spelling read as another client to every
	 * one of those comparisons.
	 */
	public static function normalize( string $token ): string {
		$token = trim( $token );
		if ( '' === $token ) {
			return '';
		}

		if ( '[' === $token[0] ) {
			// Bracketed IPv6, optionally with a trailing :port — e.g.
			// "[2001:db8::1]:8080", the RFC 7239 `for=` syntax some proxies
			// also use in X-Forwarded-For.
			$end = strpos( $token, ']' );
			if ( false === $end ) {
				return '';
			}
			$token = (string) substr( $token, 1, $end - 1 );
		} elseif ( ! self::is_valid( $token ) ) {
			// Strip a trailing :port only when the bare token isn't already a
			// valid IP — this protects legitimate IPv6 addresses that end in
			// ":<hex>".
			$token = (string) preg_replace( '/:\d+$/', '', $token );
		}

		if ( ! self::is_valid( $token ) ) {
			return '';
		}

		$packed = self::pton( $token );
		if ( null === $packed ) {
			return '';
		}

		if ( 16 === strlen( $packed ) && self::MAPPED_V4_PREFIX === substr( $packed, 0, 12 ) ) {
			$packed = (string) substr( $packed, 12 );
		}

		return (string) inet_ntop( $packed );
	}

	/**
	 * The nearest public address in an `X-Forwarded-For` chain, read from the
	 * right and stepping over private hops; '' when the chain has none, or when a
	 * hop is not an address (a chain that garbles its own hops is not walked past).
	 *
	 * Only meaningful when a proxy appended to the chain: the right end is written
	 * by the hops nearest the server, and a client can only prepend to what they
	 * add, never insert to the right of it. Private hops are stepped over because
	 * no client on the internet can connect from one, and so are hops in
	 * `$trusted`: a declared CDN in front of an undeclared local proxy appends the
	 * client and the proxy appends the CDN edge, so without it every visitor of one
	 * edge would read as that edge's address.
	 *
	 * @param string[] $trusted Trusted-proxy ranges (manual list plus preset).
	 */
	public static function nearest_public_hop( string $chain, array $trusted = array() ): string {
		$hops = preg_split( '/[\s,]+/', trim( $chain ), -1, PREG_SPLIT_NO_EMPTY );

		foreach ( array_reverse( is_array( $hops ) ? $hops : array() ) as $hop ) {
			$ip = self::normalize( $hop );
			if ( '' === $ip ) {
				return '';
			}
			if ( ! self::is_private( $ip ) && ! self::in_ranges( $ip, $trusted ) ) {
				return $ip;
			}
		}

		return '';
	}

	/**
	 * The client a per-client counter should count under: an IPv4 address as
	 * itself, an IPv6 address as its /64 in canonical form (`2001:db8:1:2::/64`).
	 *
	 * A /64 is what one IPv6 subscriber is handed — a home line, a VPS, a
	 * cloud instance — so a counter keyed on the full address gives whoever
	 * holds one 2^64 fresh budgets, one per address they rotate to. Packing the
	 * address also folds its spellings (`2001:DB8::1`, `2001:db8:0:0::1`), and an
	 * IPv4-mapped address (`::ffff:1.2.3.4`) counts as the IPv4 address it is.
	 * Returns '' when `$ip` is not an address.
	 */
	public static function subject( string $ip ): string {
		$packed = self::packed( $ip );
		if ( null === $packed ) {
			return '';
		}

		if ( 4 === strlen( $packed ) ) {
			return (string) inet_ntop( $packed );
		}

		$bytes = intdiv( self::IPV6_SUBJECT_PREFIX, 8 );

		return (string) inet_ntop( substr( $packed, 0, $bytes ) . str_repeat( "\x00", 16 - $bytes ) ) . '/' . self::IPV6_SUBJECT_PREFIX;
	}

	/**
	 * The address without its host part: IPv4 with the last octet zeroed, IPv6 with
	 * everything past the /64 zeroed. Returns '' when `$ip` is not an address.
	 */
	public static function anonymize( string $ip ): string {
		$packed = self::packed( $ip );
		if ( null === $packed ) {
			return '';
		}

		$keep = 4 === strlen( $packed ) ? 3 : intdiv( self::IPV6_SUBJECT_PREFIX, 8 );

		return (string) inet_ntop( substr( $packed, 0, $keep ) . str_repeat( "\x00", strlen( $packed ) - $keep ) );
	}

	/**
	 * Whether two strings name the same address, whatever their spelling: the panel
	 * answers with Go's canonical form, while an address read from a forwarding header
	 * keeps the spelling the client or proxy sent (`2001:DB8::1`, `2001:db8:0:0::1`).
	 * An IPv4-mapped address equals the IPv4 address it wraps. False when either side
	 * is not an address.
	 */
	public static function same_address( string $a, string $b ): bool {
		$packed = self::packed( $a );

		return null !== $packed && self::packed( $b ) === $packed;
	}

	public static function is_valid( string $ip ): bool {
		return false !== filter_var( $ip, FILTER_VALIDATE_IP );
	}

	/** True only for globally routable unicast addresses suitable for shared evidence. */
	public static function is_public_unicast( string $ip ): bool {
		$ip = self::normalize( $ip );
		if ( '' === $ip ) {
			return false;
		}

		if ( false !== strpos( $ip, ':' ) ) {
			return self::cidr_contains( '2000::/3', $ip )
				&& ! self::in_ranges( $ip, array( '2001::/23', '2001:2::/48', '2001:10::/28', '2001:db8::/32', '2002::/16', '3fff::/20' ) );
		}

		return ! self::in_ranges( $ip, array( '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255' ) );
	}

	/**
	 * True for private or reserved addresses (RFC1918, loopback, link-local,
	 * unique-local v6, etc.) — the ones we never want to treat as a client IP
	 * unless nothing else is available.
	 */
	public static function is_private( string $ip ): bool {
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/** Binary form of an address with an IPv4-mapped wrapper unwrapped; null when not an address. */
	private static function packed( string $ip ): ?string {
		$packed = self::pton( trim( $ip ) );
		if ( null !== $packed && 16 === strlen( $packed ) && self::MAPPED_V4_PREFIX === substr( $packed, 0, 12 ) ) {
			return (string) substr( $packed, 12 );
		}

		return $packed;
	}

	private static function pton( string $ip ): ?string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton warns on malformed input; the falsy return is the signal.
		$result = @inet_pton( $ip );
		return false === $result ? null : $result;
	}
}
