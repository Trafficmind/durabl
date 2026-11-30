<?php

namespace Durabl\Plugin\LoginSecurity\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Marks WooCommerce account creation and password reset for safe session withholding.
 *
 * Markers can only suppress a session the 2FA gate would refuse; they never grant one.
 * Withholding destroys the session, suppresses its cookie and restores the anonymous user
 * so the guest cart and notices survive. Classic checkout retains the new account's order
 * attribution. Registered independently of integration settings.
 */
final class ShopSessionFlows {

	public const FLOW_PASSWORD_RESET  = 'password_reset';
	public const FLOW_ACCOUNT_CREATED = 'account_created';

	/**
	 * Accounts inside a marked flow in this request: user id → flow.
	 *
	 * @var array<int, string>
	 */
	private static $marked = array();

	/** The account whose session was withheld in this request, 0 otherwise.
	 *
	 * @var int */
	private static $withheld = 0;

	/** Notice deferred until WooCommerce has reloaded the guest session.
	 *
	 * @var string|null */
	private static $pending_notice;

	public static function register_hooks(): void {
		add_filter( 'wp_redirect', array( self::class, 'flush_notice' ), 1, 1 );
		add_filter( 'rest_post_dispatch', array( self::class, 'flush_notice' ), 1, 1 );
		add_filter( 'woocommerce_checkout_update_customer_data', array( self::class, 'flush_notice' ), 1, 1 );
		add_action( 'wp_loaded', array( self::class, 'flush_pending_notice' ), 30, 0 );
		add_filter( 'render_block_woocommerce/order-confirmation-create-account', array( self::class, 'render_pending_notice' ), 10, 1 );
		add_action( 'woocommerce_created_customer', array( self::class, 'mark_created_customer' ), 10, 1 );
		add_action( 'password_reset', array( self::class, 'mark_password_reset' ), 10, 1 );
		add_action( 'set_logged_in_cookie', array( self::class, 'forget_withheld_cookie' ), PHP_INT_MAX, 4 );
		add_filter( 'woocommerce_checkout_customer_id', array( self::class, 'checkout_customer_id' ), PHP_INT_MAX, 1 );
	}

	/**
	 * Marks the account `wc_create_new_customer()` has just created.
	 *
	 * @param int|mixed $customer_id
	 */
	public static function mark_created_customer( $customer_id ): void {
		$customer_id = (int) $customer_id;

		if ( $customer_id > 0 ) {
			self::$marked[ $customer_id ] = self::FLOW_ACCOUNT_CREATED;
		}
	}

	/**
	 * Marks the account whose password WooCommerce's reset form is resetting.
	 *
	 * @param \WP_User|mixed $user
	 */
	public static function mark_password_reset( $user ): void {
		if ( $user instanceof \WP_User && $user->ID > 0 && self::is_shop_password_reset( $user ) ) {
			self::$marked[ $user->ID ] = self::FLOW_PASSWORD_RESET;
		}
	}

	/** The flow `$user_id` is inside — a `FLOW_*` constant — or null. */
	public static function flow( int $user_id ): ?string {
		return self::$marked[ $user_id ] ?? null;
	}

	/**
	 * The gate has withheld this account's session: the request goes on as the anonymous
	 * visitor it was (see the class doc). The marker is spent.
	 */
	public static function withhold( int $user_id ): void {
		unset( self::$marked[ $user_id ] );
		self::$withheld = $user_id;

		if ( get_current_user_id() === $user_id ) {
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Queues a WooCommerce notice for the page the shopper lands on. Inert outside a
	 * WooCommerce request with a session, the only place one can be shown.
	 */
	public static function notify( string $message ): void {
		if ( ! function_exists( 'wc_add_notice' ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		self::$pending_notice = $message;
	}

	/** Flush after session reload and before classic registration redirects or checkout output. */
	public static function flush_pending_notice(): void {
		if ( null === self::$pending_notice || ! function_exists( 'wc_add_notice' ) || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$message              = self::$pending_notice;
		self::$pending_notice = null;
		$session              = WC()->session;
		if ( is_object( $session ) && is_callable( array( $session, 'has_session' ) ) && ! $session->has_session()
			&& is_callable( array( $session, 'set_customer_session_cookie' ) ) && ! headers_sent() ) {
			$session->set_customer_session_cookie( true );
		}
		wc_add_notice( $message, 'notice' );
	}

	/**
	 * Drains the notice after session reload without changing the filtered value.
	 *
	 * @param mixed $value Redirect, REST response or checkout filter value.
	 * @return mixed The value, unchanged.
	 */
	public static function flush_notice( $value ) {
		self::flush_pending_notice();
		return $value;
	}

	/** An order-confirmation account is created during rendering; show its notice directly. */
	public static function render_pending_notice( string $content ): string {
		if ( null === self::$pending_notice || ! function_exists( 'wc_print_notice' ) ) {
			return $content;
		}

		$message              = self::$pending_notice;
		self::$pending_notice = null;
		return wc_print_notice( $message, 'notice', array(), true ) . $content;
	}

	/**
	 * Undoes the Store API's same-request copy of the logged-in cookie
	 * (`StoreApi\Authentication::set_logged_in_cookie()`) for a withheld session: its
	 * token is destroyed, and a nonce minted against it would not match the anonymous
	 * browser's next request.
	 *
	 * @param string $logged_in_cookie
	 * @param int    $expire
	 * @param int    $expiration
	 * @param int    $user_id
	 */
	public static function forget_withheld_cookie( $logged_in_cookie, $expire = 0, $expiration = 0, $user_id = 0 ): void {
		if ( 0 === self::$withheld || self::$withheld !== (int) $user_id || ! defined( 'LOGGED_IN_COOKIE' ) ) {
			return;
		}

		if ( isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) && $_COOKIE[ LOGGED_IN_COOKIE ] === $logged_in_cookie ) {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		}
	}

	/**
	 * Classic checkout attributes the order to `get_current_user_id()`, which a withheld
	 * session has reset to 0: the order still belongs to the account just created.
	 *
	 * @param int|mixed $customer_id
	 * @return int|mixed
	 */
	public static function checkout_customer_id( $customer_id ) {
		return 0 === (int) $customer_id && self::$withheld > 0 ? self::$withheld : $customer_id;
	}

	/**
	 * Whether this is WooCommerce's reset-password form being submitted for `$user`:
	 * `WC_Form_Handler::process_reset_password()`'s own fields and nonce, and the login it
	 * names. Core's `wp-login.php` reset posts none of them and creates no session. No
	 * WooCommerce presence check: the fields and the nonce identify the form, and a
	 * marker can only quiet a refusal (see the class doc).
	 */
	private static function is_shop_password_reset( \WP_User $user ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is verified below.
		if ( ! isset( $_POST['wc_reset_password'], $_POST['reset_login'] ) ) {
			return false;
		}

		$nonce = '';
		foreach ( array( 'woocommerce-reset-password-nonce', '_wpnonce' ) as $field ) {
			if ( isset( $_REQUEST[ $field ] ) && is_string( $_REQUEST[ $field ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read to be verified below.
				$nonce = sanitize_text_field( wp_unslash( $_REQUEST[ $field ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
				break;
			}
		}

		// Compared with the account's login, never stored or printed.
		$login = is_string( $_POST['reset_login'] ) ? wp_unslash( $_POST['reset_login'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return '' !== $nonce && '' !== $login
			&& false !== wp_verify_nonce( $nonce, 'reset_password' )
			&& $login === $user->user_login;
	}
}
