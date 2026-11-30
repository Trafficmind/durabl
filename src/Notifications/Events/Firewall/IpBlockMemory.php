<?php

namespace Durabl\Plugin\Notifications\Events\Firewall;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Which addresses `firewall.ip_blocked` has already announced in the last 24 hours — one email
 * per address a day, however often it is blocked again.
 *
 * Two stores, and which one is used is decided by what the host has, never by a setting:
 * - **A persistent object cache:** one cache entry per address subject, written with
 *   `wp_cache_add()` and a 24-hour TTL. `add` is atomic, so of two requests blocking the same
 *   address at once exactly one wins, and nothing touches the database. The group is global,
 *   so on a network every blog shares one memory (the firewall is the network's).
 * - **No persistent cache:** one non-autoloaded network option, a map `short hash => expiry`,
 *   **capped at {@see self::CAP} entries** — the soonest to expire leave first. That is the bound
 *   on what a botnet can make this plugin store: one row of at most a few kilobytes, however
 *   many addresses it rotates through, where a row per address would be one `wp_options` insert
 *   per request. The price is that an address evicted before its day is over is announced
 *   again, which the alert limit and {@see BlockWatcher::NEW_ADDRESSES_PER_HOUR} bound.
 *
 * The subject is {@see \Durabl\Plugin\Tools\Ip\IpUtil::subject()}: an IPv4 address as it is, an
 * IPv6 address as its /64, since one subscriber holds the whole prefix. The map holds a
 * truncated hash of it, never the address.
 */
final class IpBlockMemory {

	public const OPTION = DURABL_PREFIX . 'notify_ip_blocked_seen';

	public const TTL = DAY_IN_SECONDS;

	/** Entries the option store keeps. About 12 KB serialized at the cap. */
	public const CAP = 500;

	private const CACHE_GROUP = DURABL_PREFIX . 'notify_ip_blocked';

	/** Hex characters of the hash kept per address: 48 bits, so a collision is a one-in-hundreds-of-trillions miss. */
	private const KEY_LENGTH = 12;

	/**
	 * Whether the address was announced within the last day.
	 *
	 * Read only: it never records. On the option store this is one option read, on a persistent
	 * cache one cache read.
	 */
	public static function seen( string $subject, ?int $now = null ): bool {
		$now = $now ?? time();

		if ( wp_using_ext_object_cache() ) {
			return false !== wp_cache_get( self::cache_key( $subject ), self::group() );
		}

		$map = self::stored();

		return isset( $map[ self::short( $subject ) ] ) && (int) $map[ self::short( $subject ) ] > $now;
	}

	/**
	 * Record the address as announced and say whether this call was the one that did.
	 *
	 * @return bool True for the first record of the address in its day; false when it was already there.
	 */
	public static function remember( string $subject, ?int $now = null ): bool {
		$now = $now ?? time();

		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( self::cache_key( $subject ), 1, self::group(), self::TTL );
		}

		$key = self::short( $subject );
		$map = self::stored();

		if ( isset( $map[ $key ] ) && (int) $map[ $key ] > $now ) {
			return false;
		}

		$map[ $key ] = $now + self::TTL;
		NetworkOptions::update( self::OPTION, self::trim( $map, $now ), false );

		return true;
	}

	/**
	 * Expired entries out, then the soonest to expire until the map fits the cap.
	 *
	 * @param array<string,int> $map
	 * @return array<string,int>
	 */
	public static function trim( array $map, int $now ): array {
		foreach ( $map as $key => $expires ) {
			if ( (int) $expires <= $now ) {
				unset( $map[ $key ] );
			}
		}

		if ( count( $map ) > self::CAP ) {
			asort( $map, SORT_NUMERIC );
			$map = array_slice( $map, count( $map ) - self::CAP, null, true );
		}

		return $map;
	}

	/**
	 * The stored map, empty when nothing valid is stored.
	 *
	 * @return array<string,int>
	 */
	private static function stored(): array {
		$map = NetworkOptions::get( self::OPTION, array() );

		return is_array( $map ) ? $map : array();
	}

	private static function short( string $subject ): string {
		return substr( md5( $subject ), 0, self::KEY_LENGTH );
	}

	private static function cache_key( string $subject ): string {
		return 'seen_' . md5( $subject );
	}

	/** The global cache group, registered on first use, so every blog of a network shares it. */
	private static function group(): string {
		if ( function_exists( 'wp_cache_add_global_groups' ) ) {
			wp_cache_add_global_groups( self::CACHE_GROUP );
		}

		return self::CACHE_GROUP;
	}
}
