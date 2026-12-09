<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\CompromisedPasswordService;
use Durabl\Plugin\Tools\FixedWindowCounter;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;

defined( 'ABSPATH' ) || exit;

/**
 * "Block compromised passwords" (Login Security → Settings, Brute Force Protection
 * card): a password found in a known data breach is **refused** when it is set, for
 * administrators only or for every account that can publish posts
 * ({@see LoginHardening::blocking_compromised_passwords()}).
 * The lookup is {@see CompromisedPasswordService}: only a five-character SHA-1 prefix
 * leaves the site.
 *
 * **Fail-open.** A site without an account and without the "Breached password check"
 * consent, an unusable key, an unreachable panel or a malformed answer lets
 * the password through and logs one line: refusing every save while the network is
 * down would lock administrators out of their own profile screen.
 *
 * **Coverage is where a save can still be refused with the plaintext in hand:**
 * - `user_profile_update_errors` — Profile, Edit User and Add New User;
 * - `validate_password_reset` — the lost-password form on wp-login.php and the
 *   store's reset form (`pass1` / `password_1`);
 * - `rest_request_before_callbacks` — REST `POST /wp/v2/users`, `/users/<id>` and
 *   `/users/me`. Not `rest_pre_insert_user`: the users controller ignores a
 *   `WP_Error` returned from that filter and saves (or answers 200) anyway.
 * - `woocommerce_save_account_details_errors` — the store's account details form,
 *   which a shop's administrators and editors use as well. The store's sign-up form
 *   is not hooked: a new customer can neither administer nor publish.
 *
 * Not covered: `wp_set_password()` and `wp_update_user()` called directly (WP-CLI,
 * another plugin) — no hook there can refuse the write. Those paths stay with
 * "Check passwords on update", which reports instead
 * ({@see PasswordUpdateMonitor}). Nor is a role promotion of an account whose breached
 * password was accepted while it was out of scope: that save carries no password.
 *
 * An account is in scope when it is a super administrator, holds the mode's
 * capability (`manage_options` for administrators, `publish_posts` for publishers) on
 * the blog serving the request or — on a network — on any blog it belongs to, or is
 * granted a role carrying it in the same save — a new account with no role named gets
 * the site's default role. A role counts only where core will grant it: the forms
 * drop a role the actor may not give, and the REST filter skips a request naming one
 * ({@see PasswordScope::may_grant()}). The plaintext is never stored or logged.
 *
 * **Lookups are budgeted per account** ({@see self::THROTTLE_LOOKUPS} per
 * {@see self::THROTTLE_WINDOW}): every one spends the installation's daily panel quota,
 * and once that is gone the fail-open lets every breached password through until the
 * day turns. Past the budget the save is refused, not let through — the account making
 * the requests is the only one that can exhaust its own budget, and accepting would make
 * the limit a way around the check.
 */
final class CompromisedPasswordGuard {

	/** The `WP_Error` code of a refused password. */
	public const ERROR_CODE = 'durabl_compromised_password';

	/** The `WP_Error` code of a save refused because the account's lookup budget is spent. */
	public const THROTTLED_CODE = 'durabl_compromised_password_throttled';

	/** Lookups one account may make per window — far above any person changing a password. */
	public const THROTTLE_LOOKUPS = 10;

	/** The window of that budget, in seconds (15 minutes). */
	public const THROTTLE_WINDOW = 900;

	/** The `FixedWindowCounter` bucket of the budget. */
	private const THROTTLE_BUCKET = 'compromised_password';

	/**
	 * The capability that puts an account in each mode's scope; `off` has none. Shared with
	 * the sign-in check ({@see CompromisedPasswordSignInGuard}), whose modes are the same.
	 */
	public const MODE_CAPABILITIES = array(
		LoginHardening::COMPROMISED_ADMINS     => 'manage_options',
		LoginHardening::COMPROMISED_PUBLISHERS => 'publish_posts',
	);

	/** Core's users collection (create) and one account (update), `me` included. */
	private const USERS_ROUTE = '#^/wp/v2/users/?$#i';
	private const USER_ROUTE  = '#^/wp/v2/users/(\d+|me)/?$#i';

