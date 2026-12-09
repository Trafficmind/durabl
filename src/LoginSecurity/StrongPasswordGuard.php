<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Scanner\WeakPasswordRules;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;

defined( 'ABSPATH' ) || exit;

/**
 * "Enforce strong passwords" (Login Security → Settings, Brute Force Protection card):
 * a password failing {@see WeakPasswordRules::reasons()} is **refused** when it is set,
 * for the accounts the mode covers ({@see LoginHardening::enforcing_strong_passwords()}).
 * The rules and the identity they compare against are the ones "Check passwords on
 * update" uses ({@see PasswordUpdateMonitor::identity()}), so a password accepted here
 * is never reported as weak afterwards.
 *
 * Same hooks and the same coverage as {@see CompromisedPasswordGuard}, one priority
 * earlier: the check is local, and a weak password refused first never spends a breach
 * lookup. One more: the store's sign-up — My Account, the classic checkout and the
 * block checkout — and its REST customers routes (`/wc/v1`–`v3/customers`), which only
 * `all` reaches, since a customer holds neither capability. Not covered:
 * `wp_set_password()` / `wp_update_user()` called directly.
 */
final class StrongPasswordGuard {

	/** The `WP_Error` code of a refused password. */
	public const ERROR_CODE = 'durabl_weak_password';

	/** Ahead of {@see CompromisedPasswordGuard} (10). */
	private const PRIORITY = 9;

	/**
	 * The capabilities that put an account in each mode's scope, any one of them; `all`
	 * needs none. Each mode is a superset of the narrower one: a role that manages the
	 * site without publishing stays covered under "Admins & publishers".
	 */
	private const MODE_CAPABILITIES = array(
		LoginHardening::STRONG_ADMINS            => array( 'manage_options' ),
		LoginHardening::STRONG_ADMINS_PUBLISHERS => array( 'manage_options', 'publish_posts' ),
	);

	private const USERS_ROUTE = '#^/wp/v2/users/?$#i';
	private const USER_ROUTE  = '#^/wp/v2/users/(\d+|me)/?$#i';

	/** The store's block checkout (Store API), which can create a customer account. */
	private const STORE_CHECKOUT_ROUTE = '#^/wc/store(/v1)?/checkout/?$#i';

	/** The store's REST customers: create, one account, or a batch of both. */
	private const STORE_CUSTOMERS_ROUTE = '#^/wc/v[1-3]/customers(?:/(\d+|batch))?/?$#i';

	/** A store customer's parameters, by the account field each one sets. */
	private const STORE_CUSTOMER_FIELDS = array(
		'username'   => 'user_login',
		'email'      => 'user_email',
		'first_name' => 'first_name',
		'last_name'  => 'last_name',
	);

