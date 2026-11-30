<?php

namespace Durabl\Plugin\LoginSecurity\Recaptcha;

use Durabl\Plugin\Admin\DeferredScript;

defined( 'ABSPATH' ) || exit;

/**
 * The browser half on the protected screens: Google's `api.js`, the local script that
 * fetches a token on submit, and the hidden fields it fills.
 *
 * **Google's script is the one remote script the plugin enqueues**, and only where a
 * protected form is rendered: never on lost or reset password, never site-wide. Google
 * does not allow it to be self-hosted, which is the whole of the exception to the
 * no-external-CDN rule. It loads deferred in the footer with no version argument, so the
 * URL stays exactly the one Google documents.
 *
 * The token field is printed by PHP, so it exists without JavaScript: a browser that
 * never runs the script submits it empty, and the server decides (`missing_token`).
 *
 * The URLs and the configuration are built here alone: the shop's sign-in script loads the
 * same two scripts on demand on pages this enqueue does not reach
 * ({@see \Durabl\Plugin\LoginSecurity\WooCommerce\ShopLoginScript::config()}).
 */
final class RecaptchaScript {

	public const API_HANDLE = 'durabl-recaptcha-api';

	public const HANDLE = 'durabl-recaptcha-login';

	public const API_URL = 'https://www.google.com/recaptcha/api.js';

	/** The local script, relative to the plugin directory. */
	public const SCRIPT_PATH = 'assets/js/recaptcha-login.min.js';

	/** How long the script waits for a token before submitting without one. */
	public const TIMEOUT_MS = 5000;

	/** Whether this request has enqueued the scripts already.
	 *
	 * @var bool */
	private static $enqueued = false;

	/**
	 * Enqueue both scripts for the forms on this screen.
	 *
	 * @param array<string, string> $forms CSS selector => {@see RecaptchaForm} id.
	 */
	public static function enqueue( array $forms ): void {
		if ( self::$enqueued || array() === $forms || ! RecaptchaPolicy::renders() ) {
			return;
		}
		self::$enqueued = true;

		wp_enqueue_script(
			self::API_HANDLE,
			self::api_url(),
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google's own URL, versioned by Google.
			DeferredScript::args()
		);

		wp_enqueue_script(
			self::HANDLE,
			DURABL_PLUGIN_URL . self::SCRIPT_PATH,
			array( self::API_HANDLE ),
			DURABL_PLUGIN_VERSION,
			DeferredScript::args()
		);

		wp_localize_script( self::HANDLE, 'tmRecaptcha', self::config( $forms ) );
	}

	/** Google's script for this installation's site key, exactly as Google documents it. */
	public static function api_url(): string {
		return self::API_URL . '?render=' . rawurlencode( RecaptchaPolicy::site_key() );
	}

	/** The local script's URL with the version query argument core's enqueue appends. */
	public static function script_url(): string {
		return add_query_arg( 'ver', DURABL_PLUGIN_VERSION, DURABL_PLUGIN_URL . self::SCRIPT_PATH );
	}

	/**
	 * The `tmRecaptcha` object `recaptcha-login.js` reads: the site key, one action per form,
	 * the timeout, and the email link's token when the visitor arrived through one. Never
	 * the secret.
	 *
	 * @param array<string, string> $forms CSS selector => {@see RecaptchaForm} id.
	 * @return array<string, mixed>
	 */
	public static function config( array $forms ): array {
		$config = array();
		foreach ( $forms as $selector => $form ) {
			$config[] = array(
				'selector' => $selector,
				'action'   => RecaptchaForm::action( $form ),
			);
		}

		$data = array(
			'siteKey'   => RecaptchaPolicy::site_key(),
			'forms'     => $config,
			'timeoutMs' => self::TIMEOUT_MS,
		);

		// The email link's token, for a sign-in form a theme's template printed without our
		// field ({@see self::field()} carries it wherever the field is printed).
		$link_token = RecaptchaEmailVerification::landing_token();
		if ( '' !== $link_token ) {
			$data['link'] = array(
				'field'  => RecaptchaEmailVerification::QUERY_ARG,
				'token'  => $link_token,
				'action' => RecaptchaForm::action( RecaptchaForm::LOGIN ),
			);
		}

		return $data;
	}

	/**
	 * The hidden fields of one form: the token, and on sign-in the email link's token
	 * when the visitor arrived through one.
	 */
	public static function field( string $form ): string {
		$markup = sprintf(
			'<input type="hidden" name="%1$s" value="" data-tm-action="%2$s" />',
			esc_attr( RecaptchaGate::FIELD_TOKEN ),
			esc_attr( RecaptchaForm::action( $form ) )
		);

		if ( RecaptchaForm::is_sign_in( $form ) ) {
			$markup .= sprintf(
				'<input type="hidden" name="%1$s" value="%2$s" />',
				esc_attr( RecaptchaEmailVerification::QUERY_ARG ),
				esc_attr( RecaptchaEmailVerification::landing_token() )
			);
		}

		return $markup;
	}

	/** Print {@see self::field()}, each value escaped where it is printed. */
	public static function print_field( string $form ): void {
		echo '<input type="hidden" name="' . esc_attr( RecaptchaGate::FIELD_TOKEN ) . '" value="" data-tm-action="' . esc_attr( RecaptchaForm::action( $form ) ) . '" />';

		if ( RecaptchaForm::is_sign_in( $form ) ) {
			echo '<input type="hidden" name="' . esc_attr( RecaptchaEmailVerification::QUERY_ARG ) . '" value="' . esc_attr( RecaptchaEmailVerification::landing_token() ) . '" />';
		}
	}

	/** Test seam: forget that this request enqueued. */
	public static function reset(): void {
		self::$enqueued = false;
	}
}
