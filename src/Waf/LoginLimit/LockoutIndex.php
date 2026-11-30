<?php

namespace Durabl\Plugin\Waf\LoginLimit;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\StableSort;

defined( 'ABSPATH' ) || exit;

/**
 * The list of active login lockouts, kept so an administrator can see who is locked
 * out and lift a lock ({@see \Durabl\Plugin\Service\LoginLockoutsService}).
 *
 * **A view, never the enforcement.** {@see LoginLimiter} enforces from its per-subject
 * site transient, which names the client only by a hash (`md5` of the IP subject, plus
 * the username behind a shared IP) and cannot be enumerated or turned back into an
 * address. This index is written beside it by a subscriber of
 * {@see LoginLimiter::LOCKOUT_HOOK}, which fires inside the request that locked the
 * client, the one place both the address and the shared-IP verdict are known. An entry
 * missing here (a lockout from before this index, or one dropped by the cap) is still
 * enforced; an entry present here whose transient has gone is not, which is why the
 * service re-checks every entry against the limiter before listing it.
 *
 * **Bounded**: entries are dropped once their `until` has passed — on every write, and
 * within the hour by {@see self::prune()} — and at most {@see self::MAX_ENTRIES} are kept — the ones locked out longest, since a
 * distributed attack can lock out more clients than any screen can usefully list.
 *
 * **Network-scoped and born that way**, like the limiter's own state: one `wp_users`
 * behind every blog's `wp-login.php`, one lockout set. Read only by the admin screen,
 * so the key stays out of {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}
 * and `prime_keys()`, autoload off; the uninstall's prefix sweep removes it and
 * {@see \Durabl\Plugin\Lifecycle\Uninstaller} evicts its cached copy by name.
 * Every write is a read-modify-write under a network {@see NamedLock}, preceded by
 * {@see NetworkOptions::unprime()}, so two lockouts at once cannot drop each other.
 */
class LockoutIndex {

	public const OPTION = DURABL_PREFIX . 'login_lockouts';

	/** The most entries kept; past it, the soonest to expire are dropped first. */
	public const MAX_ENTRIES = 200;

	private const LOCK = 'login_lockouts';

	/** Seconds to wait for the index lock before writing without it. */
	private const LOCK_TIMEOUT = 2;

	public static function register_hooks(): void {
		add_action( LoginLimiter::LOCKOUT_HOOK, array( self::class, 'record' ), 10, 5 );
	}

	/**
	 * {@see LoginLimiter::LOCKOUT_HOOK} subscriber: add the client that was just locked
	 * out, replacing an earlier entry for the same subject.
	 *
	 * The username is kept only when the lock is keyed by it — behind a shared IP
	 * ({@see Request::is_ip_shared()}), where the limiter locks per name only — so the
	 * list never names an account the lock does not concern. The address is the one the
	 * lock covers: an IPv4 address as itself, an IPv6 address as its /64
	 * ({@see IpUtil::subject()}).
	 *
	 * @param mixed $ip       Client IP.
	 * @param mixed $reason   One of `LoginLimiter::REASON_*`.
	 * @param mixed $lockout  Lockout length in seconds.
	 * @param mixed $username Username as entered, already clipped by the limiter.
	 * @param mixed $lock     The lock's own subject hash, over the unclipped username.
	 *                        Recomputed from `$ip` and `$username` only when absent,
	 *                        which matches for every name within the clip length.
	 */
	public static function record( $ip = '', $reason = '', $lockout = 0, $username = '', $lock = '' ): void {
		$ip = is_string( $ip ) ? trim( $ip ) : '';
		if ( '' === $ip || ! IpUtil::is_valid( $ip ) ) {
			return;
		}

		$username = is_string( $username ) ? $username : '';
		$per_name = Request::instance()->is_ip_shared();
		$subject  = IpUtil::subject( $ip );
		$entry    = array(
			'subject'  => is_string( $lock ) && LoginLimiter::is_subject( $lock ) ? $lock : LoginLimiter::subject_hash( $ip, $username ),
			'ip'       => '' !== $subject ? $subject : $ip,
			'username' => $per_name ? $username : '',
			'reason'   => is_string( $reason ) ? $reason : '',
			'until'    => time() + max( 0, (int) $lockout ),
		);

		self::mutate(
			static function ( array $entries ) use ( $entry ): array {
				$entries   = array_values(
					array_filter(
						$entries,
						static function ( array $kept ) use ( $entry ): bool {
							return $kept['subject'] !== $entry['subject'];
						}
					)
				);
				$entries[] = $entry;

				return $entries;
			}
		);
	}

