<?php

namespace Durabl\Plugin\LoginSecurity;

defined( 'ABSPATH' ) || exit;

/**
 * The one `setcookie()` call of the sign-in cookies: HttpOnly, `SameSite=Lax`, on
 * `COOKIE_DOMAIN`.
 *
 * `setcookie()` takes an options array, and with it `samesite`, from PHP 7.3 only. The
 * positional form every PHP accepts has no `samesite` parameter, so a writer that falls
 * back to it drops the attribute on every version, not only the old ones — which is how
 * the remembered-device and new-device cookies lost it. Before PHP 7.3 the attribute
 * therefore rides on the path, the one value PHP writes into the header unchecked there.
 */
final class CookieWriter {

	public const SAMESITE = 'Lax';

	/**
	 * The attributes of a sign-in cookie expiring at `$expires` on `$path`.
	 *
	 * @return array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: 'Lax'|'Strict'|'None'}
	 */
	public static function options( int $expires, string $path, bool $secure ): array {
		return array(
			'expires'  => $expires,
			'path'     => $path,
			'domain'   => defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : '',
			'secure'   => $secure,
			'httponly' => true,
			'samesite' => self::SAMESITE,
		);
	}

	/**
	 * Send the cookie: the options array on PHP 7.3+, the positional arguments before it.
	 *
	 * @param array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: 'Lax'|'Strict'|'None'} $options
	 */
	public static function set( string $name, string $value, array $options ): void {
		if ( PHP_VERSION_ID >= 70300 ) {
			setcookie( $name, $value, $options );
			return;
		}

		list( $expires, $path, $domain, $secure, $httponly ) = self::positional( $options );
		setcookie( $name, $value, $expires, $path, $domain, $secure, $httponly );
	}

	/**
	 * The arguments after the value that PHP before 7.3 takes, `samesite` carried on the path.
	 *
	 * @param array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: 'Lax'|'Strict'|'None'} $options
	 * @return array{0: int, 1: string, 2: string, 3: bool, 4: bool}
	 */
	public static function positional( array $options ): array {
		return array(
			$options['expires'],
			$options['path'] . '; samesite=' . $options['samesite'],
			$options['domain'],
			$options['secure'],
			$options['httponly'],
		);
	}
}
