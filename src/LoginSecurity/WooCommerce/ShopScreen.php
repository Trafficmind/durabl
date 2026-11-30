<?php

namespace Durabl\Plugin\LoginSecurity\WooCommerce;

use Durabl\Plugin\LoginSecurity\CookieWriter;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;
use Durabl\Plugin\TwoFactor\EnrollmentScreen;
use Durabl\Plugin\TwoFactor\LoginChallenge;
use Durabl\Plugin\TwoFactor\RememberedDevice;

defined( 'ABSPATH' ) || exit;

/**
 * Renders required second-factor enrollment on My Account, with a wp-login.php fallback.
 *
 * LoginChallenge owns the state and authentication decisions. The handoff token travels
 * only in an HttpOnly cookie; the URL marker prevents cached login-form responses.
 * My Account must render its shortcode for the theme-overridable enrollment template.
 * Expired handoffs clear the cookie and restore the ordinary login form.
 */
class ShopScreen implements EnrollmentScreen {

	public const COOKIE = DURABL_PREFIX . '2fa_handoff';

	/** The hand-off cookie of a shop sign-in whose step is shown on `wp-login.php`. */
	public const LOGIN_COOKIE = DURABL_PREFIX . '2fa_login_handoff';

	/** The query argument the hand-off redirect carries: a cache key, never read. */
	public const HANDOFF_ARG = 'durabl-2fa';

	/**
	 * Filter: whether a shop sign-in's enrolment is shown on My Account (`true`) or on
	 * `wp-login.php` (`false`). Defaults to {@see self::account_page_renders_step()}.
	 */
	public const IN_SHOP_FILTER = 'durabl_shop_two_factor_in_shop';

	/** The posted field naming what the shop form asks for: {@see self::ACTION_SETUP}. */
	public const FIELD_ACTION = 'durabl_2fa_shop';

	public const ACTION_SETUP = 'setup';

	/** The posted field of the Cancel button: drops the held sign-in and its cookie. */
	public const FIELD_CANCEL = 'durabl_2fa_cancel';

	/** Relative to WooCommerce's template path, and to this plugin's `templates/woocommerce/`. */
	public const TEMPLATE = 'durabl/two-factor.php';

	/** The template the step takes the place of. */
	private const REPLACED_TEMPLATE = 'myaccount/form-login.php';

	/**
	 * The screen this request shows, or null.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $view;

	/** Whether the shop's forms are integrated on the blog serving this request. */
	public static function applies(): bool {
		return IntegrationPolicy::woocommerce() && IntegrationPolicy::woocommerce_active();
	}

	public function register(): void {
		add_filter( 'wc_get_template', array( $this, 'swap_template' ), 10, 2 );
	}

	public function expired( \WP_Error $error ): void {
		self::$view = null;
		self::notices( $error );
		$this->forget();
	}

	public function choose( string $token, bool $interim, ?\WP_Error $error ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- the interface's signature.
		self::notices( $error );
		self::stage( 'choose', self::ACTION_SETUP, $token, array() );
	}

	public function verify( string $token, string $method, string $secret, string $otpauth_uri, bool $interim, ?\WP_Error $error ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- the interface's signature.
		self::notices( $error );
		self::stage(
			'verify',
			self::ACTION_SETUP,
			$token,
			array(
				'email'       => 'email' === $method,
				// Grouped in fours, as on wp-login.php: typed by hand, a long key loses its place.
				'secret'      => '' === $secret ? '' : trim( chunk_split( $secret, 4, ' ' ) ),
				'otpauth_uri' => '' === $secret ? '' : $otpauth_uri,
			)
		);
	}

	public function codes( string $token, array $codes, bool $interim ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- the interface's signature.
		self::stage( 'codes', self::ACTION_SETUP, $token, array( 'codes' => array_values( array_map( 'strval', $codes ) ) ) );
	}

	/**
	 * What the template draws: `step` (`choose`, `verify` or `codes`), the form's
	 * `action_url`, the hidden `token` and `action`, the `fields` names, and the step's own
	 * values (`email`, `secret`, `otpauth_uri`, `codes`). Null when this request shows no
	 * step.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function view(): ?array {
		return self::$view;
	}

	/** Whether a step has been staged for this request. */
	public static function staged(): bool {
		return null !== self::$view;
	}

	/** Test seam: forget the staged step. */
	public static function reset(): void {
		self::$view = null;
	}

	/**
	 * `wc_get_template`: the login form gives way to the staged step.
	 *
	 * @param string|mixed $template
	 * @param string|mixed $template_name
	 * @return string|mixed
	 */
	public function swap_template( $template, $template_name ) {
		if ( self::REPLACED_TEMPLATE !== $template_name || null === self::$view || ! function_exists( 'wc_locate_template' ) ) {
			return $template;
		}

		return wc_locate_template( self::TEMPLATE, '', self::templates_dir() );
	}