	/**
	 * Resolves the lookup; set by {@see self::register_hooks()}.
	 *
	 * @var (callable(): CompromisedPasswordService)|null
	 */
	private static $resolve = null;

	/**
	 * Whether this request is over its account's budget, once asked: one save can reach
	 * the guard through more than one hook, and each call to the counter is a hit.
	 *
	 * @var bool|null
	 */
	private static $throttled;

	/**
	 * Wire the hooks; the lookup graph is built only for a password that is in scope.
	 *
	 * @param callable(): CompromisedPasswordService $resolve
	 */
	public static function register_hooks( callable $resolve ): void {
		self::$resolve = $resolve;

		add_action( 'user_profile_update_errors', array( self::class, 'on_profile_errors' ), 10, 3 );
		add_action( 'validate_password_reset', array( self::class, 'on_password_reset' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'on_rest_request' ), 10, 3 );
		add_action( 'woocommerce_save_account_details_errors', array( self::class, 'on_store_account_details' ), 10, 2 );
	}

	/** Forget the wiring. For tests. */
	public static function reset(): void {
		self::$resolve   = null;
		self::$throttled = null;
	}

	/**
	 * `user_profile_update_errors`: Profile / Edit User / Add New User, before
	 * `wp_insert_user()` / `wp_update_user()` hashes the password.
	 *
	 * @param mixed $errors
	 * @param mixed $update Whether an existing account is being saved.
	 * @param mixed $user   The account as submitted; `user_pass` is set only when the
	 *                      form sets a password, `role` only when it sets a role.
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

		// `edit_user()` copies `$_POST['pass1']` without unslashing it; the breach corpus
		// holds the password as typed.
		$code = self::refusal( wp_unslash( $user->user_pass ), $user_id, $roles, $errors );
		if ( null !== $code ) {
			$errors->add( $code, self::message( $code, true ), array( 'form-field' => 'pass1' ) );
		}
	}

	/**
	 * `validate_password_reset`: the reset form, once core has verified the reset key.
	 * The action also fires when the form is only displayed — no password then.
	 *
	 * @param mixed $errors
	 * @param mixed $user The account the key resolved to, or a `WP_Error`.
	 */
	public static function on_password_reset( $errors, $user = null ): void {
		if ( ! $errors instanceof \WP_Error || ! $user instanceof \WP_User ) {
			return;
		}

		// Core's own reset form saves `pass1`, the store's `password_1`; both are behind
		// a reset key verified before this action. Each one posted is judged: judging
		// only the first would let a decoy under the other name through. Passwords are
		// not sanitised.
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		foreach ( array( 'pass1', 'password_1' ) as $field ) {
			$password = isset( $_POST[ $field ] ) ? wp_unslash( $_POST[ $field ] ) : null;

			$code = self::refusal( is_string( $password ) ? $password : null, (int) $user->ID, array(), $errors );
			if ( null !== $code ) {
				$errors->add( $code, self::message( $code, ! isset( $_POST['password_1'] ) ) );
				return;
			}
		}
		// phpcs:enable
	}

	/**
	 * `rest_request_before_callbacks`: a REST create or update of an account carrying
	 * a password, refused before the controller runs. This filter runs ahead of the
	 * route's own permission check, so the caller's right to make that save — roles
	 * included — is checked here first: a request core is about to refuse must not
	 * spend a lookup, whether it comes from an anonymous caller or from a subscriber
	 * naming a role only to be judged as an administrator.
	 *
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request
	 * @return mixed The response unchanged, or a `WP_Error` refusing the save.
	 */
	public static function on_rest_request( $response, $handler = null, $request = null ) {
		unset( $handler );

		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request || in_array( $request->get_method(), array( 'GET', 'HEAD', 'DELETE' ), true ) ) {
			return $response;
		}

		$route = $request->get_route();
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

		$code = self::refusal( $password, $user_id, $roles, null );
		if ( self::THROTTLED_CODE === $code ) {
			return ApiError::rate_limited(
				self::THROTTLED_CODE,
				__( 'Too many password changes in a short time. Please wait a few minutes and try again.', 'durabl' )
			);
		}

