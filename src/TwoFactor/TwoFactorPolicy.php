<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Whether this installation asks for a second factor at all.
 *
 * The installation's decision, not the account's: one `wp_users` table, one login form,
 * one answer — set on a tab only the network administrator is served (Login Security →
 * Settings). Per blog it would be a switch a subsite administrator can neither see nor
 * reach, over user meta that is installation-wide anyway.
 *
 * **It is a pause, not a teardown**, exactly like
 * {@see \Durabl\Plugin\LoginSecurity\PasskeyPolicy::passkeys_enabled()}: nothing
 * stored is deleted, so switching back on returns every account the factor it set up,
 * its backup codes and its bound address. What the switch closes is everything that
 * *creates* a factor or *demands* one; what it deliberately leaves open is
 * {@see TwoFactorService::disable()}, the one action whose whole purpose is to leave.
 */
final class TwoFactorPolicy {

	/**
	 * Network-scoped. Absent means **on**: 2FA shipped enabled, and an install that never
	 * opens the tab keeps the protection it already had.
	 */
	public const OPTION_ENABLED = DURABL_PREFIX . 'two_factor_enabled';

	/**
	 * Which roles may or must use 2FA — `role => policy`, absent roles `optional`.
	 * {@see \Durabl\Plugin\LoginSecurity\MethodPolicy} owns what the map means.
	 */
	public const OPTION_ROLES = DURABL_PREFIX . 'two_factor_roles';

	/**
	 * Whether an account may ask to skip the code on a device for 30 days.
	 *
	 * Read by {@see RememberedDevice} on every check and by the code step that offers the
	 * checkbox, so turning it off reaches cookies already sitting in browsers rather than
	 * waiting for the next sign-in. Off by default.
	 */
	public const OPTION_REMEMBER_DEVICE = DURABL_PREFIX . 'two_factor_remember_device';

	/**
	 * Whether an account with 2FA may authenticate over XML-RPC at all.
	 *
	 * On by default, which is what `LoginChallenge` has always done: XML-RPC carries no
	 * way to ask for a code, so a second factor there can only be a refusal. Turning it
	 * off is the documented escape hatch for the WordPress app, Jetpack and anything else
	 * speaking XML-RPC — it lets the password alone through for those accounts, which is
	 * why the card says so rather than presenting it as a neutral preference.
	 */
	public const OPTION_XMLRPC_REQUIRED = DURABL_PREFIX . 'two_factor_xmlrpc_required';

	public const DEFAULT_ENABLED         = true;
	public const DEFAULT_REMEMBER_DEVICE = false;
	public const DEFAULT_XMLRPC_REQUIRED = true;

	/**
	 * Whether 2FA is offered on this installation.
	 *
	 * Read on the sign-in path as well as behind REST, which is why it is an option
	 * rather than a query: it rides the autoloaded set on single-site and the `sitemeta`
	 * prime on a network, so asking costs nothing a request was not paying.
	 */
	public static function two_factor_enabled(): bool {
		return '0' !== (string) NetworkOptions::get( self::OPTION_ENABLED, (string) (int) self::DEFAULT_ENABLED );
	}

	public static function set_two_factor_enabled( bool $enabled ): bool {
		return NetworkOptions::put( self::OPTION_ENABLED, $enabled ? '1' : '0', true );
	}

	/** Whether a device may be remembered for 30 days. Default off. */
	public static function remember_device(): bool {
		return '1' === (string) NetworkOptions::get( self::OPTION_REMEMBER_DEVICE, (string) (int) self::DEFAULT_REMEMBER_DEVICE );
	}

	public static function set_remember_device( bool $enabled ): bool {
		return NetworkOptions::put( self::OPTION_REMEMBER_DEVICE, $enabled ? '1' : '0', false );
	}

	/** Whether a 2FA account is refused over XML-RPC. Default on. */
	public static function xmlrpc_requires_2fa(): bool {
		return '0' !== (string) NetworkOptions::get( self::OPTION_XMLRPC_REQUIRED, (string) (int) self::DEFAULT_XMLRPC_REQUIRED );
	}

	public static function set_xmlrpc_requires_2fa( bool $required ): bool {
		return NetworkOptions::put( self::OPTION_XMLRPC_REQUIRED, $required ? '1' : '0', true );
	}
}
