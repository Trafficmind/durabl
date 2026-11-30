<?php

namespace Durabl\Plugin\LoginSecurity\WooCommerce;

use Durabl\Plugin\Admin\DeferredScript;
use Durabl\Plugin\Api\ShopLoginController;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaForm;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaGate;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaPolicy;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaScript;
use Durabl\Plugin\LoginSecurity\ScriptOptimizerExclusions;
use Durabl\Plugin\TwoFactor\ChallengeScreen;
use Durabl\Plugin\TwoFactor\RememberedDevice;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the standalone WooCommerce sign-in pre-check script for anonymous visitors.
 *
 * The script discovers login forms, including those injected by themes after page load,
 * and requests reCAPTCHA on demand. It bounds fetch and JSON parsing to fifteen seconds;
 * timeouts restore controls and ignore late responses. Applies only on integrated blogs.
 */
final class ShopLoginScript {

	public const HANDLE = 'durabl-shop-login';

	/**
	 * The code field replaces the form's own fields while it is shown (they stay in the form
	 * and are posted with it); everything is scoped to the plugin's classes, and only logical
	 * properties are used, so a right-to-left page needs nothing of its own.
	 */
	private const STYLE = '
		form.tm-shop-login--challenge > :not(.tm-shop-login__challenge):not(.tm-shop-login__notices) { display: none !important; }
		.tm-shop-login__challenge [hidden] { display: none !important; }
		.tm-shop-login__status:empty, .tm-shop-login__error:empty { display: none; }
		.tm-shop-login__error { color: #b32d2e; }
		.tm-shop-login__actions .button { margin-block: 0 .5em; margin-inline: 0 .5em; }
	';

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 10, 0 );
	}

	public function enqueue(): void {
		if ( is_user_logged_in() ) {
			return;
		}

		wp_enqueue_script(
			self::HANDLE,
			DURABL_PLUGIN_URL . 'assets/js/shop-login.min.js',
			array(),
			DURABL_PLUGIN_VERSION,
			DeferredScript::args()
		);

		// No source of its own: the handle carries the inline rules, which is how
		// inline-only CSS is enqueued.
		wp_register_style( self::HANDLE, false, array(), DURABL_PLUGIN_VERSION );
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, self::STYLE );

		wp_localize_script( self::HANDLE, 'tmShopLogin', self::config() );
	}

	/**
	 * What the script needs: the pre-check route, the field names the server reads, the
	 * theme's button class, every sentence it can show — a plain script loads no
	 * translation catalogue — and, while reCAPTCHA renders, its on-demand load.
	 *
	 * @return array<string, mixed>
	 */
	public static function config(): array {
		$theme = function_exists( 'wc_wp_theme_get_element_class_name' ) ? (string) wc_wp_theme_get_element_class_name( 'button' ) : '';

		$config = array(
			// Relative, so it resolves on the page's own origin: `admin_url()` names `siteurl`'s,
			// and a same-origin fetch to another host (www/apex, a mapped domain) sends no cookie.
			'precheck'        => add_query_arg( 'action', ShopLoginController::AJAX_ACTION, admin_url( 'admin-ajax.php', 'relative' ) ),
			'action'          => ShopLoginController::AJAX_ACTION,
			'recaptchaAction' => RecaptchaForm::action( RecaptchaForm::LOGIN ),
			'fields'          => array(
				'proof'     => ShopSignInProof::FIELD,
				'trust'     => ChallengeScreen::FIELD_TRUST,
				'recaptcha' => RecaptchaGate::FIELD_TOKEN,
			),
			'buttonClass'     => 'woocommerce-button button' . ( '' !== $theme ? ' ' . $theme : '' ),
			'i18n'            => array(
				'title'       => __( 'Two-Factor Authentication', 'durabl' ),
				'codeLabel'   => __( 'Verification code', 'durabl' ),
				'introApp'    => __( 'Enter the 6-digit code from your authenticator app. If you have lost access to it, enter one of your backup codes instead — each one works only once.', 'durabl' ),
				'introEmail'  => __( 'Enter the 6-digit code we emailed you. If it does not arrive, enter one of your backup codes instead — each one works only once.', 'durabl' ),
				'remember'    => sprintf(
					/* translators: %d: number of days a device stays remembered. */
					_n( 'Remember this device for %d day', 'Remember this device for %d days', RememberedDevice::DAYS, 'durabl' ),
					RememberedDevice::DAYS
				),
				'verify'      => __( 'Verify', 'durabl' ),
				'resend'      => __( 'Resend code', 'durabl' ),
				'cancel'      => __( 'Cancel', 'durabl' ),
				'enterCode'   => __( 'Enter the verification code to continue signing in', 'durabl' ),
				'rateLimited' => __( 'Too many attempts. Please wait a moment and try again.', 'durabl' ),
				'unreachable' => __( 'The site could not be reached. Please try again.', 'durabl' ),
			),
		);

		$recaptcha = self::recaptcha();
		if ( null !== $recaptcha ) {
			$config['recaptcha'] = $recaptcha;
		}

		return $config;
	}

	/**
	 * The reCAPTCHA scripts as the footer enqueue loads them — the same URLs, element ids,
	 * optimiser opt-out attributes and `tmRecaptcha` object, all from their owners — or
	 * null while reCAPTCHA does not render or the shop's forms are not protected here.
	 * Carries the site key and never the secret.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function recaptcha(): ?array {
		if ( ! RecaptchaPolicy::renders() || ! ShopRecaptcha::applies() ) {
			return null;
		}

		return array(
			'api'        => array(
				'id'  => RecaptchaScript::API_HANDLE . '-js',
				'src' => RecaptchaScript::api_url(),
			),
			'script'     => array(
				'id'  => RecaptchaScript::HANDLE . '-js',
				'src' => RecaptchaScript::script_url(),
			),
			'attributes' => ScriptOptimizerExclusions::ATTRIBUTES,
			'config'     => RecaptchaScript::config( ShopRecaptcha::login_forms() ),
		);
	}
}
