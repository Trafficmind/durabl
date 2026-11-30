<?php

namespace Durabl\Plugin\LoginSecurity;

defined( 'ABSPATH' ) || exit;

/**
 * Turning a verified assertion into a signed-in session — **through WordPress's own
 * authentication pipeline, not around it.**
 *
 * `authenticate` is the one gate every sign-in passes, and two different kinds of
 * callback sit on it: the ones that *produce* a user from credentials (core's
 * username/password, email/password and application-password callbacks, at priority 20)
 * and the ones that *veto* an account once it is known — core's own multisite spam check
 * at 99, and every third-party rule beside it: attempt limits, IP lockouts, "this account
 * may not sign in", a second factor. Setting a cookie without asking them would make a
 * passkey the one way into an account the site has switched off, which is a hole in
 * administration rather than in cryptography, and no less real for it.
 *
 * So this becomes a *producer*: it hands the verified account to a callback of its own at
 * priority {@see self::PRIORITY} and then runs the `authenticate` chain. Core's producers
 * see a `WP_User` already in hand and return it untouched — they never look at the
 * password — while every veto downstream gets its say. It is the same shape core uses for
 * a cookie sign-in, which registers `wp_authenticate_cookie` on the same filter from
 * inside `wp_signon()`.
 *
 * **The chain is applied the way `wp_authenticate()` applies it, minus `wp_login_failed`.**
 * That action means "these credentials were wrong": the login limit counts it toward an
 * IP lockout and Activity records a failed sign-in. A refusal here follows an assertion
 * that *verified* — a spam flag, a lockout already in force, another plugin's rule — so
 * reporting it as a failed password would move a person who proved possession of their
 * key toward a lockout. The refusal is still answered and logged by the caller.
 * **Except where a site replaced `wp_authenticate()`** — it is pluggable, and a
 * replacement exists to add rules of its own (single sign-on, account allowlists) that the
 * password form obeys. There it is called as is ({@see self::authenticate_overridden()}),
 * so a passkey is held to the same rules; the `wp_login_failed` it may fire is the price,
 * since skipping the site's own sign-in rules is the worse failure.
 *
 * **The run is marked, and the second factor yields to the mark.** A passkey assertion
 * with user verification is possession plus a PIN or biometric, so the second factor's
 * code step has nothing to add; without the mark `TwoFactor\LoginChallenge` refused every
 * REST-borne `authenticate` of an account holding a factor, and then the session the
 * cookie creates. {@see self::is_verified_run()} answers the chain and
 * {@see self::is_establishing()} the session gate. Neither reads the request: both compare
 * against state this class holds only between a verified assertion and the end of its own
 * run — the one-time password below for the chain, the account id for the session — so
 * nothing a client sends can raise either.
 *
 * **The one-time password is random rather than empty.** Nothing here reads it except the
 * callback below, which compares it to prove the run is the one this class started — but
 * a third-party callback that refuses an empty password would otherwise turn a verified
 * passkey into a failed sign-in, and an empty string is the value such a check looks for.
 *
 * **The chain's own refusal reaches the browser only when it is the second factor's
 * requirement** ({@see \Durabl\Plugin\TwoFactor\LoginChallenge::ERROR_REQUIRED}),
 * which tells the verified account holder how to comply. Any other message is written for
 * its own form and may name the account, the rule or the remaining attempts; the caller
 * answers it with the single sentence every passkey failure answers with and logs the
 * error *code*.
 */
final class PasskeySession {

	/**
	 * Before core's producers (20) and before the second-factor callbacks that
	 * conventionally sit just after them, so both see a resolved account and may refuse it.
	 */
	private const PRIORITY = 5;

	/** Characters of one-time password; alphanumeric, so `wp_authenticate()`'s trim is a no-op. */
	private const PASSWORD_CHARS = 32;

	/** The account this request has verified, live only for the length of one chain run.
	 *
	 * @var \WP_User|null */
	private static $verified;

	/** The password that names that run.
	 *
	 * @var string */
	private static $password = '';

	/** The account whose session {@see self::establish()} is creating, 0 otherwise.
	 *
	 * @var int */
	private static $establishing = 0;

