<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\LoginSecurity\CookieWriter;

defined( 'ABSPATH' ) || exit;

/**
 * "Do not ask for a code on this device for 30 days" — the cookie behind that choice.
 *
 * **Signed, not encrypted.** What it carries is an account id and an expiry; neither is a
 * secret, and both are already in the cookie WordPress sets beside it. The requirement is
 * that a client cannot mint one, which is a signature's job.
 *
 * **Everything that should revoke it is inside the signature**, so there is nothing to
 * sweep, no row to keep and no hook to remember:
 *
 * - a fragment of `user_pass` — the same four characters core's own auth cookie binds to —
 *   so **changing the password kills every remembered device**. Core destroys every other
 *   session on a password change, and a second factor skipped by a cookie that survived it
 *   would contradict what that gesture means;
 * - a fingerprint of the current factor, so re-enrolling or switching method kills them
 *   too — the new factor is a new decision, and the old device was trusted against the
 *   old one;
 * - the installation's own switch, read on every check, so turning the feature off takes
 *   effect on cookies already in browsers rather than on the next sign-in.
 *
 * There is deliberately **no clear-the-cookie call**: every revocation above works on a
 * cookie already sitting in a browser, so a method that merely deletes the local copy
 * would be a second, weaker way of saying the same thing — and one that only reaches the
 * browser that happens to be asking.
 *
 * This is the one place the sign-in path may read `$_COOKIE`, and the binding above is
 * what makes it safe — see {@see LoginChallenge}'s note on why the *session* gates never
 * do: a token-only check accepts cookies a password change has already killed.
 */
final class RememberedDevice {

	/** Days a device stays remembered. The settings card's label says 30; this is it. */
	public const DAYS = 30;

	/**
	 * The signing key, network-scoped like every other login-form secret and minted on
	 * first use. Deliberately outside `NetworkOptionsMigrator::keys()`: born network-wide,
	 * so there is nothing to copy up, and read only on a sign-in.
	 */
	private const OPTION_SECRET = DURABL_PREFIX . 'remember_device_secret';

	public const COOKIE = DURABL_PREFIX . 'remember_2fa';

