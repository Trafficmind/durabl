<?php

namespace Durabl\Plugin\Admin;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * "WooCommerce is active, but its forms are not protected" — shown while WooCommerce
 * runs within the switch's reach and the Login Security WooCommerce integration is off,
 * so the shop's login and registration forms get neither reCAPTCHA nor the second factor.
 *
 * Shown where the switch lives — the network admin on a network, the one admin on
 * single-site — to those who can change it, like {@see RecaptchaNotice}.
 *
 * **On a network the question is the network's, not the main site's.** The network
 * admin runs in the main site's context, so `class_exists( 'WooCommerce' )` there only
 * says whether the main site loads it; a network whose shop runs on a subsite alone
 * would never see the notice. The answer is therefore "active on any blog of this
 * network": network-active, or listed in some blog's `active_plugins`
 * ({@see self::woocommerce_on_network()}). That is a walk over the blogs, so it is
 * cached network-wide in a site transient ({@see self::NETWORK_PRESENCE_TRANSIENT}),
 * dropped whenever a plugin is activated or deactivated on any blog and otherwise
 * bounded by {@see self::NETWORK_PRESENCE_TTL} — the changes that raise no hook (a blog
 * deleted, a plugin directory removed) cost at most that long a stale notice. Single-site
 * keeps the plain `class_exists()` answer and never touches the cache.
 *
 * **Dismissible per administrator, for good.** Running the shop without the integration
 * is a legitimate choice, so once an administrator has seen the notice and dismissed it,
 * it stays dismissed for them; the acknowledgement is user meta
 * ({@see self::META_DISMISSED}), removed by the uninstaller's prefix sweep. Dismissal
 * follows {@see CriticalFindingsNotice}: a nonce-protected query argument, persisted on
 * `admin_init` and redirected away before any output.
 */
class WooCommerceIntegrationNotice {

	/** User meta: this administrator dismissed the notice. */
	public const META_DISMISSED = DURABL_PREFIX . 'woocommerce_notice_dismissed';

	/** Query argument that carries a dismissal, nonce-protected. */
	public const DISMISS_ARG = DURABL_PREFIX . 'dismiss_woocommerce_notice';

	/** Site transient: whether WooCommerce is active on any blog of this network, `'1'`/`'0'`. */
	public const NETWORK_PRESENCE_TRANSIENT = DURABL_PREFIX . 'woocommerce_on_network';

	/** Upper bound on a cached network answer that no plugin (de)activation refreshed. */
	public const NETWORK_PRESENCE_TTL = 12 * HOUR_IN_SECONDS;

	/** Context for the blog walk's log lines. */
	private const WALK_CONTEXT = 'woocommerce_integration_notice';

	/**
	 * WooCommerce's plugin file. Matched under any directory, as a plugin basename is
	 * `<directory>/<file>` and the directory is whatever the plugin was installed into
	 * (`woocommerce/` from the directory, anything from a hand-uploaded ZIP); the file
	 * name is WooCommerce's own. Extensions ship their own main files
	 * (`woocommerce-payments/woocommerce-payments.php`), so they never match.
	 */
	private const PLUGIN_FILE_PATTERN = '#^[^/]+/woocommerce\.php$#';

	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_dismiss' ) );

		// Fired on whichever blog a plugin is (de)activated on, network-wide included.
		add_action( 'activated_plugin', array( $this, 'forget_network_presence' ) );
		add_action( 'deactivated_plugin', array( $this, 'forget_network_presence' ) );

		// Exactly one of these fires per request; render() agrees with the admin serving it.
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'network_admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Persists a dismissal, then redirects to the same screen without the query
	 * argument so a refresh is a no-op.
	 */
	public function maybe_dismiss(): void {
		if ( ! isset( $_GET[ self::DISMISS_ARG ] ) || ! Scope::permitted( Scope::NETWORK ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified immediately below.
			return;
		}

		ActionLinkNonce::verify( self::DISMISS_ARG );

		update_user_meta( get_current_user_id(), self::META_DISMISSED, '1' );

		wp_safe_redirect( remove_query_arg( array( self::DISMISS_ARG, '_wpnonce' ) ) );
		exit;
	}

	/** Drops the cached network answer; the next render of the notice recomputes it. */
	public function forget_network_presence(): void {
		if ( Scope::network_installation() ) {
			delete_site_transient( self::NETWORK_PRESENCE_TRANSIENT );
		}
	}

	public function render(): void {
		if (
			! Scope::served_here( Scope::NETWORK )
			|| ! Scope::permitted( Scope::NETWORK )
			|| IntegrationPolicy::woocommerce()
			|| '' !== (string) get_user_meta( get_current_user_id(), self::META_DISMISSED, true )
			// Last: on a network a cache miss walks the blogs.
			|| ! self::woocommerce_in_reach()
		) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p><p><a href="%4$s">%5$s</a></p></div>',
			esc_html__( 'WooCommerce is active, but its login and registration forms are not protected by Login Security (reCAPTCHA, two-factor authentication)', 'durabl' ),
			esc_url( Scope::admin_url( Scope::NETWORK, 'admin.php?page=durabl-login-security&subpage=settings' ) ),
			esc_html__( 'Review the WooCommerce integration settings', 'durabl' ),
			esc_url( wp_nonce_url( add_query_arg( self::DISMISS_ARG, '1' ), self::DISMISS_ARG ) ),
			esc_html__( 'Dismiss', 'durabl' )
		);
	}

	/**
	 * Whether WooCommerce runs anywhere the switch applies: on single-site, loaded here;
	 * on a network, active on any of its blogs.
	 */
	private static function woocommerce_in_reach(): bool {
		// Loaded on the blog serving the screen is enough on its own, and costs nothing.
		if ( IntegrationPolicy::woocommerce_active() ) {
			return true;
		}

		if ( ! Scope::network_installation() ) {
			return false;
		}

		$cached = get_site_transient( self::NETWORK_PRESENCE_TRANSIENT );
		if ( '1' === $cached || '0' === $cached ) {
			return '1' === $cached;
		}

		$active = self::woocommerce_on_network();
		set_site_transient( self::NETWORK_PRESENCE_TRANSIENT, $active ? '1' : '0', self::NETWORK_PRESENCE_TTL );

		return $active;
	}

	/**
	 * Network-active, or active on some blog of this network. Past
	 * `wp_is_large_network()` the blogs are not walked ({@see NetworkSites::each_blog()}
	 * answers `null`), and the main site's own list stands in for theirs.
	 */
	private static function woocommerce_on_network(): bool {
		if ( self::lists_woocommerce( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) ) {
			return true;
		}

		$found   = false;
		$visited = NetworkSites::each_blog(
			static function () use ( &$found ): void {
				// The walk cannot be stopped; once found, the remaining blogs read nothing.
				if ( ! $found ) {
					$found = self::lists_woocommerce( (array) get_option( 'active_plugins', array() ) );
				}
			},
			self::WALK_CONTEXT
		);

		if ( null === $visited ) {
			return self::lists_woocommerce( (array) get_blog_option( Network::main_site_id(), 'active_plugins', array() ) );
		}

		return $found;
	}

	/**
	 * Whether a list of plugin basenames holds WooCommerce's ({@see self::PLUGIN_FILE_PATTERN}).
	 *
	 * @param array<int|string, mixed> $plugins Plugin basenames.
	 */
	private static function lists_woocommerce( array $plugins ): bool {
		foreach ( $plugins as $plugin ) {
			if ( is_string( $plugin ) && 1 === preg_match( self::PLUGIN_FILE_PATTERN, $plugin ) ) {
				return true;
			}
		}

		return false;
	}
}
