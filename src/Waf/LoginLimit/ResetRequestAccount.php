<?php

namespace Durabl\Plugin\Waf\LoginLimit;

use Durabl\Plugin\Compat\WpVersion;

defined( 'ABSPATH' ) || exit;

/**
 * The account a password-reset request names, for the `lostpassword_post` subscribers on
 * WordPress before 5.4, which passes that hook the errors alone.
 *
 * Below 5.4 `retrieve_password()` lives in `wp-login.php` and resolves the account itself
 * before the hook, from `$_POST['user_login']` alone: a value with an `@` past its first
 * character is looked up as an email (unslashed and trimmed), anything else as a login
 * (trimmed, **not** unslashed — a backslash in a login is matched as sent). There is no
 * fallback from an email to a login, which 5.4+ added. {@see self::submitted()} repeats
 * exactly that, so the account a subscriber reads is the one core is about to mail.
 *
 * Memoised per request by the submitted value: the limiter and the reset mask both ask,
 * and core caches only the lookups that find an account.
 */
final class ResetRequestAccount {

	/** @var array<string, \WP_User|false> */
	private static $accounts = array();

	/**
	 * The account a `lostpassword_post` subscriber should read: the one core passed
	 * (5.4+), else the one core resolved from the submitted field before it.
	 *
	 * @param mixed $user_data The hook's second argument, absent before 5.4.
	 * @return mixed `$user_data` as passed on 5.4+; a `WP_User` or `false` below it.
	 */
	public static function resolve( $user_data ) {
		return WpVersion::at_least( '5.4' ) ? $user_data : self::submitted();
	}

	/**
	 * The account the submitted `user_login` names, resolved the way core's own
	 * `retrieve_password()` did before 5.4; `false` for none.
	 *
	 * @return \WP_User|false
	 */
	public static function submitted() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- core's own reset form, which carries no nonce; the value is only a lookup key, read exactly as core before 5.4 reads it. Sanitising it would resolve a different account from the one core resolves, and the lockout would count the wrong one.
		$submitted = $_POST['user_login'] ?? null;
		// phpcs:enable
		if ( empty( $submitted ) || ! is_string( $submitted ) ) {
			return false;
		}

		if ( ! array_key_exists( $submitted, self::$accounts ) ) {
			$account = 0 < (int) strpos( $submitted, '@' )
				? get_user_by( 'email', trim( wp_unslash( $submitted ) ) )
				: get_user_by( 'login', trim( $submitted ) );

			self::$accounts[ $submitted ] = $account instanceof \WP_User ? $account : false;
		}

		return self::$accounts[ $submitted ];
	}
}
