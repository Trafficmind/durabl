<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The Login Security settings that belong to no single method: how long an account has
 * to satisfy a requirement, which addresses are exempt from one, and the two login-form
 * conveniences beside them.
 *
 * Network-scoped like the rest of the tab — one `wp_users`, one login form, one answer,
 * chosen on a page only the network administrator is served.
 */
final class GeneralPolicy {

	/**
	 * {@see self::request_trusted()}'s answers, keyed by address and list.
	 *
	 * @var array<string, bool>
	 */
	private static $trusted = array();

	/**
	 * Days an account has to satisfy a `required` policy before it is enforced.
	 *
	 * Read by {@see \Durabl\Plugin\LoginSecurity\MethodRequirement}, which is what
	 * paces the sign-in gate. The one setting on this card whose wrong value locks people
	 * out, which is why it has a ceiling and why an administrator can override it for one
	 * account (`MethodRequirement::grant()`).
	 */
	public const OPTION_GRACE_DAYS = DURABL_PREFIX . 'login_security_grace_days';

	/** Default days of grace — long enough to reach someone who signs in weekly. */
	public const DEFAULT_GRACE_DAYS = 10;

	/** Refused above this: a grace period measured in months is not a grace period. */
	public const MAX_GRACE_DAYS = 99;

	/**
	 * Trusted addresses, as IPs or CIDR ranges: a sign-in or registration from one of
	 * them skips the second factor, the enrolment requirement, "passkeys only" and
	 * reCAPTCHA.
	 *
	 * Read through {@see self::request_trusted()} and nowhere else on the request path.
	 * The login limit and the WAF do not read it — they answer to the Access Rules
	 * allowlist.
	 */
	public const OPTION_ALLOWLIST = DURABL_PREFIX . 'login_security_allowlist';

	/**
	 * Whether XML-RPC authentication is refused outright.
	 *
	 * Enforced through core's own `xmlrpc_enabled` filter, which gates exactly the
	 * methods that authenticate and leaves pingbacks alone. It **outranks**
	 * {@see \Durabl\Plugin\TwoFactor\TwoFactorPolicy::OPTION_XMLRPC_REQUIRED}: with
	 * no authentication at all there is no sign-in for a second factor to guard.
	 */
	public const OPTION_XMLRPC_AUTH_DISABLED = DURABL_PREFIX . 'login_security_xmlrpc_auth_disabled';

	/** Whether the Users screen gains a "Last login" column. Default on. */
	public const OPTION_LAST_LOGIN_COLUMN = DURABL_PREFIX . 'login_security_last_login_column';

	/**
	 * Whether an administrator is emailed after signing in from a device not seen before
	 * ({@see NewDeviceAlert}). Default off.
	 *
	 * Born network-scoped, so outside `NetworkOptionsMigrator::keys()` and `prime_keys()`:
	 * there is no per-blog copy to carry up, and it is read only on a sign-in. The
	 * uninstall's `sitemeta` sweep reaches it by prefix and evicts its cache entry by name.
	 */
	public const OPTION_NEW_DEVICE_ALERT = DURABL_PREFIX . 'login_security_new_device_alert';

	public const DEFAULT_XMLRPC_AUTH_DISABLED = false;
	public const DEFAULT_LAST_LOGIN_COLUMN    = true;
	public const DEFAULT_NEW_DEVICE_ALERT     = false;

	public static function grace_days(): int {
		$stored = NetworkOptions::get( self::OPTION_GRACE_DAYS, null );

		return null === $stored ? self::DEFAULT_GRACE_DAYS : self::clamp_grace( (int) $stored );
	}

	public static function set_grace_days( int $days ): bool {
		return NetworkOptions::put( self::OPTION_GRACE_DAYS, self::clamp_grace( $days ), false );
	}

	/**
	 * The stored allowlist, every entry already a valid IP or range.
	 *
	 * @return string[]
	 */
	public static function allowlist(): array {
		$stored = NetworkOptions::get( self::OPTION_ALLOWLIST, array() );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		return array_values( array_filter( array_map( 'strval', $stored ), array( IpUtil::class, 'is_valid_range' ) ) );
	}

	/**
	 * Replace the stored allowlist.
	 *
	 * @param string[] $entries
	 */
	public static function set_allowlist( array $entries ): bool {
		return NetworkOptions::put( self::OPTION_ALLOWLIST, self::normalize_allowlist( $entries ), false );
	}

