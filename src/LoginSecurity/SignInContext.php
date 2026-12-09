<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * What kind of sign-in the current `authenticate` pass is — shared by the gates that must
 * treat a browser on the login form differently from an API client.
 *
 * - {@see self::is_api_request()}: a request a password alone authenticates (XML-RPC,
 *   REST, GraphQL, `determine_current_user`).
 * - {@see self::is_application_password_sign_in()}: the exact user and application
 *   password core accepted in this request. One XML-RPC `system.multicall` runs several
 *   sign-ins, so "an application password was used" is not enough.
 * - {@see self::is_woocommerce_login_submission()} and
 *   {@see self::is_woocommerce_registration_submission()}: the shop's own two forms,
 *   recognised by exactly the test WooCommerce's form handler applies before it acts.
 * - {@see self::is_shop_sign_in()}: a sign-in started in the shop — its login form, the
 *   pre-check that form's script runs before submitting it, the enrolment step it leads
 *   to, or the passkey button on it.
 * - {@see self::is_shop_precheck()}: that pre-check ({@see self::run_shop_precheck()}). It is
 *   the login form's own sign-in run ahead of the submit, so it is not an API request even
 *   though it arrives over REST, and an application password is not accepted in it.
 */
final class SignInContext {

	/**
	 * The two shop-form answers, decided once per request: form => answer.
	 *
	 * @var array<string, bool>
	 */
	private static $shop_forms = array();

	/** Whether this request continues a sign-in started in the shop ({@see self::mark_shop_sign_in()}).
	 *
	 * @var bool */
	private static $shop_sign_in = false;

	/** Whether the shop's sign-in pre-check is running ({@see self::run_shop_precheck()}).
	 *
	 * @var bool */
	private static $shop_precheck = false;

	/**
	 * Cookie policy for the current pre-check.
	 *
	 * @var array{remember: bool, secure: bool}|null
	 */
	private static $shop_session_policy;

	/** Normalized remember choice observed during native WooCommerce wp_signon().
	 *
	 * @var bool|null */
	private static $native_shop_remember;

	/**
	 * Application passwords core matched in this request: user id → HMAC of the user and
	 * password, and the item's UUID.
	 *
	 * @var array<int, array{hash: string, item: string}>
	 */
	private static $pending = array();

	/**
	 * Application-password sign-ins core completed in this request: user id → HMAC.
	 *
	 * @var array<int, string>
	 */
	private static $accepted = array();

	public static function register_hooks(): void {
		add_action( 'wp_loaded', array( self::class, 'suppress_precheck_login_handler' ), 1, 0 );
		add_filter( 'secure_signon_cookie', array( self::class, 'record_native_shop_remember' ), PHP_INT_MAX, 2 );
		// Last, so an error added by any other handler counts.
		add_action( 'wp_authenticate_application_password_errors', array( self::class, 'record_application_password_check' ), PHP_INT_MAX, 4 );
		add_action( 'application_password_did_authenticate', array( self::class, 'record_application_password_sign_in' ), 10, 2 );
		add_filter( 'application_password_is_api_request', array( self::class, 'application_password_api_request' ), PHP_INT_MAX );
	}

