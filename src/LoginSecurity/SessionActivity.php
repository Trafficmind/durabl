<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Http\Request;

defined( 'ABSPATH' ) || exit;

/**
 * When each WordPress session was last used, and the address it was created from, for
 * Login Security → Activity → Logged-in users. WordPress records when a session began,
 * not when it was last used, so the time is recorded once when the session is created,
 * then again by an authenticated request at most once per {@see self::INTERVAL}: a busy
 * session costs one user-meta write per interval and not one per request. Any
 * authenticated request counts, the admin heartbeat of an open tab included.
 *
 * The address is the visitor's as {@see Request} resolves it: core stores `REMOTE_ADDR`,
 * which behind a proxy or the edge is the proxy's address.
 *
 * An entry goes when its session ends: at sign-out, when an administrator ends it, at
 * the account's next recorded activity, and otherwise at the hourly sweep
 * ({@see \Durabl\Plugin\Service\LoginSessionsService::sweep_activity()}), which finds
 * the sessions that ended or expired without the plugin.
 *
 * Both live in the plugin's own user meta ({@see self::META_KEY}), one entry per session
 * keyed by its verifier, and never in core's `session_tokens`: a write there rewrites
 * every session of the account, so a stamp racing an administrator's end would bring the
 * ended session back, or drop one just created on another device.
 * {@see SessionStore::end()} stays the plugin's only writer of `session_tokens`.
 * Recorded only while core's manager holds the sessions ({@see SessionStore::supported()}):
 * the listing reads nothing else, and pruning needs the live verifiers.
 */
final class SessionActivity {

	/**
	 * The user meta holding the entries: verifier => `{last_active: int, ip?: string}`.
	 * `durabl_`-prefixed, so the uninstaller's user-meta sweep removes it.
	 */
	public const META_KEY = DURABL_PREFIX . 'session_activity';

	/** Seconds between two writes of the last-active time for one session. */
	public const INTERVAL = 300;

	public static function register_hooks(): void {
		add_action( 'set_logged_in_cookie', array( self::class, 'seed' ), 10, 6 );
		add_action( 'shutdown', array( self::class, 'touch' ) );
		add_action( 'wp_logout', array( self::class, 'forget_current' ) );
	}

	/**
	 * The `set_logged_in_cookie` callback: a new session starts active now, from the
	 * resolved client address. The session is created before its cookies, so it is live
	 * here — unless a gate has already ended it, which leaves nothing to record.
	 *
	 * Before 4.9 the hook passes no token. The cookie it does pass was generated around
	 * that token (`login|expiration|token|hmac`), so the token is read back from it.
	 *
	 * @param string $logged_in_cookie The cookie `wp_set_auth_cookie()` has just generated.
	 * @param int    $expire
	 * @param int    $expiration
	 * @param int    $user_id
	 * @param string $scheme
	 * @param string $token
	 */
	public static function seed( $logged_in_cookie, $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', $token = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! SessionStore::supported() ) {
			return;
		}

		$token = (string) $token;
		if ( '' === $token ) {
			$cookie = wp_parse_auth_cookie( (string) $logged_in_cookie, 'logged_in' );
			$token  = is_array( $cookie ) ? (string) ( $cookie['token'] ?? '' ) : '';
		}
		if ( '' === $token ) {
			return;
		}