	/**
	 * Run the pipeline for an account whose assertion has already verified, and sign it in.
	 *
	 * @return \WP_User|\WP_Error The account, or whatever refused it — the caller reports
	 *                            its own sentence rather than this one.
	 */
	public static function establish( \WP_User $user, bool $remember ) {
		$authenticated = self::authenticate( $user );

		if ( is_wp_error( $authenticated ) ) {
			return $authenticated;
		}

		// A sign-in replaces whatever the browser arrived with; core does the same in
		// `wp_signon()`'s callers, and leaving a stale cookie behind is how a failed
		// switch of accounts ends up half-applied.
		wp_clear_auth_cookie();
		wp_set_current_user( $authenticated->ID, $authenticated->user_login );

		// The session is created inside this call; the second factor's session gate asks
		// {@see self::is_establishing()} while it runs.
		self::$establishing = $authenticated->ID;
		try {
			wp_set_auth_cookie( $authenticated->ID, $remember );
		} finally {
			self::$establishing = 0;
		}

		/**
		 * The same signal a form sign-in fires, and every listener of it is owed the
		 * event: the plugin's own last-login stamp, security logs, membership plugins.
		 * A cookie set without it is a session half the site never learns about.
		 */
		do_action( 'wp_login', $authenticated->user_login, $authenticated ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook, fired where core would fire it.

		return $authenticated;
	}

	/**
	 * The `authenticate` callback: hand back the verified account, but only for the run
	 * this class started.
	 *
	 * Public because it is a filter callback, never because it is meant to be called. The
	 * password is what identifies the run — the username is not, since core sanitises it
	 * on the way in and another callback may have rewritten it.
	 *
	 * @param \WP_User|\WP_Error|null|mixed $resolved What the chain holds so far.
	 * @param mixed                         $username Ignored; see above.
	 * @param mixed                         $password The one-time password `establish()` minted.
	 * @return \WP_User|\WP_Error|null|mixed
	 */
	public static function resolve_verified( $resolved, $username, $password ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the filter's signature.
		if ( is_wp_error( $resolved ) || null === self::$verified || '' === self::$password ) {
			return $resolved;
		}

		if ( ! is_string( $password ) || ! hash_equals( self::$password, $password ) ) {
			return $resolved;
		}

		return self::$verified;
	}

	/**
	 * Whether this `authenticate` pass is the run {@see self::establish()} started for
	 * `$user` — the marker a second-factor gate yields to.
	 *
	 * True only between a verified assertion and the end of that run, and only for the
	 * one-time password it minted: a request cannot supply it, since it is never sent
	 * anywhere, and outside a run there is nothing to match.
	 *
	 * @param mixed $password What the chain received as the password.
	 */
	public static function is_verified_run( \WP_User $user, $password ): bool {
		return null !== self::$verified
			&& '' !== self::$password
			&& self::$verified->ID === $user->ID
			&& is_string( $password )
			&& hash_equals( self::$password, $password );
	}

	/**
	 * Whether the session being created for `$user_id` is the one {@see self::establish()}
	 * is setting, after the chain accepted a verified assertion.
	 */
	public static function is_establishing( int $user_id ): bool {
		return $user_id > 0 && self::$establishing === $user_id;
	}

	/**
	 * Whether a site replaced the pluggable `wp_authenticate()`: the function exists and
	 * was declared anywhere but core's `pluggable.php`.
	 */
	private static function authenticate_overridden(): bool {
		if ( ! function_exists( 'wp_authenticate' ) ) {
			return false;
		}

		$file = ( new \ReflectionFunction( 'wp_authenticate' ) )->getFileName();

		return false === $file || wp_normalize_path( $file ) !== wp_normalize_path( ABSPATH . WPINC . '/pluggable.php' );
	}

	/**
	 * One run of the pipeline, with this class's producer attached for its duration.
	 *
	 * @return \WP_User|\WP_Error
	 */
	private static function authenticate( \WP_User $user ) {
		self::$verified = $user;
		self::$password = wp_generate_password( self::PASSWORD_CHARS, false );

		$callback = array( self::class, 'resolve_verified' );

		add_filter( 'authenticate', $callback, self::PRIORITY, 3 );

		try {
			// What `wp_authenticate()` does, without the `wp_login_failed` it fires for a
			// refusal (see the class note). The login is sanitised the same way, since the
			// callbacks downstream — the login limit above all — key on that spelling.
			$authenticated = self::authenticate_overridden()
				? wp_authenticate( $user->user_login, self::$password )
				: apply_filters( 'authenticate', null, sanitize_user( $user->user_login ), self::$password ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
		} finally {
			// Both halves in `finally`: a callback further down the chain may throw, and
			// a producer left registered would hand the next request of this process an
			// account it never verified.
			remove_filter( 'authenticate', $callback, self::PRIORITY );

			self::$verified = null;
			self::$password = '';
		}

		if ( is_wp_error( $authenticated ) ) {
			return $authenticated;
		}

		// A chain that answered with somebody else — or with nothing — is a refusal, not
		// a sign-in: the account that verified is the only one this may establish.
		//
		// Code only, no message: nothing renders this one. The caller answers with the
		// route's own fixed sentence and keeps the code for the log, which is also why a
		// translated literal here would be a catalogue entry no reader ever sees.
		if ( ! $authenticated instanceof \WP_User || $authenticated->ID !== $user->ID ) {
			return new \WP_Error( 'durabl_passkey_chain_mismatch' );
		}

		return $authenticated;
	}
}
