<?php

namespace Durabl\Plugin\Waf\LoginLimit;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Client\BlocklistConnection;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\RequestLog\RequestRecorder;
use Durabl\Plugin\Service\LoginFailuresReporter;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall;

defined( 'ABSPATH' ) || exit;

/**
 * The shared brute-force list on the receiving side (TM-3181): addresses that
 * several Trafficmind accounts reported password failures from. An address on
 * it is locked out after its first wrong password here, not after
 * `max_attempts`; a correct first password is never looked up and never refused.
 *
 * **Asked only after a real credential failure.** {@see LoginLimiter::record_failure()}
 * asks {@see self::listed_until()} for a wrong password or an unknown account on a
 * participating site; nothing else reaches the panel. The answer comes from the
 * exact-IP check, never from the snapshot, whose records are only candidates, and
 * never from the IP blacklist's 24-hour cache, which would hide a newly listed
 * address for a day.
 *
 * **Participation is the sharing switch.** A site uses the list while it shares its
 * own failures (`login_failures_sharing`), brute force protection is on and the site
 * is connected to an account. Switching sharing off lifts the locks whose only cause
 * was the list and forgets the cached verdicts ({@see self::withdraw()}).
 *
 * **Fails to the ordinary limit.** A timeout, an error, a back-off window, a
 * malformed or expired answer all answer `0`, and the attempt is counted against
 * the ordinary limit. A positive verdict is cached for at most a minute and never
 * past the listing's own expiry. A clean "not listed" is cached for
 * {@see self::NEGATIVE_CACHE_SECONDS} only: a burst of wrong passwords from one
 * address asks the panel once, not once per attempt, yet an address listed a moment
 * later is caught within seconds. An error is never cached as "not listed".
 */
final class SharedBruteForce {

	/** The category code the panel answers, and the lockout reason it becomes. */
	public const CATEGORY = 'shared_bruteforce';

	/** Verdicts, by address: `[ip => [listed_until, cached_until]]`; `listed_until` 0 is "not listed". */
	private const CACHE = DURABL_PREFIX . 'shared_bruteforce_cache';

	/** A failed or refused lookup closes this lookup (not the firewall's) for a while. */
	public const BACKOFF = DURABL_PREFIX . 'shared_bruteforce_backoff';

	private const CACHE_SECONDS = MINUTE_IN_SECONDS;
	private const MAX_CACHED    = 1000;

	/** How long a clean "not listed" answer spares the panel the same address. */
	public const NEGATIVE_CACHE_SECONDS = 10;

	/** Seconds to wait for another request's lookup of the same address. */
	private const LOCK_TIMEOUT = 2;

	/** @var (callable(): BlocklistConnection)|null Test seam: answers the connection lookups go through. */
	private static $connection_factory;

	/** Whether this site takes part in the shared list. */
	public static function participating(): bool {
		return LoginLimiter::is_enabled() && LoginFailuresReporter::is_enabled() && AccessGate::connected();
	}

	/**
	 * Whether this request's address may be looked up at all: resolved through a
	 * trusted path, public, and not a shared proxy peer standing for many visitors.
	 */
	public static function eligible( Request $request ): bool {
		return $request->is_ip_vouched() && ! $request->is_ip_shared() && IpUtil::is_public_unicast( $request->get_ip() );
	}

	/**
	 * When `$ip`'s listing ends (a Unix time), or `0` when it is not listed or the
	 * verdict could not be had. Makes at most one panel call, outside every
	 * limiter lock; concurrent failures from one address share it.
	 */
	public static function listed_until( string $ip ): int {
		$cached = self::cached( $ip );
		if ( null !== $cached ) {
			return $cached;
		}

		// Only this lookup's own back-off: its panel budget is separate from the IP
		// blacklist's, so a refusal of either never closes the other.
		if ( false !== get_site_transient( self::BACKOFF ) ) {
			return 0;
		}

		$lookup = static function () use ( $ip ): int {
			NetworkOptions::forget_site_transient( self::CACHE );
			$cached = self::cached( $ip );

			return null !== $cached ? $cached : self::fetch( $ip );
		};

		$attempt = NamedLock::attempt_network( 'shared_bruteforce_' . md5( IpUtil::normalize( $ip ) ), self::LOCK_TIMEOUT, $lookup );
		if ( $attempt->acquired() ) {
			return (int) $attempt->result();
		}
		if ( $attempt->busy() ) {
			// Another request held this address's lookup for the whole wait. Its answer,
			// if positive, is cached by now; asking again would double both the panel
			// calls and this failure's delay past the 2-second budget.
			NetworkOptions::forget_site_transient( self::CACHE );
			$cached = self::cached( $ip );

			return null !== $cached ? $cached : 0;
		}

		// No advisory locks on this server: nothing was waited for.
		return $lookup();
	}

	/**
	 * Lift every lockout the list alone caused and forget the cached verdicts.
	 * Called when the site stops taking part; ordinary lockouts stay.
	 */
	public static function withdraw(): void {
		delete_site_transient( self::CACHE );

		foreach ( LockoutIndex::entries() as $entry ) {
			if ( self::CATEGORY === $entry['reason'] ) {
				LoginLimiter::lift( $entry['subject'] );
				LockoutIndex::remove( $entry['subject'] );
			}
		}
	}

