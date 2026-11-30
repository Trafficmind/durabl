<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the IP blacklist routes refuse the installation's restricted key
 * ({@see RestrictedKey}) for good. A 401 on those routes hands the key back to
 * registration, which reactivates a key the panel retired; a second one within
 * {@see self::GUARD_SECONDS} of that hand-back means the routes still refuse a
 * registered key (the account it is linked to may no longer hold one), so
 * registering again would only repeat. The layer then stops using the key until
 * uninstall, while the key itself stays usable for the VPN promo codes: only the
 * IP blacklist's own refusals count here.
 *
 * Network-scoped and born there. {@see self::refused()} is read by
 * {@see \Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall::is_enabled()} on every
 * request without an account, so the option is in
 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::prime_keys()}, and in
 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()} beside the key
 * it describes.
 */
class IpBlacklistKeyRefusal {

	/** `{handed_back_at, refused_at}`: the IP blacklist's last hand-back of the key, and when it became final. */
	public const OPTION = DURABL_PREFIX . 'ip_blacklist_key_refusal';

	/** How soon after a hand-back a second 401 on the IP blacklist routes is final. */
	public const GUARD_SECONDS = DAY_IN_SECONDS;

	/** Single-site autoload: read on every request without an account. */
	private const AUTOLOAD = true;

	/** Whether the IP blacklist routes refused the key for good. */
	public static function refused(): bool {
		$record = NetworkOptions::get( self::OPTION, array() );
		return is_array( $record ) && ! empty( $record['refused_at'] );
	}

	/**
	 * A 401 on the IP blacklist routes handed the key back to registration. Decided
	 * on a fresh read, as another request may have recorded one since this one's
	 * copy was cached.
	 *
	 * @return bool Whether this made the refusal final.
	 */
	public static function record_hand_back(): bool {
		NetworkOptions::flush_cache( self::OPTION );
		if ( self::refused() ) {
			return true;
		}

		$record = NetworkOptions::get( self::OPTION, array() );
		$last   = is_array( $record ) ? (int) ( $record['handed_back_at'] ?? 0 ) : 0;
		$now    = time();
		$final  = $last > 0 && $now - $last < self::GUARD_SECONDS;

		NetworkOptions::update(
			self::OPTION,
			$final ? array(
				'handed_back_at' => $last,
				'refused_at'     => $now,
			) : array( 'handed_back_at' => $now ),
			self::AUTOLOAD
		);

		return $final;
	}
}
