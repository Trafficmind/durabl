<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Tools\UserAgent\UserAgentFamilies;
use Durabl\Plugin\TwoFactor\RememberedDevice;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a browser has signed in to an account before: the device cookie both the
 * "new device" email to the account holder ({@see NewDeviceAlert}) and the `login.sign_in`
 * notification event read.
 *
 * The cookie's name is {@see self::COOKIE_PREFIX} and an HMAC of the account id; its value is an
 * HMAC of the account id, login and a fragment of the password hash, so another account's cookie
 * never matches and a password change makes every device new again. It is written on **every**
 * recognised sign-in, so a device in regular use never ages out.
 *
 * **One answer per request and account.** The first caller reads the cookie and writes it
 * again; a second caller in the same request (both consumers are on `wp_login`) gets the same
 * answer instead of finding the cookie the first one just refreshed — the shared instance is
 * what makes the two agree.
 */
class DeviceRecognition {

	/** The device cookie's name is this prefix and an HMAC of the account id. */
	public const COOKIE_PREFIX = DURABL_PREFIX . 'device_';

	/** One year: a device that has not signed in for longer is a new device again. */
	public const COOKIE_LIFETIME = 365 * DAY_IN_SECONDS;

	/**
	 * A browser or OS family as an email may print it: up to three plain words. The parser
	 * copies free text out of a bot-shaped User-Agent into the family, and the sender of that
	 * header is who the message is about.
	 */
	private const FAMILY_PATTERN = '/^(?=.{1,32}$)[A-Za-z0-9._-]+(?: [A-Za-z0-9._-]+){0,2}$/';

	/**
	 * The answers of this request, by account id.
	 *
	 * @var array<int, bool>
	 */
	private $answers = array();

	/**
	 * Whether the browser carried this account's device cookie, and refresh it.
	 *
	 * @param callable(string): ?string|null                  $read  Replaces the `$_COOKIE` read.
	 * @param callable(string, string, int, bool): void|null  $write Replaces the cookie write.
	 */
	public function recognise( \WP_User $user, ?callable $read = null, ?callable $write = null ): bool {
		if ( isset( $this->answers[ $user->ID ] ) ) {
			return $this->answers[ $user->ID ];
		}

		$name  = self::cookie_name( $user->ID );
		$sent  = null !== $read ? $read( $name ) : $this->read_cookie( $name );
		$known = null !== $sent && hash_equals( self::cookie_value( $user ), $sent );

		// Core may rehash the password during this sign-in (`wp_password_needs_rehash()`)
		// and hand `wp_login` the object it loaded before: the device is recognised by the
		// hash it last signed in under, and the cookie is written for the stored one, or
		// the next sign-in from every device would read as new.
		$stored  = get_userdata( $user->ID );
		$value   = self::cookie_value( $stored instanceof \WP_User ? $stored : $user );
		$expires = time() + self::COOKIE_LIFETIME;

		if ( null !== $write ) {
			$write( $name, $value, $expires, is_ssl() );
		} else {
			$this->write_cookie( $name, $value, $expires, is_ssl() );
		}

		$this->answers[ $user->ID ] = $known;

		return $known;
	}

	/** An HMAC of the account id, so the name says nothing about whose cookie it is. */
	public static function cookie_name( int $user_id ): string {
		return self::COOKIE_PREFIX . substr( hash_hmac( 'sha256', 'name|' . $user_id, wp_salt( 'logged_in' ) ), 0, 32 );
	}

	/**
	 * An HMAC of the account id, login and a fragment of the password hash: another
	 * account's cookie never matches, and a password change makes every device new again.
	 */
	public static function cookie_value( \WP_User $user ): string {
		return hash_hmac(
			'sha256',
			'value|' . $user->ID . '|' . $user->user_login . '|' . RememberedDevice::password_fragment( (string) $user->user_pass ),
			wp_salt( 'logged_in' )
		);
	}

	/** The `$_COOKIE` read. */
	public function read_cookie( string $name ): ?string {
		if ( ! isset( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) {
			return null;
		}

		return sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
	}

	/**
	 * HttpOnly, `SameSite=Lax` ({@see CookieWriter}), on `COOKIE_DOMAIN` and the paths core's
	 * `logged_in` cookie uses.
	 */
	public function write_cookie( string $name, string $value, int $expires, bool $secure ): void {
		if ( headers_sent() ) {
			return;
		}

		foreach ( array_unique( array( COOKIEPATH, SITECOOKIEPATH ) ) as $path ) {
			CookieWriter::set( $name, $value, CookieWriter::options( $expires, $path, $secure ) );
		}
	}

	/** A family a message may print, or '' for one it may not (unknown, or free text). */
	public static function printable_family( string $family ): string {
		return UserAgentFamilies::FAMILY_OTHER !== $family && 1 === preg_match( self::FAMILY_PATTERN, $family ) ? $family : '';
	}
}