		self::record( $user_id, SessionStore::verifier( $token ), time(), Request::instance()->get_ip() );
	}

	/**
	 * Mark the current session active, unless it was marked within the interval.
	 *
	 * Only a request that has already resolved its user is considered: resolving it here
	 * would add the cookie check to requests that never needed one. A request without a
	 * session token (an application password, WP-CLI, cron) has no session to mark.
	 */
	public static function touch(): void {
		if ( 0 === did_action( 'set_current_user' ) ) {
			return;
		}

		$user_id = get_current_user_id();
		$token   = $user_id > 0 ? (string) wp_get_session_token() : '';
		if ( '' === $token || ! SessionStore::supported() ) {
			return;
		}

		// The copy this request has cached is enough to tell whether the interval has passed.
		$verifier = SessionStore::verifier( $token );
		$entries  = self::entries( get_user_meta( $user_id, self::META_KEY, true ) );
		$now      = time();
		if ( $now - ( $entries[ $verifier ]['last_active'] ?? 0 ) < self::INTERVAL ) {
			return;
		}

		self::record( $user_id, $verifier, $now, '' );
	}

	/**
	 * The `wp_logout` callback: the session that signed out takes its entry with it.
	 *
	 * Core has ended the session and expired the cookies by now, but the request still
	 * carries the cookie it came with, so the token is read from it. Since 5.5 the hook
	 * passes the account and the current user is already reset; before it the hook passes
	 * nothing and the current user is still the one signing out.
	 *
	 * @param int $user_id
	 */
	public static function forget_current( $user_id = 0 ): void {
		$user_id = (int) $user_id > 0 ? (int) $user_id : get_current_user_id();
		$token   = $user_id > 0 ? (string) wp_get_session_token() : '';
		if ( '' === $token || ! SessionStore::supported() ) {
			return;
		}

		self::forget( $user_id, SessionStore::verifier( $token ) );
	}

	/**
	 * Drop the entries of an account's sessions that are no longer live: ended without
	 * the plugin (another device's "Log Out Everywhere Else", a password change) or
	 * expired. Both metas are read past the object cache. The meta goes with its last
	 * entry.
	 *
	 * The write applies only while the meta still holds the value just read: an entry
	 * recorded meanwhile (a new session's address) is kept, and a later sweep prunes again.
	 */
	public static function prune( int $user_id ): void {
		wp_cache_delete( $user_id, 'user_meta' );
		$previous = get_user_meta( $user_id, self::META_KEY, true );
		$entries  = self::entries( $previous );
		$kept     = array_intersect_key( $entries, SessionStore::live( get_user_meta( $user_id, SessionStore::META_KEY, true ) ) );
		if ( $kept === $entries ) {
			return;
		}

		if ( array() === $kept ) {
			delete_user_meta( $user_id, self::META_KEY, $previous );
		} else {
			update_user_meta( $user_id, self::META_KEY, $kept, $previous );
		}
	}

	/**
	 * Drop the entry of a session that has ended. The meta goes with its last entry.
	 */
	public static function forget( int $user_id, string $verifier ): void {
		$entries = self::entries( get_user_meta( $user_id, self::META_KEY, true ) );
		if ( ! isset( $entries[ $verifier ] ) ) {
			return;
		}

		unset( $entries[ $verifier ] );
		self::store( $user_id, $entries );
	}

	/**
	 * Drop the entries of every session of an account that has been signed out, all but
	 * `$keep` when one session stays.
	 */
	public static function forget_all( int $user_id, string $keep = '' ): void {
		$entries = self::entries( get_user_meta( $user_id, self::META_KEY, true ) );
		$kept    = '' === $keep ? array() : array_intersect_key( $entries, array( $keep => true ) );
		if ( $kept === $entries ) {
			return;
		}

		self::store( $user_id, $kept );
	}

	/**
	 * The entries of a stored value, by verifier, with only well-formed fields kept.
	 *
	 * @param mixed $stored The meta value, serialized or not.
	 * @return array<string, array{last_active?: int, ip?: string}>
	 */
	public static function entries( $stored ): array {
		$stored = maybe_unserialize( $stored );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$entries = array();
		foreach ( $stored as $verifier => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$clean = array();
			if ( (int) ( $entry['last_active'] ?? 0 ) > 0 ) {
				$clean['last_active'] = (int) $entry['last_active'];
			}
			$ip = $entry['ip'] ?? null;
			if ( is_string( $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				$clean['ip'] = $ip;
			}
			$entries[ (string) $verifier ] = $clean;
		}

		return $entries;
	}

	/**
	 * Write the entry of one live session, and drop the entries of sessions that are no
	 * longer live, so the meta holds no more entries than the account has sessions.
	 *
	 * Both metas are read past the object cache. A session ended meanwhile gets no entry.
	 * The read-modify-write of this meta can still race another one for the same account;
	 * the loser's change is lost — never a session. A lost last-active time comes back with
	 * the session's next write. A lost address does not: only the session's creation
	 * records one, so the listing falls back to the address core stored.
	 *
	 * @param string $ip The address to record, `''` to keep the one on file.
	 */
	private static function record( int $user_id, string $verifier, int $last_active, string $ip ): void {
		wp_cache_delete( $user_id, 'user_meta' );
		$live = SessionStore::live( get_user_meta( $user_id, SessionStore::META_KEY, true ) );
		if ( ! isset( $live[ $verifier ] ) ) {
			return;
		}

		$entries = array_intersect_key( self::entries( get_user_meta( $user_id, self::META_KEY, true ) ), $live );

		$entry                = $entries[ $verifier ] ?? array();
		$entry['last_active'] = $last_active;
		if ( '' !== $ip ) {
			$entry['ip'] = $ip;
		}
		$entries[ $verifier ] = $entry;

		self::store( $user_id, $entries );
	}

	/**
	 * Store the entries, deleting the meta when none is left.
	 *
	 * @param array<string, array{last_active?: int, ip?: string}> $entries
	 */
	private static function store( int $user_id, array $entries ): void {
		if ( array() === $entries ) {
			delete_user_meta( $user_id, self::META_KEY );
		} else {
			update_user_meta( $user_id, self::META_KEY, $entries );
		}
	}
}
