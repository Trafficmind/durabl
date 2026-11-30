<?php

namespace Durabl\Plugin\Notifications\Events\Login;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\LoginSecurity\DeviceRecognition;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\UserAgent\UserAgentFamilies;

defined( 'ABSPATH' ) || exit;

/**
 * What the Login Security events state the same way: the address, the time, the device, and
 * "once per account and hour".
 */
final class LoginEventFacts {

	/** Site-transient prefix of the once-per-window markers. */
	private const ONCE_PREFIX = DURABL_PREFIX . 'notify_once_';

	/**
	 * An address as the message may print it: the Live Traffic privacy switch holds for the
	 * email too, so no full address while it is on.
	 */
	public static function ip( string $ip ): string {
		return LiveTrafficSettingsService::anonymize_ip() ? IpUtil::anonymize( $ip ) : $ip;
	}

	/** The address of this request, as {@see self::ip()} prints it. */
	public static function request_ip(): string {
		return self::ip( Request::instance()->get_ip() );
	}

	/**
	 * The account's login as the message may print it. WordPress allows an email address as a login, and no event
	 * carries an email address (the data leaves the site): such a login is replaced by the display name, or by
	 * "User #id" when that is an address too.
	 *
	 * @param \WP_User $user The account.
	 */
	public static function login( $user ): string {
		$login = (string) $user->user_login;
		if ( false === strpos( $login, '@' ) ) {
			return $login;
		}
		$name = self::display_name( $user );
		if ( '' !== $name ) {
			return $name;
		}

		return 'User #' . (int) $user->ID;
	}

	/**
	 * The account's display name as the message may print it: '' when it is empty or looks like an email address.
	 *
	 * @param \WP_User $user The account.
	 */
	public static function display_name( $user ): string {
		$name = trim( (string) ( $user->display_name ?? '' ) );

		return false === strpos( $name, '@' ) ? $name : '';
	}

	/**
	 * An email address as an event may carry it: the first character of its name and of its domain, `***` for the
	 * rest and the top-level domain (`jane@example.com` → `j***@e***.com`), so neither the address nor its length leaves
	 * the site. '' for anything that is not an address.
	 */
	public static function masked_address( string $address ): string {
		if ( 1 !== preg_match( '/^(.)[^@]*@(.)[^@]*(\.[^.@]+)$/u', $address, $parts ) ) {
			return '';
		}

		return $parts[1] . '***@' . $parts[2] . '***' . $parts[3];
	}

	/** UTC mysql timestamp. */
	public static function now(): string {
		return current_time( 'mysql', true );
	}

	/**
	 * The browser and operating system families of this request as plain words (`browser`, `os`),
	 * each left out when the parser cannot name it. Facts only: the template words them, in its
	 * own language. Free text from the header never gets through
	 * ({@see DeviceRecognition::printable_family()}).
	 *
	 * @return array{browser?: string, os?: string}
	 */
	public static function device_families(): array {
		return self::device_families_of( Request::instance()->get_user_agent() );
	}

	/**
	 * The browser and operating system families of a stored user agent, as {@see self::device_families()} states them.
	 *
	 * @return array{browser?: string, os?: string}
	 */
	public static function device_families_of( string $user_agent ): array {
		$families = UserAgentFamilies::of( UserAgentFamilies::normalize_raw( $user_agent ) );
		$out      = array();
		$browser  = DeviceRecognition::printable_family( $families->browser );
		$os       = DeviceRecognition::printable_family( $families->os );
		if ( '' !== $browser ) {
			$out['browser'] = $browser;
		}
		if ( '' !== $os ) {
			$out['os'] = $os;
		}

		return $out;
	}

	/**
	 * True for the first caller of a window, false for the rest: a flood about one account
	 * must not spend the installation's alert limit on the same message. The marker is a
	 * network-wide transient that expires by itself.
	 */
	public static function first_in_window( string $scope, string $key, int $seconds ): bool {
		$name = self::ONCE_PREFIX . substr( md5( $scope . '|' . $key ), 0, 20 );

		if ( false !== get_site_transient( $name ) ) {
			return false;
		}

		set_site_transient( $name, 1, $seconds );

		return true;
	}
}
