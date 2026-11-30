<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Whether one account may change another account's sign-in methods — remove its second
 * factor or its passkeys, or give it back its password — on that account's behalf.
 *
 * Shared by every such action ({@see \Durabl\Plugin\TwoFactor\TwoFactorReset},
 * {@see PasskeyAccountReset}) and by the users tables that offer them, so a row never
 * offers an action its route would refuse.
 */
final class ManagedAccount {

	/**
	 * - Never one's own: an account that can still sign in changes its own methods on its
	 *   own Login Security tabs. It turns 2FA off on My 2FA with a current factor code, and
	 *   it removes its passkeys and turns password sign-in on or off on Passkeys within the
	 *   signed-in session. A reset of its own second factor here would skip that code, and
	 *   every action here is built for someone else's account: it ends all of the account's
	 *   sessions, emails the holder and logs the change as an administrator's action.
	 * - The network reach (`Scope::NETWORK`): a credential belongs to the account, and an
	 *   account signs in to every blog of the installation, so only whoever governs all of
	 *   them may change one — a super administrator on a network, an administrator on a
	 *   single site.
	 * - `edit_user` for the target, so core's own rules about who may manage whom apply.
	 * - On a network, a super administrator's account is managed by a super administrator
	 *   only. The reach above already means that; it is stated again so that a change to
	 *   the reach cannot quietly widen it.
	 */
	public static function manages( \WP_User $actor, \WP_User $target ): bool {
		if ( $actor->ID <= 0 || $actor->ID === $target->ID ) {
			return false;
		}

		if ( ! user_can( $actor, Scope::capability( Scope::NETWORK ) ) || ! user_can( $actor, 'edit_user', $target->ID ) ) {
			return false;
		}

		return ! ( is_multisite() && is_super_admin( $target->ID ) && ! is_super_admin( $actor->ID ) );
	}
}
