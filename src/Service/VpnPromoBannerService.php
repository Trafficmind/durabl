<?php

namespace Durabl\Plugin\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the current WordPress login session should see the VPN promo banner.
 * The user meta remembers one dismissed session per user, by the SHA-256 of its
 * token, so a new sign-in shows the banner again. The session list itself is
 * never written: rewriting it from this request's copy could bring back sessions
 * another request has just destroyed.
 */
class VpnPromoBannerService {

	/** SHA-256 hash of the session token for which this user dismissed the banner. */
	public const META_DISMISSED_SESSION = DURABL_PREFIX . 'vpn_promo_banner_dismissed_session';

	/**
	 * Whether the banner is shown in the current session.
	 *
	 * @return array{show: bool}
	 */
	public static function state(): array {
		$user_id = get_current_user_id();
		$token   = (string) wp_get_session_token();

		if ( $user_id <= 0 || '' === $token ) {
			return array( 'show' => false );
		}

		$dismissed = (string) get_user_meta( $user_id, self::META_DISMISSED_SESSION, true );

		return array(
			'show' => ! hash_equals( self::session_hash( $token ), $dismissed ),
		);
	}

	/**
	 * Hide the banner for the rest of the current session.
	 *
	 * @return array{show: bool}
	 */
	public static function dismiss(): array {
		$user_id = get_current_user_id();
		$token   = (string) wp_get_session_token();

		if ( $user_id > 0 && '' !== $token ) {
			update_user_meta( $user_id, self::META_DISMISSED_SESSION, self::session_hash( $token ) );
		}

		return self::state();
	}

	private static function session_hash( string $token ): string {
		return hash( 'sha256', $token );
	}
}