	/**
	 * Record this request in the local request log even on a proxied domain, where
	 * {@see \Durabl\Plugin\Waf\WafKernel} leaves request logging to the edge: the edge
	 * cannot know a sign-in was refused because of the shared list. Only this request
	 * is recorded; ordinary proxied traffic still is not. Elsewhere the recorder is
	 * already registered and the call does nothing.
	 */
	public static function record_request(): void {
		if ( AccessGate::domain_proxied() ) {
			RequestRecorder::inspect();
		}
	}

	/**
	 * Test seam; `null` restores the account client.
	 *
	 * @param (callable(): BlocklistConnection)|null $factory
	 */
	public static function set_connection_factory_for_testing( ?callable $factory ): void {
		self::$connection_factory = $factory;
	}

	/** The cached listing end for `$ip`, `0` for a cached "not listed", `null` when nothing valid is cached. */
	private static function cached( string $ip ): ?int {
		$cache = get_site_transient( self::CACHE );
		$key   = IpUtil::normalize( $ip );
		if ( ! is_array( $cache ) || ! isset( $cache[ $key ] ) || ! is_array( $cache[ $key ] ) ) {
			return null;
		}

		$now          = time();
		$listed_until = (int) ( $cache[ $key ][0] ?? 0 );
		$cached_until = (int) ( $cache[ $key ][1] ?? 0 );
		if ( $cached_until <= $now ) {
			return null;
		}

		if ( 0 === $listed_until ) {
			return 0;
		}

		return $listed_until > $now ? $listed_until : null;
	}

	private static function fetch( string $ip ): int {
		$connection = null !== self::$connection_factory
			? ( self::$connection_factory )()
			: new BlocklistConnection( new ApiClient() );

		try {
			$resource = $connection->check_shared_bruteforce( $ip );
		} catch ( \Throwable $e ) {
			self::back_off( IpBlacklistFirewall::back_off_seconds( $e ), get_class( $e ) );
			return 0;
		}

		$items = isset( $resource['data'] ) && is_array( $resource['data'] ) ? $resource['data'] : null;
		if ( null === $items ) {
			self::back_off( MINUTE_IN_SECONDS, 'unexpected_response' );
			return 0;
		}

		$until = 0;
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['value'] ?? null ) || ! IpUtil::same_address( $item['value'], $ip ) ) {
				continue;
			}
			$until = self::listing_end( $item['categories'] ?? null );
		}

		if ( $until > time() ) {
			self::remember( $ip, $until, min( $until, time() + self::CACHE_SECONDS ) );
			return $until;
		}

		// A clean answer: asked again only once the short window has passed.
		self::remember( $ip, 0, time() + self::NEGATIVE_CACHE_SECONDS );

		return 0;
	}

	/**
	 * The expiry of the `shared_bruteforce` category in one answer item. Unknown
	 * codes and malformed entries are ignored: they never lock anything.
	 *
	 * @param mixed $categories
	 */
	private static function listing_end( $categories ): int {
		if ( ! is_array( $categories ) ) {
			return 0;
		}

		foreach ( $categories as $category ) {
			if ( is_array( $category ) && self::CATEGORY === ( $category['code'] ?? null ) && is_string( $category['expires_at'] ?? null ) ) {
				$until = strtotime( $category['expires_at'] );
				return false === $until ? 0 : $until;
			}
		}

		return 0;
	}

	/**
	 * Caches one verdict for `$ip`.
	 *
	 * @param int $listed_until When the listing ends, `0` for "not listed".
	 * @param int $cached_until When this verdict stops being served from the cache.
	 */
	private static function remember( string $ip, int $listed_until, int $cached_until ): void {
		$now   = time();
		$cache = get_site_transient( self::CACHE );
		$cache = is_array( $cache ) ? $cache : array();

		$cache = array_filter(
			$cache,
			static function ( $entry ) use ( $now ): bool {
				return is_array( $entry ) && (int) ( $entry[1] ?? 0 ) > $now;
			}
		);

		$cache[ IpUtil::normalize( $ip ) ] = array( $listed_until, $cached_until );

		// Oldest first: the entries cached earliest expire first.
		if ( count( $cache ) > self::MAX_CACHED ) {
			uasort(
				$cache,
				static function ( array $a, array $b ): int {
					return $a[1] <=> $b[1];
				}
			);
			$cache = array_slice( $cache, -self::MAX_CACHED, null, true );
		}

		set_site_transient( self::CACHE, $cache, self::CACHE_SECONDS );
	}

	/** One warning per window; the visitor IP stays out of the line. */
	private static function back_off( int $seconds, string $reason ): void {
		set_site_transient( self::BACKOFF, time(), $seconds );
		Logger::log_warning( 'SharedBruteForce: the shared list could not be checked; failures count against the ordinary limit', array( 'reason' => $reason ) );
	}
}
