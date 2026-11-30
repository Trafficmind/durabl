<?php

namespace Durabl\Plugin\LoginSecurity\WooCommerce;

use Durabl\Plugin\Compat\Blocks;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaEmailVerification;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaForm;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaForms;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaPolicy;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaScript;

defined( 'ABSPATH' ) || exit;

/**
 * Adds reCAPTCHA to WooCommerce login forms and My Account registration.
 *
 * Sign-in uses RecaptchaForms; registration uses woocommerce_process_registration_errors.
 * Checkout and order-confirmation account creation are excluded because they have no
 * CAPTCHA field. Scripts load on known form pages or through ShopLoginScript on demand.
 * Email-verification links return to My Account.
 */
final class ShopRecaptcha {

	public const LOGIN_SELECTOR = 'form.woocommerce-form-login';

	public const REGISTER_SELECTOR = 'form.woocommerce-form-register';

	/** The login form by the field `WC_Form_Handler::process_login()` verifies: the script binds its form. */
	public const LOGIN_FIELD_SELECTOR = 'input[name="woocommerce-login-nonce"]';

	/** The registration form by the field `WC_Form_Handler::process_registration()` verifies. */
	public const REGISTER_FIELD_SELECTOR = 'input[name="woocommerce-register-nonce"]';

	/** `wp_footer` priority of {@see self::add_page_forms()}: before `RecaptchaForms::enqueue_front_forms()` (5). */
	public const PAGE_FORMS_PRIORITY = 4;

	/** `woocommerce_before_customer_login_form` priority of the landing notice: before WooCommerce prints notices (10). */
	public const LANDING_NOTICE_PRIORITY = 5;

	/** @var RecaptchaForms */
	private $forms;

	public function __construct( RecaptchaForms $forms ) {
		$this->forms = $forms;
	}

	/** Whether the shop forms are protected on the blog serving this request. */
	public static function applies(): bool {
		return IntegrationPolicy::woocommerce() && IntegrationPolicy::woocommerce_active();
	}

	public function register(): void {
		$this->forms->protect_shop_forms( array( self::class, 'landing_url' ) );

		add_action( 'woocommerce_login_form', array( $this, 'render_login_field' ) );
		add_action( 'woocommerce_register_form', array( $this, 'render_register_field' ) );
		add_action( 'woocommerce_before_customer_login_form', array( self::class, 'landing_notice' ), self::LANDING_NOTICE_PRIORITY, 0 );
		add_filter( 'woocommerce_process_registration_errors', array( $this->forms, 'check_shop_registration' ), 10, 4 );
		add_action( 'wp_footer', array( $this, 'add_page_forms' ), self::PAGE_FORMS_PRIORITY, 0 );
	}

	public function render_login_field(): void {
		if ( ! RecaptchaPolicy::renders() || ! self::login_form_offered() ) {
			return;
		}

		$this->add_login_form();

		RecaptchaScript::print_field( RecaptchaForm::LOGIN );
	}

	public function render_register_field(): void {
		if ( ! RecaptchaPolicy::renders() ) {
			return;
		}

		$this->add_register_form();

		RecaptchaScript::print_field( RecaptchaForm::REGISTER );
	}

	/**
	 * `wp_footer`, before the scripts are enqueued: on a page that can show the shop's forms,
	 * load them whether or not the template fired the hooks that print the field.
	 */
	public function add_page_forms(): void {
		if ( ! RecaptchaPolicy::renders() || ! self::form_page() ) {
			return;
		}

		$this->add_login_form();
		$this->add_register_form();
	}

	/**
	 * Whether this page can show a guest the shop's login or registration form: My Account
	 * outside its lost-password endpoint (that form is not protected), and checkout offering
	 * registration or the login reminder — a block checkout has no login form. Not while an enrolment step
	 * takes the login form's place.
	 */
	public static function form_page(): bool {
		if ( is_user_logged_in() || ShopScreen::staged() ) {
			return false;
		}

		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return ! ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'lost-password' ) );
		}

		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return self::login_form_offered() && ! Blocks::has( 'woocommerce/checkout' );
		}

		return false;
	}

	/**
	 * `woocommerce_before_customer_login_form`, before WooCommerce prints its notices:
	 * say what became of the link the visitor arrived with — the same check and the same
	 * sentences as the `wp-login.php` landing.
	 */
	public static function landing_notice(): void {
		$live = RecaptchaEmailVerification::landing_link_live();
		if ( null === $live || ! function_exists( 'wc_add_notice' ) ) {
			return;
		}

		if ( $live ) {
			wc_add_notice( RecaptchaEmailVerification::verified_message(), 'notice' );
		} else {
			wc_add_notice( RecaptchaEmailVerification::invalid_link_message(), 'error' );
		}
	}

	/** Where the email link of a refused shop sign-in lands; `''` falls back to `wp-login.php`. */
	public static function landing_url(): string {
		$url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : '';

		return is_string( $url ) ? $url : '';
	}

	/**
	 * The login form's selectors for `recaptcha-login.js`: the form, and the nonce field whose
	 * form it binds. Shared with the on-demand load in {@see ShopLoginScript::config()}.
	 *
	 * @return array<string, string> CSS selector => {@see RecaptchaForm} id.
	 */
	public static function login_forms(): array {
		return array(
			self::LOGIN_SELECTOR       => RecaptchaForm::LOGIN,
			self::LOGIN_FIELD_SELECTOR => RecaptchaForm::LOGIN,
		);
	}

	private function add_login_form(): void {
		foreach ( self::login_forms() as $selector => $form ) {
			$this->forms->add_front_form( $selector, $form );
		}
	}

	private function add_register_form(): void {
		$this->forms->add_front_form( self::REGISTER_SELECTOR, RecaptchaForm::REGISTER );
		$this->forms->add_front_form( self::REGISTER_FIELD_SELECTOR, RecaptchaForm::REGISTER );
	}

	/**
	 * Whether WooCommerce offers its login form: outside checkout, or to a checkout
	 * guest offered registration or the login reminder. Shared with the passkey button.
	 */
	public static function login_form_offered(): bool {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return true;
		}

		return ! is_user_logged_in() && ( 'yes' === get_option( 'woocommerce_enable_checkout_login_reminder' )
			|| ( class_exists( 'WC_Checkout' ) && \WC_Checkout::instance()->is_registration_enabled() ) );
	}
}
