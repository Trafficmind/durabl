<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the Login Security menu entry is offered on the admin being rendered.
 *
 * Wherever the page carries only the two personal tabs (Passkeys, My 2FA) — any
 * **subsite** screen, and any account without `manage_options` on single-site, which
 * TM-2832 let in under `read` — passkeys and 2FA both switched off installation-wide
 * leave it nothing to show, and the entry is withheld unless the administrator chose
 * to keep it ({@see self::OPTION_ALWAYS_SHOW}). An administrator on the network admin
 * or on single-site always keeps it: that is where the passkey and 2FA switches and
 * this option are set, and hiding the page there would leave no screen to turn them
 * back on.
 *
 * Presentation only. The page's routes are not closed by it — the personal routes are
 * governed by passkeys and 2FA being off themselves, and a credential already on file
 * stays listable and deletable over them ({@see PasskeyPolicy::passkeys_enabled()}).
 * That is also why this check lives in `Admin::visible_pages()` and not in
 * {@see \Durabl\Plugin\Access\SubsiteAccessPolicy}, whose page list is what the
 * route half derives from.
 *
 * Read only while the admin menu is built, never on the request path.
 */
final class LoginSecurityMenu {

	/**
	 * Keep the entry on subsites when passkeys and 2FA are both off. Absent means off.
	 *
	 * **Network-scoped** ({@see NetworkOptions}), set from the Brute Force Protection
	 * card on a tab only the network administrator is served, and born network-scoped like the other
	 * `login_*` keys, so it is outside `NetworkOptionsMigrator::keys()` (nothing to copy
	 * up) and outside the request-path prime (only a menu build reads it). The
	 * uninstaller's `sitemeta` sweep reaches it by prefix.
	 */
	public const OPTION_ALWAYS_SHOW = DURABL_PREFIX . 'login_security_always_show';

	public const DEFAULT_ALWAYS_SHOW = false;

	public static function always_show(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ALWAYS_SHOW, self::DEFAULT_ALWAYS_SHOW );
	}

	public static function save_always_show( bool $always_show ): bool {
		return NetworkOptions::update( self::OPTION_ALWAYS_SHOW, $always_show ? 1 : 0, false );
	}

	/**
	 * Whether the admin being rendered registers the Login Security page. Cheapest
	 * first: the passkey and 2FA switches ride in the prime, and "Always show" — cold,
	 * a SELECT of its own — is read only when both are off, the one case it decides.
	 */
	public static function shown_here(): bool {
		if ( Scope::served_here( Scope::NETWORK ) && Scope::permitted( Scope::SITE ) ) {
			return true;
		}

		return PasskeyPolicy::passkeys_enabled()
			|| TwoFactorPolicy::two_factor_enabled()
			|| self::always_show();
	}
}