	/**
	 * Whether this browser may skip the code step for `$user`.
	 *
	 * The `$_COOKIE` read and nothing else — every judgement is {@see self::accepts()}'s,
	 * which is why that one is public: it is the half worth testing, and `setcookie()` is
	 * an internal function no test can stand in for.
	 */
	public static function remembers( \WP_User $user ): bool {
		if ( ! isset( $_COOKIE[ self::COOKIE ] ) || ! is_string( $_COOKIE[ self::COOKIE ] ) ) {
			return false;
		}

		return self::accepts( $user, sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) );
	}

	/**
	 * Whether `$value` is a cookie this installation issued, for this account, still
	 * inside its window — and still matching the password and factor it was signed
	 * against.
	 */
	public static function accepts( \WP_User $user, string $value ): bool {
		if ( ! TwoFactorPolicy::remember_device() || '' === $value ) {
			return false;
		}

		$parts = explode( '|', $value );

		if ( 3 !== count( $parts ) ) {
			return false;
		}

		list( $user_id, $expires, $signature ) = $parts;

		if ( (int) $user_id !== $user->ID || (int) $expires < time() ) {
			return false;
		}

		return hash_equals( self::sign( $user, (int) $expires ), $signature );
	}

	/**
	 * The cookie's value for `$user`, valid until `$expires`.
	 *
	 * Public so the signature can be exercised without a browser; it carries no secret,
	 * which is the same reason the cookie is signed rather than encrypted.
	 */
	public static function issue( \WP_User $user, int $expires ): string {
		return implode( '|', array( $user->ID, $expires, self::sign( $user, $expires ) ) );
	}

	/**
	 * Remember this browser.
	 *
	 * Called from the code step once a code has been accepted, and nowhere else: the
	 * cookie is the record of a second factor actually proved, not of a box being ticked.
	 *
	 * @param bool $secure Whether the sign-in it accompanies was over HTTPS.
	 */
	public static function remember( \WP_User $user, bool $secure ): void {
		if ( ! TwoFactorPolicy::remember_device() || headers_sent() ) {
			return;
		}

		$expires = time() + self::DAYS * DAY_IN_SECONDS;

		self::write( self::issue( $user, $expires ), $expires, $secure );
	}

	/**
	 * The signature over the account, the expiry and everything that should revoke it.
	 *
	 * The password fragment is four characters of the hash, chosen the way core's
	 * `wp_generate_auth_cookie()` does it: enough to change on every password change and
	 * far too little to attack the hash with. See {@see self::password_fragment()}.
	 */
	private static function sign( \WP_User $user, int $expires ): string {
		$body = implode(
			'|',
			array(
				$user->ID,
				$expires,
				self::password_fragment( (string) $user->user_pass ),
				TwoFactorService::factor_fingerprint( $user->ID ),
			)
		);

		return hash_hmac( 'sha256', $body, self::key() );
	}

	/**
	 * Four characters of `user_pass`, as core picks them since WordPress 6.8.
	 *
	 * Characters 8–11 are right only for `$P$` (phpass) and `$2y$` (bcrypt) hashes. The
	 * 6.8 default is `$wp$2y$10$…`, where that slice is `0$` plus two salt characters —
	 * about 12 bits, so a password change would leave the cookie valid one time in 4096.
	 * Every other hash takes its last four characters, as core does.
	 */
	public static function password_fragment( string $hash ): string {
		if ( Str::starts_with( $hash, '$P$' ) || Str::starts_with( $hash, '$2y$' ) ) {
			return (string) substr( $hash, 8, 4 );
		}

		return (string) substr( $hash, -4 );
	}

	/**
	 * The HMAC key — the stored secret folded with `wp_salt( 'auth' )`, never the
	 * stored secret alone.
	 *
	 * Every component {@see self::sign()} signs is a database value — the account id,
	 * the expiry, a `user_pass` fragment, the factor fingerprint (itself a hash over
	 * `wp_usermeta`, read unsealed, i.e. the exact bytes a dump holds) — and so is the
	 * bare `self::secret()`: it lives in `wp_sitemeta`/`wp_options`. Signing with it
	 * alone means a database read with no filesystem or code-execution access is
	 * enough to compute a valid signature for any account and any expiry, forging a
	 * cookie that skips the code step outright. `wp_salt( 'auth' )` is the same
	 * component {@see SecretBox::key()} folds in for the same reason: by default it
	 * comes from `AUTH_KEY`/`AUTH_SALT` in `wp-config.php`, outside the database, so
	 * forging a cookie now needs both surfaces rather than either alone. Rotating the
	 * salts invalidates every remembered device, the same way it invalidates every
	 * ordinary session.
	 */
	private static function key(): string {
		return hash_hmac( 'sha256', self::secret(), wp_salt( 'auth' ) );
	}

	private static function write( string $value, int $expires, bool $secure ): void {
		foreach ( self::cookie_paths( SITECOOKIEPATH, COOKIEPATH ) as $path ) {
			CookieWriter::set( self::COOKIE, $value, CookieWriter::options( $expires, $path, $secure ) );
		}
	}

	/**
	 * The paths the cookie is written on: the WordPress directory (`wp-login.php`) and,
	 * when WordPress lives in a subdirectory, the front end's path too — a sign-in on a
	 * front-end form is otherwise never sent the cookie. One path when they agree, as core
	 * does for its own cookies.
	 *
	 * @return string[]
	 */
	public static function cookie_paths( string $site_path, string $home_path ): array {
		return array_values( array_unique( array( $site_path, $home_path ) ) );
	}

	/**
	 * The signing key, minted once.
	 *
	 * Through {@see NetworkOptions::claim()} rather than a bare insert, for the reason
	 * that class documents: `wp_sitemeta` has no unique index, so two first-touch
	 * requests would each mint a key and each read its own back — two keys, and every
	 * cookie signed with one rejected by the other.
	 */
	private static function secret(): string {
		$stored = (string) NetworkOptions::get( self::OPTION_SECRET, '' );

		if ( '' !== $stored ) {
			return $stored;
		}

		$minted = wp_generate_password( 64, false );
		$secret = (string) NetworkOptions::claim( self::OPTION_SECRET, $minted, false )['value'];

		// A stored empty string is a key of no use to either half, and nothing was signed
		// with it. Replace it.
		if ( '' === $secret ) {
			NetworkOptions::update( self::OPTION_SECRET, $minted, false );

			return $minted;
		}

		return $secret;
	}
}
