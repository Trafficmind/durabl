<?php

namespace Durabl\Plugin\LoginSecurity;

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress sessions of an account, addressed by their verifier — the SHA-256 of the
 * session token, the key core stores a session under. Login Security → Activity lists
 * and ends sessions by verifier, so the token, which signs a browser in, never leaves the
 * server.
 *
 * `WP_Session_Tokens` ends a session only by its token; the methods that take a verifier
 * are protected. This class therefore reads and writes the storage of core's own manager,
 * `WP_User_Meta_Session_Tokens` — the `session_tokens` user meta, verifier => session —
 * exactly as that class does, and only while that class is the manager
 * ({@see self::supported()}). A manager another plugin swaps in through
 * `session_token_manager` keeps its sessions somewhere else, so the meta is never read or
 * written behind it: the listing reports that it is not supported, and ending a session
 * is refused.
 */
final class SessionStore {

	/** The user meta core's manager keeps every session of an account in. */
	public const META_KEY = 'session_tokens';

	/** Core's own session manager, the one whose storage this class reads. */
	private const CORE_MANAGER = 'WP_User_Meta_Session_Tokens';

	/** Whether sessions live in core's user meta, so they can be listed and ended here. */
	public static function supported(): bool {
		return self::CORE_MANAGER === apply_filters( 'session_token_manager', self::CORE_MANAGER ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
	}

	/**
	 * The verifier of a session token, hashed as `WP_Session_Tokens::hash_token()` does.
	 * `''` for no token.
	 */
	public static function verifier( string $token ): string {
		if ( '' === $token ) {
			return '';
		}

		return function_exists( 'hash' ) ? hash( 'sha256', $token ) : sha1( $token );
	}

	/**
	 * The sessions of a stored `session_tokens` value that have not expired, by verifier.
	 * Core's oldest format, an expiration time alone, reads as a session holding only that.
	 *
	 * @param mixed $stored The meta value, serialized or not.
	 * @return array<string, array<string, mixed>>
	 */
	public static function live( $stored ): array {
		$sessions = maybe_unserialize( $stored );
		if ( ! is_array( $sessions ) ) {
			return array();
		}

		$now  = time();
		$live = array();
		foreach ( $sessions as $verifier => $session ) {
			if ( is_int( $session ) ) {
				$session = array( 'expiration' => $session );
			}
			if ( ! is_array( $session ) || (int) ( $session['expiration'] ?? 0 ) < $now ) {
				continue;
			}
			$live[ (string) $verifier ] = $session;
		}

		return $live;
	}

	/**
	 * Ends one session of an account. `false` when the account holds no live session
	 * under that verifier — it has ended already, or never existed.
	 *
	 * Expired sessions go with it, as core's own write does. The meta is read past the
	 * object cache, so a session another request has just ended is not written back. The
	 * session's activity entry ({@see SessionActivity}) goes with it.
	 */
	public static function end( int $user_id, string $verifier ): bool {
		if ( $user_id <= 0 || '' === $verifier ) {
			return false;
		}

		wp_cache_delete( $user_id, 'user_meta' );
		$sessions = self::live( get_user_meta( $user_id, self::META_KEY, true ) );
		if ( ! isset( $sessions[ $verifier ] ) ) {
			return false;
		}

		unset( $sessions[ $verifier ] );
		if ( array() === $sessions ) {
			delete_user_meta( $user_id, self::META_KEY );
		} else {
			update_user_meta( $user_id, self::META_KEY, $sessions );
		}
		SessionActivity::forget( $user_id, $verifier );

		return true;
	}
}
