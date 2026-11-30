<?php

namespace Durabl\Plugin\LoginSecurity\WooCommerce;

use Durabl\Plugin\Admin\Admin;
use Durabl\Plugin\LoginSecurity\CustomerSurface;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Adds Passkeys and 2FA after Account details in WooCommerce's My Account menu.
 *
 * Availability follows CustomerSurface; unavailable signed-in endpoints return 404.
 * Rewrite rules refresh independently per blog when the network setting changes.
 */
class AccountEndpoints {

	/**
	 * The {@see IntegrationPolicy::OPTION_ENDPOINTS_GENERATION} this blog's rewrite rules
	 * were last built for. Per blog and autoloaded: it is compared on every request of a
	 * blog running WooCommerce.
	 */
	public const OPTION_STAMP = DURABL_PREFIX . 'account_endpoints_generation';

	private const NAV_STYLE = 'durabl-account-menu';

	/** WooCommerce's "Account details" entry, which the two entries follow. */
	private const AFTER = 'edit-account';

	/** @var CustomerSurface */
	private $surface;

	public function __construct( CustomerSurface $surface ) {
		$this->surface = $surface;
	}

	/** Whether the entries are offered on this blog: the setting is effective and WooCommerce runs. */
	public static function applies(): bool {
		return IntegrationPolicy::account_menus() && IntegrationPolicy::woocommerce_active();
	}

	public function register(): void {
		add_filter( 'woocommerce_get_query_vars', array( $this, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_items' ) );
		add_action( 'woocommerce_account_' . CustomerSurface::ENDPOINT_PASSKEYS . '_endpoint', array( $this, 'passkeys_content' ), 10, 0 );
		add_action( 'woocommerce_account_' . CustomerSurface::ENDPOINT_TWO_FACTOR . '_endpoint', array( $this, 'two_factor_content' ), 10, 0 );
		add_filter( 'woocommerce_endpoint_' . CustomerSurface::ENDPOINT_PASSKEYS . '_title', array( $this, 'passkeys_title' ), 10, 0 );
		add_filter( 'woocommerce_endpoint_' . CustomerSurface::ENDPOINT_TWO_FACTOR . '_title', array( $this, 'two_factor_title' ), 10, 0 );
		add_action( 'template_redirect', array( $this, 'refuse_unavailable' ), 10, 0 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_menu_style' ), 10, 0 );
	}

	/**
	 * `woocommerce_get_query_vars`: both endpoints, under their own names.
	 *
	 * @param array<string, string>|mixed $vars
	 * @return array<string, string>|mixed
	 */
	public function query_vars( $vars ) {
		if ( ! is_array( $vars ) ) {
			return $vars;
		}

		foreach ( CustomerSurface::ENDPOINTS as $endpoint ) {
			$vars[ $endpoint ] = $endpoint;
		}

		return $vars;
	}

	/**
	 * The two entries after "Account details" — appended where the shop has none — and only
	 * the sections offered to the account.
	 *
	 * @param array<string, string>|mixed $items
	 * @return array<string, string>|mixed
	 */
	public function menu_items( $items ) {
		if ( ! is_array( $items ) || ! is_user_logged_in() ) {
			return $items;
		}

		$user  = wp_get_current_user();
		$added = array();

		foreach ( CustomerSurface::ENDPOINTS as $section => $endpoint ) {
			if ( $this->surface->available( $user, $section ) ) {
				$added[ $endpoint ] = CustomerSurface::SECTION_PASSKEYS === $section
					? __( 'Durabl Passkeys', 'durabl' )
					: __( 'Durabl 2FA', 'durabl' );
			}
		}

		if ( array() === $added ) {
			return $items;
		}

		$position = array_search( self::AFTER, array_keys( $items ), true );

		if ( false === $position ) {
			return $items + $added;
		}

		return array_slice( $items, 0, $position + 1, true ) + $added + array_slice( $items, $position + 1, null, true );
	}

	public function passkeys_content(): void {
		echo wp_kses_post( $this->surface->render( CustomerSurface::SECTION_PASSKEYS ) );
	}

	public function two_factor_content(): void {
		echo wp_kses_post( $this->surface->render( CustomerSurface::SECTION_TWO_FACTOR ) );
	}

	public function passkeys_title(): string {
		return self::label( CustomerSurface::SECTION_PASSKEYS );
	}

	public function two_factor_title(): string {
		return self::label( CustomerSurface::SECTION_TWO_FACTOR );
	}

	/**
	 * `template_redirect`: a 404 for an endpoint whose section is not offered to the
	 * signed-in account. A visitor is left to WooCommerce, which shows its login form on
	 * every My Account endpoint.
	 */
	public function refuse_unavailable(): void {
		if ( ! is_user_logged_in() || ! function_exists( 'is_wc_endpoint_url' ) ) {
			return;
		}

		foreach ( CustomerSurface::ENDPOINTS as $section => $endpoint ) {
			if ( ! is_wc_endpoint_url( $endpoint ) ) {
				continue;
			}

			if ( ! $this->surface->available( wp_get_current_user(), $section ) ) {
				global $wp_query;

				if ( is_object( $wp_query ) && method_exists( $wp_query, 'set_404' ) ) {
					$wp_query->set_404();
				}

				status_header( 404 );
				nocache_headers();
			}

			return;
		}
	}

	/** Suppress theme icons for the two entries on the My Account page only. */
	public function enqueue_menu_style(): void {
		if ( ! is_user_logged_in() || ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}

		wp_enqueue_style(
			self::NAV_STYLE,
			DURABL_PLUGIN_URL . 'assets/account-menu.css',
			array(),
			Admin::asset_version( 'assets/account-menu.css' )
		);
	}

	/**
	 * `wp_loaded`, on a blog running WooCommerce: rebuild the rewrite rules once whenever
	 * the endpoints may have appeared or gone since this blog last built them — the
	 * network's generation moved, or the blog has never stamped one.
	 *
	 * After `init`, so WooCommerce has already added every endpoint the query-var filter
	 * names. A soft flush: `.htaccess` is not this setting's business.
	 */
	public static function refresh_rewrite_rules(): void {
		$generation = IntegrationPolicy::endpoints_generation();
		$stamp      = get_option( self::OPTION_STAMP, false );

		if ( false !== $stamp && (int) $stamp === $generation ) {
			return;
		}

		flush_rewrite_rules( false );
		update_option( self::OPTION_STAMP, $generation, true );
	}

	/**
	 * Drop this blog's stored rewrite rules if they may carry the endpoints, so the next
	 * request rebuilds them from whatever is active then. For deactivation and uninstall,
	 * where the plugin's own filter is about to stop running.
	 *
	 * The stamp goes too: the rules rebuilt while the plugin is inactive lack the
	 * endpoints, and a stamp surviving to the next activation would keep
	 * {@see self::refresh_rewrite_rules()} from adding them back.
	 */
	public static function soft_flush(): void {
		// A stamp is a generation number; anything else is no stamp.
		if ( is_numeric( get_option( self::OPTION_STAMP, '' ) ) ) {
			delete_option( 'rewrite_rules' );
			delete_option( self::OPTION_STAMP );
		}
	}

	private static function label( string $section ): string {
		return CustomerSurface::SECTION_PASSKEYS === $section
			? __( 'Passkeys', 'durabl' )
			: __( 'Two-factor authentication', 'durabl' );
	}
}
