<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Waf\LoginLimit\UndeclaredProxySignal;

defined( 'ABSPATH' ) || exit;

/**
 * The wp-admin notice raised once a failed sign-in has arrived through a proxy nobody
 * declared ({@see UndeclaredProxySignal}), one per preset on record: behind it every
 * visitor shares the proxy's address, so brute force protection counts that address per
 * username only, and every other IP-based rule sees the proxy instead of the visitor. Dismissing it answers that
 * the site is not behind that CDN, after which its ranges are counted per address again
 * ({@see UndeclaredProxySignal::dismissed_presets()}); the other preset's notice, if any,
 * is unaffected.
 *
 * Shown where IP detection is configured — the network admin on a network, the one
 * admin on single-site — to those who can change it, exactly as menu registration
 * decides ({@see Scope::served_here()}, {@see Scope::permitted()}). On a subsite it
 * would point at a screen its administrator does not have.
 *
 * **Dismissed for everyone, not per administrator** (unlike
 * {@see CriticalFindingsNotice}): the answer is about the installation's network path
 * — "this site is not behind that CDN; whoever came through it relayed the request" —
 * and one administrator giving it settles it. The dismissal is persisted on
 * `admin_init`, before any output, and redirected away so a refresh cannot re-apply it.
 */
class UndeclaredProxyNotice {

	/** Query arg that carries a dismissal — the preset key it answers for — nonce-protected. */
	public const DISMISS_ARG = DURABL_PREFIX . 'dismiss_undeclared_proxy';

	/** The screen the notice sends the operator to: Tools → IP Detection. */
	public const IP_DETECTION_PATH = 'admin.php?page=durabl-tools&subpage=ip-detection';

	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_dismiss' ) );

		// Exactly one of these fires per request; render() agrees with the context.
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'network_admin_notices', array( $this, 'render' ) );
	}

	public function maybe_dismiss(): void {
		if ( ! isset( $_GET[ self::DISMISS_ARG ] ) || ! Scope::permitted( Scope::NETWORK ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified immediately below.
			return;
		}

		ActionLinkNonce::verify( self::DISMISS_ARG );

		UndeclaredProxySignal::dismiss( sanitize_key( wp_unslash( $_GET[ self::DISMISS_ARG ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by ActionLinkNonce::verify() above.

		wp_safe_redirect( remove_query_arg( array( self::DISMISS_ARG, '_wpnonce' ) ) );
		exit;
	}

	public function render(): void {
		if ( ! Scope::served_here( Scope::NETWORK ) || ! Scope::permitted( Scope::NETWORK ) ) {
			return;
		}

		foreach ( UndeclaredProxySignal::pending() as $pending ) {
			self::render_one( $pending );
		}
	}

	/**
	 * One preset's notice, with a dismissal that answers for that preset alone.
	 *
	 * @param array{peer: string, preset: string, label: string, at: int} $pending
	 */
	private static function render_one( array $pending ): void {
		$message = sprintf(
			/* translators: 1: IP address failed sign-ins arrived from, 2: CDN name, e.g. "Cloudflare" */
			__( 'Failed sign-ins are reaching this site from %1$s, an address in %2$s\'s published ranges, but the %2$s preset is not selected in IP detection. If this site is behind %2$s, select the preset in Tools → IP Detection: until then every visitor behind it shares that address, so brute force protection counts its failures per username, and IP-based rules see the proxy instead of the visitor. If it is not, dismiss this notice: requests from %2$s\'s addresses are then counted per address, since anyone can relay a request through %2$s.', 'durabl' ),
			$pending['peer'],
			$pending['label']
		);

		printf(
			'<div class="notice notice-warning"><p>%1$s</p><p><a href="%2$s">%3$s</a> | <a href="%4$s">%5$s</a></p></div>',
			esc_html( $message ),
			esc_url( Scope::admin_url( Scope::NETWORK, self::IP_DETECTION_PATH ) ),
			esc_html__( 'Review Tools → IP Detection', 'durabl' ),
			esc_url( wp_nonce_url( add_query_arg( self::DISMISS_ARG, $pending['preset'] ), self::DISMISS_ARG ) ),
			esc_html__( 'Dismiss', 'durabl' )
		);
	}
}