	/** Prevent cached shop scripts from running WooCommerce's form handler before REST dispatch. */
	public static function suppress_precheck_login_handler(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Match admin-ajax's exact scalar action; grants no authentication.
		if ( wp_doing_ajax() && isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) && \Durabl\Plugin\Api\ShopLoginController::AJAX_ACTION === sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) ) {
			remove_action( 'wp_loaded', array( 'WC_Form_Handler', 'process_login' ), 20 );
			return;
		}

		$route = \Durabl\Plugin\Api\ShopLoginController::ROUTE_PRECHECK;
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- route identification only, grants no authentication.
		if ( ( isset( $_GET['rest_route'] ) && ! is_string( $_GET['rest_route'] ) ) || ( isset( $_POST['rest_route'] ) && ! is_string( $_POST['rest_route'] ) ) ) {
			return;
		}
		$get  = isset( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : null;
		$post = isset( $_POST['rest_route'] ) ? sanitize_text_field( wp_unslash( $_POST['rest_route'] ) ) : null;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		if ( null !== $get || null !== $post ) {
			if ( null !== $get && null !== $post && $get !== $post ) {
				return;
			}
			$plain   = $post ?? $get;
			$matches = strtolower( trim( $plain, '/' ) ) === strtolower( trim( $route, '/' ) );
		} else {
			$url = rest_url( ltrim( $route, '/' ) );
			// Query-based REST URLs share their path with normal WordPress pages.
			$query = wp_parse_url( $url, PHP_URL_QUERY );
			if ( is_string( $query ) && Str::contains( $query, 'rest_route=' ) ) {
				return;
			}
			$expected = wp_parse_url( $url, PHP_URL_PATH );
			// esc_url_raw() keeps percent-encoded octets, so the path compares as the client sent it.
			$actual = wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '', PHP_URL_PATH );
			if ( ! is_string( $expected ) || ! is_string( $actual ) ) {
				return;
			}
			$prefix    = '/' . rest_get_url_prefix() . '/';
			$alternate = Str::contains( $expected, '/index.php' . $prefix )
				? str_replace( '/index.php' . $prefix, $prefix, $expected )
				: str_replace( $prefix, '/index.php' . $prefix, $expected );
			$actual    = strtolower( rtrim( rawurldecode( $actual ), '/' ) );
			$matches   = in_array( $actual, array( strtolower( rtrim( $expected, '/' ) ), strtolower( rtrim( $alternate, '/' ) ) ), true );
		}

		if ( $matches ) {
			remove_action( 'wp_loaded', array( 'WC_Form_Handler', 'process_login' ), 20 );
		}
	}

	/**
	 * `application_password_is_api_request`: never inside the shop's pre-check, which runs
	 * over REST — where core would otherwise accept an application password — on behalf of
	 * a login form that accepts none.
	 *
	 * @param mixed $is_api_request
	 * @return mixed
	 */
	public static function application_password_api_request( $is_api_request ) {
		return self::$shop_precheck ? false : $is_api_request;
	}

	/**
	 * Run `$check` as the shop's sign-in pre-check: the login form's sign-in, answered
	 * before the form is submitted. Every gate on the `authenticate` chain reads this
	 * context instead of the REST request it arrives in.
	 *
	 * @template T
	 * @param callable(): T $check
	 * @return T
	 */
	public static function run_shop_precheck( callable $check ) {
		$previous                  = self::$shop_precheck;
		$previous_policy           = self::$shop_session_policy;
		self::$shop_precheck       = true;
		self::$shop_session_policy = null;

		try {
			return $check();
		} finally {
			self::$shop_precheck       = $previous;
			self::$shop_session_policy = $previous_policy;
		}
	}

	/** Records server-filtered cookie choices only within a shop pre-check. */
	public static function set_shop_session_policy( bool $remember, bool $secure ): void {
		if ( self::$shop_precheck ) {
			self::$shop_session_policy = array(
				'remember' => $remember,
				'secure'   => $secure,
			);
		}
	}

	/**
	 * Returns the current scoped cookie policy.
	 *
	 * @return array{remember: bool, secure: bool}|null
	 */
	public static function shop_session_policy(): ?array {
		return self::$shop_precheck ? self::$shop_session_policy : null;
	}

	/**
	 * Observes native WooCommerce's normalized remember choice without changing its cookie policy.
	 *
	 * @param mixed                     $secure      The secure-cookie filter value, passed through unchanged.
	 * @param array<string, mixed>|null $credentials The credentials wp_signon() normalized.
	 * @return mixed
	 */
	public static function record_native_shop_remember( $secure, $credentials = null ) {
		if ( ! is_array( $credentials ) ) {
			return $secure;
		}

		if ( ! self::$shop_precheck && IntegrationPolicy::woocommerce() && self::is_woocommerce_login_submission() ) {
			self::$native_shop_remember = ! empty( $credentials['remember'] );
		}
		return $secure;
	}

	/** The native shop's filtered remember choice, never a pre-check's. */
	public static function native_shop_remember(): ?bool {
		return self::$shop_precheck ? null : self::$native_shop_remember;
	}

	/** Whether the shop's sign-in pre-check is running. */
	public static function is_shop_precheck(): bool {
		return self::$shop_precheck;
	}

	/**
	 * Records an application password core matched and no handler refused.
	 *
	 * @param \WP_Error           $error
	 * @param \WP_User|null       $user
	 * @param array<string,mixed> $item
	 * @param string|null         $password already normalised by core (letters and digits)
	 */
	public static function record_application_password_check( $error, $user = null, $item = array(), $password = null ): void {
		if ( ( $error instanceof \WP_Error && array() !== $error->get_error_codes() ) || ! $user instanceof \WP_User || ! is_string( $password ) ) {
			return;
		}

		$hash = self::application_password_hash( $user->ID, $password );
		if ( '' !== $hash ) {
			self::$pending[ $user->ID ] = array(
				'hash' => $hash,
				'item' => self::item_uuid( $item ),
			);
		}
	}

	/**
	 * Confirms a recorded application password once core signs in with the same item.
	 *
	 * @param \WP_User                 $user
	 * @param array<string,mixed>|null $item
	 */
	public static function record_application_password_sign_in( $user, $item = null ): void {
		if ( ! $user instanceof \WP_User || ! isset( self::$pending[ $user->ID ] ) ) {
			return;
		}

		$pending = self::$pending[ $user->ID ];
		$uuid    = self::item_uuid( $item );
		if ( '' !== $pending['item'] && '' !== $uuid && $pending['item'] !== $uuid ) {
			return;
		}

		self::$accepted[ $user->ID ] = $pending['hash'];
	}

	/**
	 * An XML-RPC request: the one API context that carries no way to ask for a second
	 * factor.
	 */
	public static function is_xmlrpc_request(): bool {
		return defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST;
	}

	/**
	 * Requests a password alone would authenticate: XML-RPC, REST, GraphQL, and
	 * `determine_current_user` (Basic-Auth style plugins). Never the shop's pre-check,
	 * which is the login form's sign-in arriving over REST.
	 */
	public static function is_api_request(): bool {
		if ( self::$shop_precheck ) {
			return false;
		}

		return self::is_xmlrpc_request()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'GRAPHQL_HTTP_REQUEST' ) && GRAPHQL_HTTP_REQUEST )
			|| doing_filter( 'determine_current_user' );
	}

	/**
	 * A WooCommerce login form submission: `WC_Form_Handler::process_login()`'s own test —
	 * `login`, `username` and `password` posted, the last two as strings, and the
	 * `woocommerce-login-nonce` (or, from templates older than 3.3.0, `_wpnonce`) valid
	 * for `woocommerce-login`. False while WooCommerce is not loaded on this blog.
	 */
	public static function is_woocommerce_login_submission(): bool {
		if ( ! isset( self::$shop_forms['login'] ) ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- presence checks; the nonce is verified here.
			self::$shop_forms['login'] = IntegrationPolicy::woocommerce_active()
				&& isset( $_POST['login'], $_POST['username'], $_POST['password'] )
				&& is_string( $_POST['username'] )
				&& is_string( $_POST['password'] )
				&& self::nonce_valid( self::login_nonce(), 'woocommerce-login' );
			// phpcs:enable
		}

		return self::$shop_forms['login'];
	}

	/**
	 * A WooCommerce registration form submission: `WC_Form_Handler::process_registration()`'s
	 * own test — `register` and `email` posted, and the `woocommerce-register-nonce` (or the
	 * legacy `_wpnonce`) valid for `woocommerce-register`. False while WooCommerce is not
	 * loaded on this blog.
	 */
	public static function is_woocommerce_registration_submission(): bool {
		if ( ! isset( self::$shop_forms['register'] ) ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- presence checks; the nonce is verified here.
			self::$shop_forms['register'] = IntegrationPolicy::woocommerce_active()
				&& isset( $_POST['register'], $_POST['email'] )
				&& self::nonce_valid( self::registration_nonce(), 'woocommerce-register' );
			// phpcs:enable
		}

		return self::$shop_forms['register'];
	}

	/**
	 * Records that this request continues a sign-in started in the shop: the
	 * second-factor step's own POST, or a passkey sign-in from the shop's login form.
	 * It only chooses which sentence a refusal or a notice uses — it grants nothing.
	 */
	public static function mark_shop_sign_in(): void {
		self::$shop_sign_in = true;
	}

	/** A sign-in started in the shop: its login form, its pre-check, or one {@see self::mark_shop_sign_in()} recorded. */
	public static function is_shop_sign_in(): bool {
		return self::$shop_sign_in || self::$shop_precheck || self::is_woocommerce_login_submission();
	}

	/** Test seam: forget the shop-form answers of this request. */
	public static function reset_shop_forms(): void {
		self::$shop_forms           = array();
		self::$shop_sign_in         = false;
		self::$shop_precheck        = false;
		self::$native_shop_remember = null;
	}

	/**
	 * The shop login form's nonce: the first field posted in WooCommerce's `wc_get_var()`
	 * fallback order, where a present but empty first field is not skipped. `''` when it
	 * is not a string.
	 */
	private static function login_nonce(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read to be verified by nonce_valid().
		if ( isset( $_REQUEST['woocommerce-login-nonce'] ) ) {
			$nonce = is_string( $_REQUEST['woocommerce-login-nonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['woocommerce-login-nonce'] ) ) : '';
		} else {
			$nonce = isset( $_REQUEST['_wpnonce'] ) && is_string( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return $nonce;
	}

	/** The shop registration form's nonce, in the same order as {@see self::login_nonce()}, from the body. */
	private static function registration_nonce(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- read to be verified by nonce_valid().
		if ( isset( $_POST['woocommerce-register-nonce'] ) ) {
			$nonce = is_string( $_POST['woocommerce-register-nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce-register-nonce'] ) ) : '';
		} else {
			$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $nonce;
	}

	/** Whether `$nonce`, read by {@see self::login_nonce()} or {@see self::registration_nonce()}, is valid for `$action`. */
	private static function nonce_valid( string $nonce, string $action ): bool {
		return '' !== $nonce && false !== wp_verify_nonce( $nonce, $action );
	}

	/**
	 * Whether `$password` is the application password core accepted for `$user` in this request.
	 *
	 * @param mixed $password
	 */
	public static function is_application_password_sign_in( \WP_User $user, $password ): bool {
		if ( ! isset( self::$accepted[ $user->ID ] ) || ! is_string( $password ) ) {
			return false;
		}

		$hash = self::application_password_hash( $user->ID, (string) preg_replace( '/[^a-z\d]/i', '', $password ) );

		return '' !== $hash && hash_equals( self::$accepted[ $user->ID ], $hash );
	}

	private static function application_password_hash( int $user_id, string $password ): string {
		if ( '' === $password ) {
			return '';
		}

		return hash_hmac( 'sha256', $user_id . "\0" . $password, wp_salt( 'auth' ) );
	}

	/**
	 * The application password's UUID, or '' when core did not pass one.
	 *
	 * @param mixed $item
	 */
	private static function item_uuid( $item ): string {
		return is_array( $item ) && isset( $item['uuid'] ) && is_scalar( $item['uuid'] ) ? (string) $item['uuid'] : '';
	}
}
