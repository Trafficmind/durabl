<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Hardening\CspLearningScript;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaScript;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopLoginScript;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps JavaScript optimisers away from the scripts that must run as printed: the
 * sign-in scripts, CSP (Content Security Policy) learning mode's collector and the
 * public unsubscribe form's script.
 *
 * Delaying, deferring further or combining these breaks them rather than slowing them:
 * a delayed `shop-login.js` lets the login form submit past its pre-check (a 2FA
 * account is then refused), a delayed `recaptcha-login.js` or Google's `api.js` submits
 * without a token (refused fail-closed), and a combined bundle loses the configuration
 * `wp_localize_script()` prints beside each handle. The collector must listen before the
 * page's own resources load, so a delayed one misses their violations, and a combined
 * one loses the report address on its tag. So every tag of these handles — the
 * script and its inline configuration — carries the opt-out attributes the common
 * optimisers honour (`data-no-optimize`, `data-no-defer`, and `data-cfasync="false"` for
 * Cloudflare Rocket Loader), and the exclusion lists of WP Rocket and LiteSpeed Cache are
 * extended through their own filters. A filter that is not there costs nothing.
 *
 * The unsubscribe form must work under a strict policy, which blocks the inline loader an
 * optimiser or Rocket Loader puts in place of its script. That script has no handle: the
 * page prints its tag by hand with {@see self::ATTRIBUTES}
 * (`Notifications\NotificationUnsubscribePage`), and its file is in {@see self::PATTERNS}.
 */
final class ScriptOptimizerExclusions {

	/** The handles kept out of optimisation. */
	public const HANDLES = array(
		RecaptchaScript::API_HANDLE,
		RecaptchaScript::HANDLE,
		LoginPage::HANDLE,
		ShopLoginScript::HANDLE,
		CspLearningScript::HANDLE,
	);

	/** The attributes added to every tag of those handles. */
	public const ATTRIBUTES = array(
		'data-no-optimize' => '1',
		'data-no-defer'    => '1',
		'data-cfasync'     => 'false',
	);

	/**
	 * What the optimisers' exclusion lists match: the script files, Google's script, and
	 * the configuration objects (WP Rocket's delay list also matches inline scripts by
	 * content).
	 */
	private const PATTERNS = array(
		'durabl/assets/js/recaptcha-login',
		'durabl/assets/js/passkey-login',
		'durabl/assets/js/shop-login',
		'durabl/assets/js/csp-learning',
		'durabl/assets/js/notification-unsubscribe',
		'www.google.com/recaptcha',
		'tmRecaptcha',
		'tmPasskeyLogin',
		'tmShopLogin',
	);

	/** The optimisers' own exclusion filters. */
	private const EXCLUSION_FILTERS = array(
		// WP Rocket: "Delay JavaScript execution", "Load JavaScript deferred", minify/combine.
		'rocket_delay_js_exclusions',
		'rocket_exclude_defer_js',
		'rocket_exclude_js',
		// LiteSpeed Cache: deferred loading, minify/combine.
		'litespeed_optm_js_defer_exc',
		'litespeed_optimize_js_excludes',
	);

	public function register(): void {
		add_filter( 'wp_script_attributes', array( self::class, 'script_attributes' ) );
		add_filter( 'wp_inline_script_attributes', array( self::class, 'script_attributes' ) );

		foreach ( self::EXCLUSION_FILTERS as $filter ) {
			add_filter( $filter, array( self::class, 'exclusions' ) );
		}
	}

	/**
	 * `wp_script_attributes` / `wp_inline_script_attributes`: the opt-out attributes on a
	 * tag of one of {@see self::HANDLES}, recognised by the id core gives it
	 * (`{handle}-js`, and `-js-extra` / `-js-before` / `-js-after` / `-js-translations`).
	 *
	 * @param mixed $attributes
	 * @return mixed
	 */
	public static function script_attributes( $attributes ) {
		if ( ! is_array( $attributes ) || ! isset( $attributes['id'] ) || ! is_string( $attributes['id'] ) ) {
			return $attributes;
		}

		$handle = (string) preg_replace( '/-js(?:-extra|-before|-after|-translations)?$/', '', $attributes['id'] );

		if ( $handle === $attributes['id'] || ! in_array( $handle, self::HANDLES, true ) ) {
			return $attributes;
		}

		return array_merge( $attributes, self::ATTRIBUTES );
	}

	/**
	 * An optimiser's exclusion list, with {@see self::PATTERNS} added.
	 *
	 * @param mixed $excluded
	 * @return mixed
	 */
	public static function exclusions( $excluded ) {
		if ( ! is_array( $excluded ) ) {
			return $excluded;
		}

		return array_values( array_unique( array_merge( $excluded, self::PATTERNS ) ) );
	}
}
