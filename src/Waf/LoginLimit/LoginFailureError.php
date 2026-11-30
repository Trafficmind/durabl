<?php

namespace Durabl\Plugin\Waf\LoginLimit;

use Durabl\Plugin\Compat\WpVersion;

defined( 'ABSPATH' ) || exit;

/**
 * The `WP_Error` a failed sign-in ended with, for the `wp_login_failed` subscribers on
 * WordPress before 5.4, which passes that hook the username alone.
 *
 * Every subscriber needs the error to tell a failed attempt from a refusal that is not
 * one: {@see LoginLimiter::record_failure()} must not count its own lockout refusal or
 * the second-factor refusal, and reads the code behind {@see LoginHardening}'s mask for
 * the unknown-username lockout; {@see UndeclaredProxySignal} and the login history skip
 * the lockout refusal. Without it each of them read every failure as a wrong password:
 * hammering a locked IP extended its own lock, and an unknown name never locked at once.
 *
 * Below 5.4 `wp_authenticate()` hands the result of the `authenticate` chain straight to
 * `wp_login_failed` — the same `$username` (after `sanitize_user()`) in both, with nothing
 * between them but the `null` → `authentication_failed` default and the `empty_username`/
 * `empty_password` exemption. So the last `authenticate` callback sees exactly the error
 * the hook is about: {@see self::capture()} keeps it at `PHP_INT_MAX`, request-local, and
 * {@see self::resolve()} answers it for the matching name only. {@see self::forget()}
 * drops it once every subscriber has run, so a later `wp_login_failed` fired by hand with
 * one argument never reads a stale error. A `null` result is kept as nothing: core's
 * `authentication_failed` default is not one of the codes any subscriber looks for.
 *
 * Not registered on 5.4+, where core passes the error itself and `resolve()` hands it
 * through unchanged. An `authenticate` callback registered after this one at the same
 * `PHP_INT_MAX` priority would rewrite the error unseen — accepted: nothing in core
 * or in this plugin registers there.
 */
final class LoginFailureError {

	/** @var array{username: string, error: \WP_Error}|null */
	private static $captured;

	public static function register_hooks(): void {
		if ( WpVersion::at_least( '5.4' ) ) {
			return;
		}

		// WordPress < 5.4 passes `wp_login_failed` the username alone: keep the error the
		// `authenticate` chain ended with, and drop it once the failure has been handled.
		add_filter( 'authenticate', array( self::class, 'capture' ), PHP_INT_MAX, 2 );
		add_action( 'wp_login_failed', array( self::class, 'forget' ), PHP_INT_MAX, 0 );
	}

	/**
	 * `authenticate` filter, last: remember the error this pass ended with, or that it
	 * ended without one. Returns the result untouched.
	 *
	 * @param \WP_User|\WP_Error|null $user
	 * @param mixed                   $username As `wp_authenticate()` passes it on to `wp_login_failed`.
	 * @return \WP_User|\WP_Error|null
	 */
	public static function capture( $user, $username = '' ) {
		self::$captured = $user instanceof \WP_Error
			? array(
				'username' => is_scalar( $username ) ? (string) $username : '',
				'error'    => $user,
			)
			: null;

		return $user;
	}

	/** `wp_login_failed`, last: every subscriber has read the error by now. */
	public static function forget(): void {
		self::$captured = null;
	}

	/**
	 * The error a `wp_login_failed` subscriber should read: the one core passed (5.4+),
	 * else the one this request's `authenticate` pass ended with for the same name.
	 *
	 * @param mixed $username The hook's first argument.
	 * @param mixed $error    The hook's second argument, absent before 5.4.
	 * @return mixed The `WP_Error`, or `$error` as passed when none is known.
	 */
	public static function resolve( $username, $error ) {
		if ( WpVersion::at_least( '5.4' ) || $error instanceof \WP_Error || null === self::$captured ) {
			return $error;
		}

		$name = is_scalar( $username ) ? (string) $username : '';

		return $name === self::$captured['username'] ? self::$captured['error'] : $error;
	}
}
