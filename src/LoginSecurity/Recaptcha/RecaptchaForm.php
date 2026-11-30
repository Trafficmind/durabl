<?php

namespace Durabl\Plugin\LoginSecurity\Recaptcha;

defined( 'ABSPATH' ) || exit;

/**
 * The forms reCAPTCHA protects. The id is also the `form` value in `recaptcha_scores`,
 * and each form has its own Google action, which the server checks: a token fetched for
 * one form is refused on another.
 */
final class RecaptchaForm {

	/** Sign-in on `wp-login.php`, including the interim login and `wp_login_form()`. */
	public const LOGIN = 'login';

	/** Registration on `wp-login.php?action=register`. */
	public const REGISTER = 'register';

	/** Registration on a network's `wp-signup.php`. */
	public const SIGNUP = 'signup';

	private const ACTIONS = array(
		self::LOGIN    => 'durabl_login',
		self::REGISTER => 'durabl_register',
		self::SIGNUP   => 'durabl_signup',
	);

	/** The action the browser passes to `grecaptcha.execute()` for this form. */
	public static function action( string $form ): string {
		return self::ACTIONS[ $form ] ?? '';
	}

	/** Sign-in forms fall back to email verification; registration forms are blocked. */
	public static function is_sign_in( string $form ): bool {
		return self::LOGIN === $form;
	}

	public static function is_known( string $form ): bool {
		return isset( self::ACTIONS[ $form ] );
	}
}