	/**
	 * Whether an address is on the trusted list.
	 *
	 * A pure answer about the address it is given; the sign-in path asks
	 * {@see self::request_trusted()}, which resolves the address for it.
	 */
	public static function allows( string $ip ): bool {
		$list = self::allowlist();

		return array() !== $list && IpUtil::in_ranges( $ip, $list );
	}

	/**
	 * Whether this request comes from a trusted address — the one predicate every
	 * Login Security gate that honours the list asks.
	 *
	 * The address comes from `Http\Request`, the singleton every firewall layer resolves
	 * its client from, so an installation behind a declared proxy matches the visitor and
	 * not its own load balancer. An empty list, an address that could not be resolved,
	 * and one the resolver cannot vouch for ({@see Request::is_ip_vouched()} — a header
	 * from a peer that is not a declared proxy, or a proxy or CDN edge every visitor shares)
	 * trust nobody: this list skips a second factor, so a guess is not enough.
	 *
	 * Cached for the request, keyed by the address and the list it was matched against,
	 * so a save inside the same request is never answered from a stale entry.
	 */
	public static function request_trusted(): bool {
		$list = self::allowlist();

		if ( array() === $list ) {
			return false;
		}

		$request = Request::instance();
		$ip      = $request->get_ip();

		// An address the client could have chosen relaxes nothing: with a header source
		// and no declared proxy, `X-Real-IP: <a listed address>` would skip the factor.
		if ( '' === $ip || ! $request->is_ip_vouched() ) {
			return false;
		}

		$key = $ip . "\n" . implode( ',', $list );

		if ( ! array_key_exists( $key, self::$trusted ) ) {
			self::$trusted[ $key ] = IpUtil::in_ranges( $ip, $list );
		}

		return self::$trusted[ $key ];
	}

	public static function xmlrpc_auth_disabled(): bool {
		return '1' === (string) NetworkOptions::get( self::OPTION_XMLRPC_AUTH_DISABLED, (string) (int) self::DEFAULT_XMLRPC_AUTH_DISABLED );
	}

	public static function set_xmlrpc_auth_disabled( bool $disabled ): bool {
		return NetworkOptions::put( self::OPTION_XMLRPC_AUTH_DISABLED, $disabled ? '1' : '0', true );
	}

	public static function last_login_column(): bool {
		return '0' !== (string) NetworkOptions::get( self::OPTION_LAST_LOGIN_COLUMN, (string) (int) self::DEFAULT_LAST_LOGIN_COLUMN );
	}

	public static function set_last_login_column( bool $shown ): bool {
		return NetworkOptions::put( self::OPTION_LAST_LOGIN_COLUMN, $shown ? '1' : '0', false );
	}

	public static function new_device_alert(): bool {
		return '1' === (string) NetworkOptions::get( self::OPTION_NEW_DEVICE_ALERT, (string) (int) self::DEFAULT_NEW_DEVICE_ALERT );
	}

	public static function set_new_device_alert( bool $enabled ): bool {
		return NetworkOptions::put( self::OPTION_NEW_DEVICE_ALERT, $enabled ? '1' : '0', false );
	}

	/**
	 * The submitted list as it is stored: trimmed, blanks and repeats dropped, order
	 * kept. Entries that are not an address or a range are **left in** for the caller to
	 * refuse — dropping them silently would answer a save with a shorter list than the
	 * operator typed and no word about which line went.
	 *
	 * @param string[] $entries
	 * @return string[]
	 */
	public static function normalize_allowlist( array $entries ): array {
		$seen = array();

		foreach ( $entries as $entry ) {
			$entry = trim( (string) $entry );

			if ( '' !== $entry ) {
				$seen[ $entry ] = true;
			}
		}

		return array_keys( $seen );
	}

	/**
	 * The entries of a submitted list that are neither an address nor a range.
	 *
	 * @param string[] $entries
	 * @return string[]
	 */
	public static function invalid_allowlist_entries( array $entries ): array {
		return array_values(
			array_filter(
				self::normalize_allowlist( $entries ),
				static function ( string $entry ): bool {
					return ! IpUtil::is_valid_range( $entry );
				}
			)
		);
	}

	private static function clamp_grace( int $days ): int {
		return max( 0, min( self::MAX_GRACE_DAYS, $days ) );
	}
}