	/**
	 * Hand the held enrolment to the My Account page: the token goes into the hand-off
	 * cookie, and the answer is where to send the browser.
	 */
	public function hand_off( string $token, int $ttl ): string {
		$this->send_cookie( $token, time() + $ttl );

		return self::handoff_url();
	}

	/**
	 * Hand the held enrolment to `wp-login.php`: the token goes into
	 * {@see self::LOGIN_COOKIE}, and the answer is the enrolment step's URL there.
	 */
	public function hand_off_to_login( string $token, int $ttl ): string {
		$this->send_login_cookie( $token, time() + $ttl );

		return add_query_arg( 'action', LoginChallenge::ACTION_SETUP, wp_login_url() );
	}

	/** Drop the hand-off cookie, in the browser and for the rest of this request. */
	public function forget(): void {
		$this->send_cookie( '', time() - DAY_IN_SECONDS );
		unset( $_COOKIE[ self::COOKIE ] );
	}

	/** Drop the `wp-login.php` hand-off cookie, in the browser and for the rest of this request. */
	public function forget_login_handoff(): void {
		$this->send_login_cookie( '', time() - DAY_IN_SECONDS );
		unset( $_COOKIE[ self::LOGIN_COOKIE ] );
	}

	/** The token the hand-off cookie carries, or `''` for none or a malformed one. */
	public static function handoff_token(): string {
		return self::cookie_token( self::COOKIE );
	}

	/** The token the `wp-login.php` hand-off cookie carries, or `''`. */
	public static function login_handoff_token(): string {
		return self::cookie_token( self::LOGIN_COOKIE );
	}