	/**
	 * The entries whose `until` has not passed, longest-locked first.
	 *
	 * @return list<array{subject: string, ip: string, username: string, reason: string, until: int}>
	 */
	public static function entries(): array {
		return self::live( self::stored() );
	}

	/**
	 * Delete the entries whose lockout has ended.
	 *
	 * Every write already drops them, but a write needs another lockout or an unlock,
	 * and after an attack stops there is neither — the addresses and usernames would
	 * stay stored for good. Run from the hourly, network-guarded login-history purge
	 * ({@see \Durabl\Plugin\Service\LoginAttemptsService::purge_expired()}), which
	 * is what the privacy text's retention figure rests on. Takes the lock only when
	 * something has expired.
	 */
	public static function prune(): void {
		$stored = self::stored();

		if ( count( self::live( $stored ) ) !== count( $stored ) ) {
			self::mutate(
				static function ( array $entries ): array {
					return $entries;
				}
			);
		}
	}

	/**
	 * Drop the entry for `$subject`.
	 *
	 * @return bool Whether an entry for it was listed.
	 */
	public static function remove( string $subject ): bool {
		$found = false;

		self::mutate(
			static function ( array $entries ) use ( $subject, &$found ): array {
				$kept  = array_values(
					array_filter(
						$entries,
						static function ( array $entry ) use ( $subject ): bool {
							return $entry['subject'] !== $subject;
						}
					)
				);
				$found = count( $kept ) !== count( $entries );

				return $kept;
			}
		);

		return $found;
	}

	/**
	 * Apply `$change` to the live entries and store the result, serialised on a
	 * network lock. A lock that cannot be had writes unserialised rather than losing
	 * the entry: the worst case is one entry dropped by a concurrent write, which
	 * leaves the lockout itself untouched.
	 *
	 * @param callable(list<array{subject: string, ip: string, username: string, reason: string, until: int}>): list<array{subject: string, ip: string, username: string, reason: string, until: int}> $change
	 */
	private static function mutate( callable $change ): void {
		$apply = static function () use ( $change ): bool {
			// The request may have read the index before it waited on the lock.
			NetworkOptions::unprime( self::OPTION );

			$before = self::stored();
			$after  = self::cap( self::live( $change( self::live( $before ) ) ) );

			if ( $after === $before ) {
				return true;
			}

			if ( array() === $after ) {
				NetworkOptions::delete( self::OPTION );
			} else {
				NetworkOptions::update( self::OPTION, $after, false );
			}

			return true;
		};

		if ( null === NamedLock::with_network( self::LOCK, self::LOCK_TIMEOUT, $apply ) ) {
			$apply();
		}
	}

	/**
	 * The stored entries, each normalised; anything malformed is dropped.
	 *
	 * @return list<array{subject: string, ip: string, username: string, reason: string, until: int}>
	 */
	private static function stored(): array {
		$stored = NetworkOptions::get( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$entries = array();
		foreach ( $stored as $entry ) {
			if (
				! is_array( $entry )
				|| ! is_string( $entry['subject'] ?? null )
				|| ! LoginLimiter::is_subject( $entry['subject'] )
				|| ! is_string( $entry['ip'] ?? null )
			) {
				continue;
			}

			$entries[] = array(
				'subject'  => $entry['subject'],
				'ip'       => $entry['ip'],
				'username' => is_string( $entry['username'] ?? null ) ? $entry['username'] : '',
				'reason'   => is_string( $entry['reason'] ?? null ) ? $entry['reason'] : '',
				'until'    => (int) ( $entry['until'] ?? 0 ),
			);
		}

		return $entries;
	}

	/**
	 * Unexpired entries, longest-locked first.
	 *
	 * @param list<array{subject: string, ip: string, username: string, reason: string, until: int}> $entries
	 * @return list<array{subject: string, ip: string, username: string, reason: string, until: int}>
	 */
	private static function live( array $entries ): array {
		$now     = time();
		$entries = array_values(
			array_filter(
				$entries,
				static function ( array $entry ) use ( $now ): bool {
					return $entry['until'] > $now;
				}
			)
		);

		StableSort::usort(
			$entries,
			static function ( array $a, array $b ): int {
				return $b['until'] <=> $a['until'];
			}
		);

		return $entries;
	}

	/**
	 * At most {@see self::MAX_ENTRIES}, from an already sorted list.
	 *
	 * @param list<array{subject: string, ip: string, username: string, reason: string, until: int}> $entries
	 * @return list<array{subject: string, ip: string, username: string, reason: string, until: int}>
	 */
	private static function cap( array $entries ): array {
		return array_slice( $entries, 0, self::MAX_ENTRIES );
	}
}