	public static function register_hooks(): void {
		add_action( 'user_profile_update_errors', array( self::class, 'on_profile_errors' ), self::PRIORITY, 3 );
		add_action( 'validate_password_reset', array( self::class, 'on_password_reset' ), self::PRIORITY, 2 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'on_rest_request' ), self::PRIORITY, 3 );
		add_action( 'woocommerce_save_account_details_errors', array( self::class, 'on_store_account_details' ), self::PRIORITY, 2 );
		add_filter( 'woocommerce_registration_errors', array( self::class, 'on_store_registration' ), self::PRIORITY, 3 );
	}

	/**
	 * `user_profile_update_errors`: Profile, Edit User and Add New User.
	 *
	 * @param mixed $errors
	 * @param mixed $update
	 * @param mixed $user The account as submitted; `user_pass` only when a password is set.
	 */
	public static function on_profile_errors(
		$errors,
		$update = false,
		#[\SensitiveParameter]
		$user = null
	): void {
		if ( ! $errors instanceof \WP_Error || ! is_object( $user ) || ! isset( $user->user_pass ) ) {
			return;
		}

		$user_id = (bool) $update && ! empty( $user->ID ) ? (int) $user->ID : 0;
		$roles   = isset( $user->role ) && is_string( $user->role ) && '' !== $user->role ? array( $user->role ) : array();

		// `edit_user()` leaves the submitted fields slashed.
		$submitted = array(
			'user_login'   => wp_unslash( (string) ( $user->user_login ?? '' ) ),
			'user_email'   => (string) ( $user->user_email ?? '' ),
			'display_name' => wp_unslash( (string) ( $user->display_name ?? '' ) ),
			'first_name'   => wp_unslash( (string) ( $user->first_name ?? '' ) ),
			'last_name'    => wp_unslash( (string) ( $user->last_name ?? '' ) ),
		);

		if ( self::refuses( wp_unslash( $user->user_pass ), $user_id, $roles, $submitted, $errors ) ) {
			$errors->add( self::ERROR_CODE, self::message( true ), array( 'form-field' => 'pass1' ) );
		}
	}

	/**
	 * `validate_password_reset`: core's reset form (`pass1`) and the store's (`password_1`).
	 *
	 * @param mixed $errors
	 * @param mixed $user
	 */
	public static function on_password_reset( $errors, $user = null ): void {
		if ( ! $errors instanceof \WP_Error || ! $user instanceof \WP_User ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$store = ! isset( $_POST['pass1'] ) && isset( $_POST['password_1'] );

		foreach ( self::posted( 'pass1', 'password_1' ) as $password ) {
			if ( self::refuses( $password, (int) $user->ID, array(), array(), $errors ) ) {
				$errors->add( self::ERROR_CODE, self::message( ! $store ) );
				return;
			}
		}
	}

	/**
	 * Every password the form posted under these names. Each one is judged: which of
	 * them a flow saves is the flow's business (core's form saves `pass1`, the store's
	 * `password_1`), and judging only the first would let a request posting a decoy
	 * under the other name through.
	 *
	 * @return list<mixed>
	 */
	private static function posted( string ...$fields ): array {
		$passwords = array();
		foreach ( $fields as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the flow verifies its nonce or key; passwords are not sanitised.
			if ( isset( $_POST[ $field ] ) ) {
				$passwords[] = wp_unslash( $_POST[ $field ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}

		return $passwords;
	}

	/**
	 * `rest_request_before_callbacks`: REST create or update of an account carrying a
	 * password. Runs ahead of the route's permission check, so a request core will
	 * refuse anyway is left alone.
	 *
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed
	 */
	public static function on_rest_request( $response, $handler = null, $request = null ) {
		unset( $handler );

		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request || in_array( $request->get_method(), array( 'GET', 'HEAD', 'DELETE' ), true ) ) {
			return $response;
		}

		$route = $request->get_route();
		if ( 1 === preg_match( self::STORE_CHECKOUT_ROUTE, $route ) ) {
			return self::on_store_checkout( $response, $request );
		}
		if ( 1 === preg_match( self::STORE_CUSTOMERS_ROUTE, $route, $matches ) ) {
			return self::on_store_customers( $response, $request, $matches[1] ?? '' );
		}

		if ( 1 === preg_match( self::USERS_ROUTE, $route ) ) {
			$user_id = 0;
			$allowed = current_user_can( 'create_users' );
		} elseif ( 1 === preg_match( self::USER_ROUTE, $route, $matches ) ) {
			$user_id = 'me' === strtolower( $matches[1] ) ? get_current_user_id() : (int) $matches[1];
			$allowed = $user_id > 0 && current_user_can( 'edit_user', $user_id );
		} else {
			return $response;
		}

		$password = $request->get_param( 'password' );
		if ( ! $allowed || ! is_string( $password ) ) {
			return $response;
		}

		$roles = $request->get_param( 'roles' );
		$roles = is_array( $roles ) ? array_values( array_filter( $roles, 'is_string' ) ) : array();
		if ( ! PasswordScope::may_grant( $user_id, $roles ) ) {
			return $response;
		}

		$submitted = array(
			'user_login'    => (string) $request->get_param( 'username' ),
			'user_email'    => (string) $request->get_param( 'email' ),
			'display_name'  => (string) $request->get_param( 'name' ),
			'first_name'    => (string) $request->get_param( 'first_name' ),
			'last_name'     => (string) $request->get_param( 'last_name' ),
			'user_nicename' => (string) $request->get_param( 'slug' ),
		);

		if ( self::refuses( $password, $user_id, $roles, $submitted, null ) ) {
			return self::rest_refusal();
		}

		return $response;
	}

	/**
	 * The block checkout: a guest's order that creates an account sends its password as
	 * `customer_password` in a JSON body, so `woocommerce_registration_errors` finds
	 * nothing in `$_POST`. None is sent when the store generates the password.
	 *
	 * @param mixed $response
	 * @return mixed
	 */
	private static function on_store_checkout( $response, \WP_REST_Request $request ) {
		$password = $request->get_param( 'customer_password' );
		if ( 'POST' !== $request->get_method() || is_user_logged_in() || ! is_string( $password ) || '' === $password || ! self::checkout_creates_account( $request ) ) {
			return $response;
		}

		// The store names the account after the billing name, as `wp_insert_user()` derives it.
		$billing   = $request->get_param( 'billing_address' );
		$billing   = is_array( $billing ) ? $billing : array();
		$submitted = array(
			'user_email' => is_string( $billing['email'] ?? null ) ? $billing['email'] : '',
			'first_name' => is_string( $billing['first_name'] ?? null ) ? $billing['first_name'] : '',
			'last_name'  => is_string( $billing['last_name'] ?? null ) ? $billing['last_name'] : '',
		);

		if ( self::refuses( $password, 0, array( 'customer' ), $submitted, null ) ) {
			return self::rest_refusal();
		}

		return $response;
	}

	/**
	 * The store's REST customers routes, which set a password through
	 * `WC_Customer::set_password()` and reach none of the hooks above. Judged only for a
	 * caller the route's own permission check will let through (`create_customers`,
	 * `edit_user` on the account, `promote_users` for a batch), as the users routes are.
	 *
	 * @param mixed  $response
	 * @param string $target `''` to create, an account id, or `batch`.
	 * @return mixed
	 */
	private static function on_store_customers( $response, \WP_REST_Request $request, string $target ) {
		if ( 'batch' === strtolower( $target ) ) {
			if ( ! current_user_can( 'promote_users' ) ) {
				return $response;
			}

			$items = array();
			foreach ( array( 'create', 'update' ) as $action ) {
				$list = $request->get_param( $action );
				foreach ( is_array( $list ) ? $list : array() as $item ) {
					// A batch create carries no `id`, so it reads as a new account.
					$items[] = is_array( $item ) ? $item + array( 'id' => 0 ) : array();
				}
			}
		} else {
			$user_id = (int) $target;
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- the store's own capability, checked by its create route.
			if ( ! ( $user_id > 0 ? current_user_can( 'edit_user', $user_id ) : current_user_can( 'create_customers' ) ) ) {
				return $response;
			}

			$items = array( array( 'id' => $user_id ) );
			foreach ( array_merge( array( 'password' ), array_keys( self::STORE_CUSTOMER_FIELDS ) ) as $param ) {
				$items[0][ $param ] = $request->get_param( $param );
			}
		}

		foreach ( $items as $item ) {
			$user_id   = (int) ( $item['id'] ?? 0 );
			$submitted = array();
			foreach ( self::STORE_CUSTOMER_FIELDS as $param => $field ) {
				$submitted[ $field ] = is_string( $item[ $param ] ?? null ) ? $item[ $param ] : '';
			}

			if ( self::refuses( $item['password'] ?? null, $user_id, $user_id > 0 ? array() : array( 'customer' ), $submitted, null ) ) {
				return self::rest_refusal();
			}
		}

		return $response;
	}

	/**
	 * Whether the store will create an account from this checkout, as its Store API
	 * decides: sign-up at checkout enabled, and either required or asked for. Otherwise
	 * the password is ignored and the order goes through as a guest's.
	 */
	private static function checkout_creates_account( \WP_REST_Request $request ): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->checkout()->is_registration_enabled() ) {
			return false;
		}

		return WC()->checkout()->is_registration_required() || (bool) $request->get_param( 'create_account' );
	}

	/**
	 * `woocommerce_save_account_details_errors`: the store's account details form.
	 *
	 * @param mixed $errors
	 * @param mixed $user
	 */
	public static function on_store_account_details(
		$errors,
		#[\SensitiveParameter]
		$user = null
	): void {
		if ( ! $errors instanceof \WP_Error || ! is_object( $user ) || ! isset( $user->user_pass ) ) {
			return;
		}

		$submitted = array(
			'user_email'   => (string) ( $user->user_email ?? '' ),
			'display_name' => (string) ( $user->display_name ?? '' ),
		);

		if ( self::refuses( wp_unslash( $user->user_pass ), (int) ( $user->ID ?? 0 ), array(), $submitted, $errors ) ) {
			$errors->add( self::ERROR_CODE, self::message( false ) );
		}
	}

	/**
	 * `woocommerce_registration_errors`: the store's sign-up and checkout account
	 * creation. The filter carries no password, so it is read from the form: `password`
	 * on My Account, `account_password` on checkout. None when the store generates it.
	 *
	 * @param mixed $errors
	 * @param mixed $username The login asked for, or the one generated.
	 * @param mixed $email
	 * @return mixed
	 */
	public static function on_store_registration( $errors, $username = '', $email = '' ) {
		if ( ! $errors instanceof \WP_Error ) {
			return $errors;
		}

		// The classic checkout names the account after the billing name; My Account sends none.
		// The names as the store saves them (wc_clean(), that is sanitize_text_field()); compared, never stored.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the store verifies its nonce.
		$submitted = array(
			'user_login' => is_string( $username ) ? $username : '',
			'user_email' => is_string( $email ) ? $email : '',
			'first_name' => isset( $_POST['billing_first_name'] ) && is_string( $_POST['billing_first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_first_name'] ) ) : '',
			'last_name'  => isset( $_POST['billing_last_name'] ) && is_string( $_POST['billing_last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_last_name'] ) ) : '',
		);
		// phpcs:enable

		foreach ( self::posted( 'password', 'account_password' ) as $password ) {
			if ( self::refuses( $password, 0, array( 'customer' ), $submitted, $errors ) ) {
				$errors->add( self::ERROR_CODE, self::message( false ) );
				break;
			}
		}

		return $errors;
	}

	/**
	 * Whether this password, set for this account, is refused. Fail-open: an error
	 * while judging lets the password through.
	 *
	 * @param mixed                 $password
	 * @param string[]              $roles     Roles granted in the same save.
	 * @param array<string, string> $submitted Account fields sent with the password.
	 */
	private static function refuses(
		#[\SensitiveParameter]
		$password,
		int $user_id,
		array $roles,
		array $submitted,
		?\WP_Error $errors
	): bool {
		if ( ! is_string( $password ) || '' === $password || ( null !== $errors && array() !== $errors->get_error_codes() ) ) {
			return false;
		}

		try {
			$mode = LoginHardening::enforcing_strong_passwords();
			if ( LoginHardening::STRONG_OFF === $mode ) {
				return false;
			}

			$capabilities = self::MODE_CAPABILITIES[ $mode ] ?? array();
			if ( array() !== $capabilities && ! self::covered( $user_id, $roles, $capabilities ) ) {
				return false;
			}

			return array() !== WeakPasswordRules::reasons( $password, PasswordUpdateMonitor::identity( self::account( $user_id, $submitted ) ) );
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Strong password check failed; the password was accepted.', array( 'exception' => get_class( $e ) ) );
			return false;
		}
	}

	/**
	 * Whether the account is in scope through any of the capabilities.
	 *
	 * @param string[] $roles
	 * @param string[] $capabilities
	 */
	private static function covered( int $user_id, array $roles, array $capabilities ): bool {
		foreach ( $capabilities as $capability ) {
			if ( PasswordScope::covers( $user_id, $roles, $capability ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The account as it will be after this save: what is stored, with the fields sent
	 * alongside the password over it.
	 *
	 * @param array<string, string> $submitted
	 * @return object
	 */
	private static function account( int $user_id, array $submitted ) {
		$stored  = $user_id > 0 ? get_userdata( $user_id ) : false;
		$account = (object) array(
			'user_login'    => false !== $stored ? $stored->user_login : '',
			'user_email'    => false !== $stored ? $stored->user_email : '',
			'display_name'  => false !== $stored ? $stored->display_name : '',
			// A new account gets its nicename from the login, as `wp_insert_user()` derives it.
			'user_nicename' => false !== $stored ? $stored->user_nicename : sanitize_title( mb_substr( (string) ( $submitted['user_login'] ?? '' ), 0, 50 ) ),
		);

		foreach ( $submitted as $field => $value ) {
			if ( '' !== $value ) {
				$account->$field = $value;
			}
		}

		// A new account with no display name gets one from its names, as `wp_insert_user()` does.
		if ( $user_id <= 0 && '' === $account->display_name ) {
			$names                 = trim( ( $submitted['first_name'] ?? '' ) . ' ' . ( $submitted['last_name'] ?? '' ) );
			$account->display_name = '' !== $names ? $names : $account->user_login;
		}

		return $account;
	}

	/** The REST refusal: 400, one fixed sentence. */
	private static function rest_refusal(): \WP_Error {
		return ApiError::validation(
			self::ERROR_CODE,
			__( 'This password is too weak. Choose a longer password that does not repeat your username, email address, name or site name.', 'durabl' )
		);
	}

	/**
	 * The refusal, in the style of the screen showing it.
	 *
	 * @param bool $prefixed Whether the screen shows core's "Error:" prefix style.
	 */
	private static function message( bool $prefixed ): string {
		$text = __( 'This password is too weak. Choose a longer password that does not repeat your username, email address, name or site name.', 'durabl' );

		/* translators: %s: the reason a password was refused */
		return $prefixed ? sprintf( __( '<strong>Error:</strong> %s', 'durabl' ), $text ) : $text;
	}
}