	/**
	 * Whether a shop sign-in's enrolment is shown on My Account: the {@see self::IN_SHOP_FILTER}
	 * answer, by default {@see self::account_page_renders_step()}. Asked at hand-off time only.
	 */
	public static function in_shop(): bool {
		return (bool) apply_filters( self::IN_SHOP_FILTER, self::account_page_renders_step() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * Whether the My Account page's content holds `[woocommerce_my_account]` — the one
	 * renderer of `myaccount/form-login.php`, which the step takes the place of. WooCommerce
	 * installs it as a shortcode block; its `woocommerce/classic-shortcode` block renders
	 * only cart and checkout. A page whose content is a builder's own (stored outside
	 * `post_content`) reads as `false`, which sends the step to `wp-login.php`.
	 */
	public static function account_page_renders_step(): bool {
		$page_id = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'myaccount' ) : 0;
		if ( $page_id < 1 ) {
			return false;
		}

		$content = get_post_field( 'post_content', $page_id, 'raw' );

		/** This filter is documented in WooCommerce's includes/class-wc-shortcodes.php. */
		$tag = apply_filters( 'woocommerce_my_account_shortcode_tag', 'woocommerce_my_account' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.

		return is_string( $content ) && '' !== $content && is_string( $tag ) && '' !== $tag && has_shortcode( $content, $tag );
	}

	/** Where the hand-off sends the browser: My Account with {@see self::HANDOFF_ARG}. */
	public static function handoff_url(): string {
		return add_query_arg( self::HANDOFF_ARG, '1', self::account_url() );
	}

	/**
	 * Where WooCommerce would have sent this sign-in — `WC_Form_Handler::process_login()`'s
	 * own computation: the posted `redirect` (the checkout login form), else the referer,
	 * else My Account, then {@see self::validated_redirect()}.
	 */
	public static function return_url( \WP_User $user ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce's login nonce was verified before the sign-in began (SignInContext).
		if ( ! empty( $_POST['redirect'] ) && is_string( $_POST['redirect'] ) ) {
			$redirect = wp_unslash( $_POST['redirect'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by wp_validate_redirect(), as WooCommerce does.
		} else {
			$referer  = function_exists( 'wc_get_raw_referer' ) ? wc_get_raw_referer() : false;
			$redirect = is_string( $referer ) && '' !== $referer ? $referer : self::account_url();
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return self::validated_redirect( $redirect, $user );
	}

	/**
	 * A shop sign-in's destination as WooCommerce finishes it: without `wc_error` /
	 * `password-reset` (and the hand-off's own {@see self::HANDOFF_ARG}), through
	 * `woocommerce_login_redirect`, and on this site's hosts only — anything else, or
	 * nothing, is My Account.
	 */
	public static function validated_redirect( string $redirect, \WP_User $user ): string {
		$account  = self::account_url();
		$redirect = remove_query_arg( array( 'wc_error', 'password-reset', self::HANDOFF_ARG ), '' !== $redirect ? $redirect : $account );

		/** This filter is documented in WooCommerce's includes/class-wc-form-handler.php. */
		$redirect = apply_filters( 'woocommerce_login_redirect', $redirect, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.

		return (string) wp_validate_redirect( is_string( $redirect ) ? $redirect : '', $account );
	}

	/**
	 * What WooCommerce's login handler does after a sign-in on a network: an account that
	 * is not a member of this blog becomes one, as a `customer`.
	 */
	public static function join_blog( \WP_User $user ): void {
		if ( is_multisite() && ! is_user_member_of_blog( $user->ID, get_current_blog_id() ) ) {
			add_user_to_blog( get_current_blog_id(), $user->ID, 'customer' );
		}
	}

	/** The My Account page, where every enrolment step is shown and posted. */
	public static function account_url(): string {
		$url = function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : '';

		return is_string( $url ) && '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * The hand-off cookie's attributes: HttpOnly, `Secure` over HTTPS, `SameSite=Lax`, on
	 * `COOKIEPATH` — the front end's path, where My Account is served.
	 *
	 * @return array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: 'Lax'|'Strict'|'None'}
	 */
	public static function cookie_options( int $expires ): array {
		return CookieWriter::options( $expires, defined( 'COOKIEPATH' ) ? COOKIEPATH : '/', is_ssl() );
	}

	/**
	 * The `wp-login.php` hand-off cookie's attributes on one of
	 * {@see self::login_cookie_paths()}: {@see self::cookie_options()} with that path.
	 *
	 * @return array{expires: int, path: string, domain: string, secure: bool, httponly: bool, samesite: 'Lax'|'Strict'|'None'}
	 */
	public static function login_cookie_options( int $expires, string $path ): array {
		$options         = self::cookie_options( $expires );
		$options['path'] = $path;

		return $options;
	}

	/**
	 * The paths the `wp-login.php` hand-off cookie is written on: the WordPress directory
	 * (`SITECOOKIEPATH`), where `wp-login.php` is served, and the front end's path
	 * (`COOKIEPATH`), where a custom sign-in address is served (`CustomLogin/CLAUDE.md`).
	 * With WordPress in its own directory the two differ, and a cookie on the WordPress
	 * directory alone never reaches the custom address. One path when they agree, the
	 * rule of {@see RememberedDevice::cookie_paths()}.
	 *
	 * @return string[]
	 */
	public static function login_cookie_paths( string $site_path, string $home_path ): array {
		return RememberedDevice::cookie_paths( $site_path, $home_path );
	}

	/** `setcookie()` is an internal function: the one line no test can stand in for. */
	protected function send_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}

		CookieWriter::set( self::COOKIE, $value, self::cookie_options( $expires ) );
	}

	/** The `wp-login.php` hand-off cookie's own `setcookie()`, on each of its paths. */
	protected function send_login_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}

		$paths = self::login_cookie_paths(
			defined( 'SITECOOKIEPATH' ) ? SITECOOKIEPATH : '/',
			defined( 'COOKIEPATH' ) ? COOKIEPATH : '/'
		);
		foreach ( $paths as $path ) {
			CookieWriter::set( self::LOGIN_COOKIE, $value, self::login_cookie_options( $expires, $path ) );
		}
	}

	private static function cookie_token( string $name ): string {
		$raw = isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';

		return 1 === preg_match( '/^[a-f0-9]{64}$/', $raw ) ? $raw : '';
	}

	private static function templates_dir(): string {
		return DURABL_PLUGIN_DIR . 'templates/woocommerce/';
	}

	/**
	 * Records the screen this request shows, with every value the template reads.
	 *
	 * @param array<string, mixed> $values
	 */
	private static function stage( string $step, string $action, string $token, array $values ): void {
		self::$view = array_merge(
			array(
				'step'        => $step,
				'action'      => $action,
				'token'       => $token,
				'action_url'  => self::account_url(),
				'email'       => false,
				'secret'      => '',
				'otpauth_uri' => '',
				'codes'       => array(),
				'fields'      => array(
					'action' => self::FIELD_ACTION,
					'token'  => self::FIELD_TOKEN,
					'code'   => self::FIELD_CODE,
					'resend' => self::FIELD_RESEND,
					'method' => self::FIELD_METHOD,
					'done'   => self::FIELD_DONE,
					'cancel' => self::FIELD_CANCEL,
				),
			),
			$values
		);
	}

	/**
	 * Every message of `$error` as a WooCommerce notice: one whose data is `message` is
	 * informational (another code was sent), any other an error.
	 */
	private static function notices( ?\WP_Error $error ): void {
		if ( null === $error || ! function_exists( 'wc_add_notice' ) ) {
			return;
		}

		foreach ( $error->get_error_codes() as $code ) {
			$type = 'message' === $error->get_error_data( $code ) ? 'notice' : 'error';

			foreach ( $error->get_error_messages( $code ) as $message ) {
				wc_add_notice( esc_html( $message ), $type );
			}
		}
	}
}
