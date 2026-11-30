<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * The IP blacklist's link between the installation's restricted key
 * ({@see RestrictedKey}) and the Trafficmind account it connects to: the panel
 * applies the account's IP blacklist policy to a linked key. A connect that sent
 * the key as proof ({@see self::link_proof()}) and was answered as linked records
 * the link; a disconnect the panel did not confirm while the key was linked is
 * recorded as unconfirmed.
 *
 * The link belongs to the registration it was made under: it is recorded with
 * that registration's time ({@see RestrictedKey::registered_at()}), so a key
 * handed back to registration, registered again or refused no longer reads as
 * linked. Both options are network-scoped. The link is read only on a connect
 * and a disconnect, so it is in
 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()} beside the
 * registration it names but not primed; the unlink marker is born network-scoped
 * and evicted by name on uninstall.
 */
class IpBlacklistKeyLink {

	/** The registration time ({@see RestrictedKey::registered_at()}) the link was made under. */
	public const OPTION_LINKED = DURABL_PREFIX . 'ip_blacklist_link';

	/**
	 * Set when an account was disconnected while the key was linked to it
	 * ({@see self::linked()}) and the panel did not confirm the disconnect: the panel
	 * may still apply the account's policy to the key. Cleared by the next
	 * successful connect.
	 */
	public const OPTION_UNLINK_UNCONFIRMED = DURABL_PREFIX . 'ip_blacklist_unlink_unconfirmed';

	/** Whether the key's current registration is linked to the connected account. */
	public static function linked(): bool {
		if ( ! RestrictedKey::usable() ) {
			return false;
		}
		$linked_at = NetworkOptions::get( self::OPTION_LINKED, false );
		return is_numeric( $linked_at ) && RestrictedKey::registered_at() === (int) $linked_at;
	}

	/**
	 * Record whether the account connection carries the link. A link is recorded only
	 * while the key is registered, and only for that registration.
	 */
	public static function mark_linked( bool $linked ): void {
		if ( ! $linked ) {
			// The copy-up re-runs on every update, so a cleared link drops its source row too.
			NetworkOptions::purge( self::OPTION_LINKED );
			return;
		}
		if ( ! RestrictedKey::usable() ) {
			return;
		}
		NetworkOptions::update( self::OPTION_LINKED, RestrictedKey::registered_at(), false );
	}

	/**
	 * The key to prove the registration with while connecting an account, or `''`
	 * when there is no registration to link — none yet, one the panel refused, or
	 * a key the IP blacklist routes refused for good ({@see IpBlacklistKeyRefusal}),
	 * which the VPN screen may have registered again. The caller also requires the
	 * IP blacklist consent ({@see \Durabl\Plugin\Service\TrafficmindService}).
	 */
	public static function link_proof(): string {
		return RestrictedKey::usable() && ! IpBlacklistKeyRefusal::refused() ? RestrictedKey::key() : '';
	}

	public static function mark_unlink_unconfirmed(): void {
		NetworkOptions::update( self::OPTION_UNLINK_UNCONFIRMED, time(), false );
	}

	public static function clear_unlink_unconfirmed(): void {
		NetworkOptions::delete( self::OPTION_UNLINK_UNCONFIRMED );
	}

	public static function unlink_unconfirmed(): bool {
		return (int) NetworkOptions::get( self::OPTION_UNLINK_UNCONFIRMED, 0 ) > 0;
	}
}
