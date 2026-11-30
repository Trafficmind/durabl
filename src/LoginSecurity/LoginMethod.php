<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\TwoFactor\LoginChallenge;

defined( 'ABSPATH' ) || exit;

/**
 * How the current user signed in, for the action log's "Signed in with".
 *
 * The method is written into the WordPress session when it is created, so every later
 * request of that session can read it back. A session created before this existed, or
 * outside a sign-in form (single sign-on, a magic link), carries none.
 */
final class LoginMethod {

	public const PASSWORD             = 'password';
	public const PASSWORD_2FA         = 'password_2fa';
	public const PASSKEY              = 'passkey';
	public const APPLICATION_PASSWORD = 'application_password';

	private const SESSION_KEY = 'durabl_login_method';

	/**
	 * Methods of the sessions created in this request, by user: the browser does not
	 * carry the new cookie yet.
	 *
	 * @var array<int, string>
	 */
	private static $created = array();

	/** @var bool */
	private static $application_password = false;

	public static function register_hooks(): void {
		// Before the second factor's session gate at PHP_INT_MAX, which clears its markers.
		add_filter( 'attach_session_information', array( self::class, 'tag_session' ), 10, 2 );
		add_action( 'application_password_did_authenticate', array( self::class, 'mark_application_password' ) );
	}

	/**
	 * The `attach_session_information` callback: add the method to the new session.
	 *
	 * @param array<string, mixed> $session
	 * @param int|null             $user_id
	 * @return array<string, mixed>
	 */
	public static function tag_session( $session, $user_id = null ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return $session;
		}

		$method = self::creating( $user_id );
		if ( null === $method || ! is_array( $session ) ) {
			return $session;
		}

		$session[ self::SESSION_KEY ] = $method;
		self::$created[ $user_id ]    = $method;

		return $session;
	}

	public static function mark_application_password(): void {
		self::$application_password = true;
	}

	/** How `$user_id` signed in for this request, or `null` when it is not known. */
	public static function current( int $user_id ): ?string {
		if ( $user_id <= 0 ) {
			return null;
		}
		if ( self::$application_password ) {
			return self::APPLICATION_PASSWORD;
		}
		if ( isset( self::$created[ $user_id ] ) ) {
			return self::$created[ $user_id ];
		}

		$token   = (string) wp_get_session_token();
		$session = '' !== $token ? \WP_Session_Tokens::get_instance( $user_id )->get( $token ) : null;

		return is_array( $session ) && is_string( $session[ self::SESSION_KEY ] ?? null ) ? $session[ self::SESSION_KEY ] : null;
	}

	/** The method of the session being created now. */
	private static function creating( int $user_id ): ?string {
		if ( PasskeySession::is_establishing( $user_id ) ) {
			return self::PASSKEY;
		}
		if ( LoginChallenge::is_opening_session( $user_id ) ) {
			return self::PASSWORD_2FA;
		}

		// `wp_signon()` fires it before checking the password.
		return 0 !== did_action( 'wp_authenticate' ) ? self::PASSWORD : null;
	}
}