		if ( self::ERROR_CODE === $code ) {
			return new \WP_Error(
				self::ERROR_CODE,
				__( 'This password was found in a known data breach. Choose a different password.', 'durabl' ),
				array( 'status' => 400 )
			);
		}

		return $response;
	}

	/**
	 * `woocommerce_save_account_details_errors`: the store's account details form;
	 * `user_pass` is set only when the customer changes the password.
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

		// The store copies `$_POST['password_1']` without unslashing it, as core does.
		$code = self::refusal( wp_unslash( $user->user_pass ), (int) ( $user->ID ?? 0 ), array(), $errors );
		if ( null !== $code ) {
			$errors->add( $code, self::message( $code, false ) );
		}
	}

	/**
	 * Why this password, set for this account, is refused — {@see self::ERROR_CODE},
	 * {@see self::THROTTLED_CODE} — or null when it is not. Cheapest first: an empty
	 * password or a save already refused for another reason, then the option, then whom
	 * it applies to, then the account's budget, and only then the lookup.
	 *
	 * @param mixed     $password
	 * @param int       $user_id  0 for an account not created yet.
	 * @param string[]  $roles    Roles granted in the same save.
	 * @param ?\WP_Error $errors  The save's errors so far, when the hook has them.
	 */
	private static function refusal(
		#[\SensitiveParameter]
		$password,
		int $user_id,
		array $roles,
		?\WP_Error $errors
	): ?string {
		if ( ! is_string( $password ) || '' === $password || ( null !== $errors && array() !== $errors->get_error_codes() ) || null === self::$resolve ) {
			return null;
		}

		try {
			$capability = self::MODE_CAPABILITIES[ LoginHardening::blocking_compromised_passwords() ] ?? null;
			if ( null === $capability || ! PasswordScope::covers( $user_id, $roles, $capability ) ) {
				return null;
			}

			// Without an account and without "Breached password check" nothing is sent,
			// so nothing is counted against the account either.
			if ( ! CompromisedPasswordService::lookup_permitted() ) {
				return null;
			}

			if ( self::throttled( $user_id ) ) {
				Logger::log_debug( 'Compromised password check refused: too many lookups for one account.' );
				return self::THROTTLED_CODE;
			}

			return true === ( self::$resolve )()->is_compromised( $password ) ? self::ERROR_CODE : null;
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Compromised password check failed; the password was accepted.', array( 'exception' => get_class( $e ) ) );
			return null;
		}
	}

	/**
	 * Whether the account behind this save has spent its lookup budget. The account is
	 * the one making the request; a signed-out reset is the account the reset key
	 * resolved to, which is the only one that link can spend for. Counted once per
	 * request, so a save reaching more than one hook is one hit.
	 */
	private static function throttled( int $user_id ): bool {
		if ( null === self::$throttled ) {
			$actor           = get_current_user_id();
			$key             = $actor > 0 ? 'actor:' . $actor : ( $user_id > 0 ? 'account:' . $user_id : '' );
			self::$throttled = FixedWindowCounter::exceeded( self::THROTTLE_BUCKET, $key, self::THROTTLE_LOOKUPS, self::THROTTLE_WINDOW );
		}

		return self::$throttled;
	}

	/**
	 * The refusal, in the style of the screen showing it.
	 *
	 * @param string $code     {@see self::ERROR_CODE} or {@see self::THROTTLED_CODE}.
	 * @param bool   $prefixed Whether the screen shows core's "Error:" prefix style.
	 */
	private static function message( string $code, bool $prefixed ): string {
		$text = self::THROTTLED_CODE === $code
			? __( 'Too many password changes in a short time. Please wait a few minutes and try again.', 'durabl' )
			: __( 'This password was found in a known data breach. Choose a different password.', 'durabl' );

		/* translators: %s: the reason a password was refused */
		return $prefixed ? sprintf( __( '<strong>Error:</strong> %s', 'durabl' ), $text ) : $text;
	}
}
