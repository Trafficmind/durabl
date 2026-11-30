<?php

namespace Durabl\Plugin\LoginSecurity\WooCommerce;

use Durabl\Plugin\LoginSecurity\LoginPage;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Adds passkey sign-in to WooCommerce login forms on supported ceremony origins.
 *
 * Uses the existing login script and public routes, preserving each form's redirect.
 * Each button is bound to its own form; styles are scoped and use WooCommerce's classes.
 * Checkout displays it only when the login reminder is offered.
 */
class ShopPasskeyButton {

	/**
	 * The block on a themed page: no divider line (its background is the theme's), sizes
	 * relative to the theme's type.
	 */
	private const STYLE = '
		.tm-passkey-login--shop[hidden] { display: none !important; }
		.tm-passkey-login--shop { margin: 1em 0; }
		.tm-passkey-login--shop .tm-passkey-login__divider { margin: 0 0 .75em; text-align: center; }
		.tm-passkey-login--shop .tm-passkey-login__divider span { opacity: .75; font-size: .875em; }
		.tm-passkey-login--shop .tm-passkey-login__button { width: 100%; }
		.tm-passkey-login--shop .tm-passkey-login__message { margin: .5em 0 0; color: #b32d2e; font-size: .875em; }
		.tm-passkey-login--shop .tm-passkey-login__message:empty { display: none; }
	';

	/** Whether this request has enqueued the assets: the block can render more than once.
	 *
	 * @var bool */
	private $enqueued = false;

	public function register(): void {
		add_action( 'woocommerce_before_customer_login_form', array( $this, 'enqueue' ), 10, 0 );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'enqueue_on_checkout' ), 10, 0 );
		add_action( 'woocommerce_login_form_end', array( $this, 'render' ), 10, 0 );
	}

	/** Whether the button can be offered on this blog's shop at all. */
	public static function renders(): bool {
		return PasskeyPolicy::passkeys_enabled() && PasskeyPolicy::host_is_ceremony_origin( self::host() );
	}

	public function enqueue(): void {
		if ( $this->enqueued || ! self::renders() ) {
			return;
		}

		$this->enqueued = true;
		LoginPage::enqueue_assets( self::STYLE );
	}

	/** Checkout renders the login form only for the guest the reminder is shown to. */
	public function enqueue_on_checkout(): void {
		if ( ! is_user_logged_in() && 'yes' === get_option( 'woocommerce_enable_checkout_login_reminder' ) ) {
			$this->enqueue();
		}
	}

	public function render(): void {
		if ( ! self::renders() || ! ShopRecaptcha::login_form_offered() ) {
			return;
		}

		// A login form outside My Account fired no earlier hook; the script and the styles
		// print in the footer.
		$this->enqueue();

		$theme = function_exists( 'wc_wp_theme_get_element_class_name' ) ? (string) wc_wp_theme_get_element_class_name( 'button' ) : '';

		LoginPage::print_button( 'woocommerce-button button' . ( '' !== $theme ? ' ' . $theme : '' ), 'shop' );
	}

	/** The host the shop is served on: the blog's `home_url()`, where My Account and checkout live. */
	private static function host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) ? $host : '';
	}
}
