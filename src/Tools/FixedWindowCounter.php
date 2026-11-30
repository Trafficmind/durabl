<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Generic per-key fixed-window hit counter (INCR+EXPIRE), used for throttling
 * public endpoints and for network-wide counters of the firewall. Distinct
 * from Waf\RateLimits\RateLimitFirewall's sliding-window approximation; not
 * interchangeable with it, and this has no admin config or IP-ban side effect.
 *
 * Atomic wp_cache_incr() when a persistent object cache is active (no extra
 * round-trip, safe under concurrent hits); falls back to WP transients
 * otherwise — correct everywhere, at the cost of a read + a write.
 *
 * A counter is **per blog** by default. `$network = true` makes it one for the whole network
 * (a global cache group, site transients), for a thing the network owns — the firewall.
 */
class FixedWindowCounter {

	private const CACHE_GROUP = DURABL_PREFIX . 'throttle';

	/**
	 * The object-cache group of a **network** counter, registered as a global group so every blog
	 * of a network reads and bumps the same entry. A blog-scoped group is prefixed per blog on
	 * multisite, which would split a counter that is meant to be one.
	 */
	private const NETWORK_CACHE_GROUP = DURABL_PREFIX . 'throttle_network';

	/**
	 * True when $identifier has made more than $max_hits requests to $bucket
	 * within the trailing $window_seconds. Every call — allowed or not —
	 * counts as one hit, so this must be called at most once per request.
	 */
	public static function exceeded( string $bucket, string $identifier, int $max_hits, int $window_seconds, bool $network = false ): bool {
		if ( '' === $identifier ) {
			return false;
		}

		$key = self::key( $bucket, $identifier );

		return self::increment( $key, 1, $window_seconds, $network ) > $max_hits;
	}

	/**
	 * Count `$hits` hits at once and answer the total in the window, this charge included:
	 * for a caller that spends a budget before the work it pays for, and gives back what
	 * the work did not use through {@see self::refund()}. `$network` as in
	 * {@see self::hits()}.
	 */
	public static function charge( string $bucket, string $identifier, int $hits, int $window_seconds, bool $network = false ): int {
		if ( '' === $identifier || $hits < 1 ) {
			return self::hits( $bucket, $identifier, $network );
		}

		return self::increment( self::key( $bucket, $identifier ), $hits, $window_seconds, $network );
	}

	/**
	 * Give back `$hits` hits a {@see self::charge()} took for work that did not happen. The
	 * window keeps its end, and the count never goes below zero; a counter whose window
	 * has closed stays closed. `$network` as in {@see self::hits()}.
	 */
	public static function refund( string $bucket, string $identifier, int $hits, bool $network = false ): void {
		if ( '' === $identifier || $hits < 1 ) {
			return;
		}

		$key = self::key( $bucket, $identifier );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_decr( $key, $hits, self::group( $network ) );
			return;
		}

		$current = $network ? get_site_transient( $key ) : get_transient( $key );
		if ( false !== $current ) {
			self::store_transient( $key, max( 0, (int) $current - $hits ), 0, $network );
		}
	}

	/**
	 * The hits $identifier has already made to $bucket in the current window, **without
	 * counting this call as one** — for a caller that must decide whether to refuse
	 * before it spends anything, including the write a counted hit costs. A read only, so
	 * the answer can be one hit behind a concurrent request; use it as a gate in front of
	 * {@see self::exceeded()}, never instead of it.
	 *
	 * `$network` must match the one the counter is bumped with: a **network** counter is one for every
	 * blog of a network (a global cache group, a site transient), a blog counter is per blog.
	 */
	public static function hits( string $bucket, string $identifier, bool $network = false ): int {
		if ( '' === $identifier ) {
			return 0;
		}

		$key = self::key( $bucket, $identifier );

		if ( wp_using_ext_object_cache() ) {
			$hits = wp_cache_get( $key, self::group( $network ) );
		} else {
			$hits = $network ? get_site_transient( $key ) : get_transient( $key );
		}

		return false === $hits ? 0 : (int) $hits;
	}

	/**
	 * Drop a counter, so its next hit opens a fresh window. For a caller that took a claim on a
	 * window (a "sent" marker) and must give it back because the work behind the claim failed.
	 * `$network` must match the one the counter is bumped with.
	 */
	public static function forget( string $bucket, string $identifier, bool $network = false ): void {
		if ( '' === $identifier ) {
			return;
		}

		$key = self::key( $bucket, $identifier );

		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key, self::group( $network ) );
		} elseif ( $network ) {
			delete_site_transient( $key );
		} else {
			delete_transient( $key );
		}
	}

	/**
	 * The object-cache group of a counter, registering the network one as global on first use.
	 */
	private static function group( bool $network ): string {
		if ( ! $network ) {
			return self::CACHE_GROUP;
		}

		if ( function_exists( 'wp_cache_add_global_groups' ) ) {
			wp_cache_add_global_groups( self::NETWORK_CACHE_GROUP );
		}

		return self::NETWORK_CACHE_GROUP;
	}

	private static function key( string $bucket, string $identifier ): string {
		// Prefixed even though CACHE_GROUP already namespaces the object-cache
		// path — this same string is also the raw wp_options transient name on
		// the fallback path, which has no group concept of its own.
		return DURABL_PREFIX . 'throttle_' . $bucket . '_' . md5( $identifier );
	}

	/** Add `$by` hits to the counter `$key` and answer its total. */
	private static function increment( string $key, int $by, int $window_seconds, bool $network ): int {
		return wp_using_ext_object_cache()
			? self::increment_cached( $key, $by, $window_seconds, self::group( $network ) )
			: self::increment_transient( $key, $by, $window_seconds, $network );
	}

	/**
	 * Seeds 0 only if the key is missing (a no-op otherwise via wp_cache_add()),
	 * then atomically bumps whichever value is there via wp_cache_incr().
	 */
	private static function increment_cached( string $key, int $by, int $window_seconds, string $group ): int {
		wp_cache_add( $key, 0, $group, $window_seconds );
		$hits = wp_cache_incr( $key, $by, $group );

		if ( false !== $hits ) {
			return (int) $hits;
		}

		// Extremely rare TTL race between add() and incr() — reseed with this charge.
		wp_cache_add( $key, $by, $group, $window_seconds );
		return $by;
	}

	/**
	 * Mirrors increment_cached()'s "set the TTL once, never renew it" contract.
	 * set_transient() with a non-zero expiration always refreshes the transient
	 * timeout on every call (confirmed against WP core) — calling it on every
	 * hit would keep extending the window for as long as any traffic arrives at
	 * least once per $window_seconds, turning a lockout permanent under
	 * sustained (even legitimate) traffic instead of resetting on schedule. So
	 * only the first hit in a window sets a TTL; later hits pass 0, which WP
	 * core treats as "update the value, leave the existing timeout alone."
	 */
	private static function increment_transient( string $key, int $by, int $window_seconds, bool $network = false ): int {
		$current = $network ? get_site_transient( $key ) : get_transient( $key );
		if ( false === $current ) {
			self::store_transient( $key, $by, $window_seconds, $network );
			return $by;
		}

		$hits = (int) $current + $by;
		self::store_transient( $key, $hits, 0, $network );

		return $hits;
	}

	private static function store_transient( string $key, int $hits, int $expiration, bool $network ): void {
		if ( $network ) {
			set_site_transient( $key, $hits, $expiration );
		} else {
			set_transient( $key, $hits, $expiration );
		}
	}
}
