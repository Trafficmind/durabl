<?php
namespace Durabl\Plugin\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Verifies the nonce of an admin link the plugin prints (the Dismiss links of its
 * admin notices), the way `check_admin_referer()` does for a named action, and
 * refuses a link that does not verify in the plugin's own words.
 *
 * Core's refusal is `wp_nonce_ays()`, whose text cannot be changed without
 * filtering core's translations; this one keeps its 403 and its link back.
 */
final class ActionLinkNonce {

	/** The query argument the nonce travels in, as for `check_admin_referer()`. */
	public const FIELD = '_wpnonce';

	/**
	 * Returns when the request carries a valid nonce for `$action`, and stops the
	 * request otherwise.
	 *
	 * Fires core's `check_admin_referer` action like `check_admin_referer()` does, so a
	 * plugin that watches failed nonces still sees these.
	 *
	 * @param string $action The nonce action the link was created for.
	 */
	public static function verify( string $action ): void {
		$nonce = isset( $_REQUEST[ self::FIELD ] ) && is_string( $_REQUEST[ self::FIELD ] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce itself, read to be verified below.
			? sanitize_text_field( wp_unslash( $_REQUEST[ self::FIELD ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce itself, read to be verified below.
			: '';

		$result = wp_verify_nonce( $nonce, $action );

		do_action( 'check_admin_referer', $action, $result ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own action.

		if ( (bool) $result ) {
			return;
		}

		wp_die(
			esc_html__( 'The link you followed has expired', 'durabl' ),
			'',
			array(
				'response'  => 403,
				'back_link' => true,
			)
		);
		// @phpstan-ignore deadCode.unreachable (a `wp_die_handler` may return; the request must stop either way.)
		exit;
	}
}
