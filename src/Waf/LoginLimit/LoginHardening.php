<?php

namespace Durabl\Plugin\Waf\LoginLimit;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\WpVersion;

defined( 'ABSPATH' ) || exit;

/**
 * Login hardening — the eight brute force options that are not a lockout, saved
 * with it from the one Brute Force Protection card (Login Security → Settings):
 * one error text for every failed sign-in, no username discovery for
 * anonymous visitors, the `admin` login reserved
 * against self-registration, an optional switch that turns application
 * passwords off, an optional refusal of write requests carrying neither a
 * User-Agent nor a Referer (enforced by
 * {@see \Durabl\Plugin\Waf\MissingHeaders\MissingHeadersFirewall}), and a
 * strength check of every newly set password (enforced by
 * {@see \Durabl\Plugin\LoginSecurity\PasswordUpdateMonitor}), which reports a
 * weak one and never refuses it, and the refusal of a password found in a known
 * data breach (enforced by
 * {@see \Durabl\Plugin\LoginSecurity\CompromisedPasswordGuard}) — for
 * administrators only, for every account that can publish posts, or for none —
 * and the refusal of a weak password (enforced by
 * {@see \Durabl\Plugin\LoginSecurity\StrongPasswordGuard}).
 *
 * The first four are about what an attacker learns or can reach before the
 * lockout ({@see LoginLimiter}) ever counts: a brute force run starts by
 * collecting usernames, and a login form that answers "unknown user" and "wrong
 * password" differently confirms each one for free. Application passwords are the
 * one sign-in path the lockout does not cover (REST's Basic auth never reaches
 * `wp_authenticate()`), so switching them off is how that path is closed. The
 * rest are not about discovery: the missing-headers refusal turns away
 * scripted write requests that identify themselves by nothing, and the password
 * checks report or refuse a weak password before a guess finds it.
 *
 * **Cheap on the request path by construction.** Every callback but one does its
 * own inexpensive test first (a failed login, an `author` query var, a users route,
 * the users sitemap, a registration naming `admin`) and reads its option only
 * then. The exception is `wp_is_application_passwords_available`, which core
 * asks on nearly every anonymous request (`wp_validate_application_password()` on
 * `determine_current_user`), so that option is autoloaded on single-site and in
 * `NetworkOptionsMigrator::prime_keys()` on multisite. The missing-headers switch
 * shares that treatment for a different reason: it is read only after its own free
 * test, but that test passes for every request of the flood the switch exists to
 * refuse. The three password options are read only when a password is set or an
 * account created, and the sign-in breach check only once a sign-in has resolved
 * an account (after its own free test, which a failed attempt does not pass), so
 * they stay out of both, autoload off.
 *
 * Network-scoped like the lockout settings: one set for every blog, configured on
 * Login Security's Settings tab, which only the network admin is served. All nine
 * answer to the same master switch as the lockout (`LoginLimiter::OPTION_ENABLED`):
 * one switch for the whole card.
 */
class LoginHardening {

	public const OPTION_MASK_LOGIN_ERRORS             = DURABL_PREFIX . 'login_hardening_mask_errors';
	public const OPTION_PREVENT_USER_ENUMERATION      = DURABL_PREFIX . 'login_hardening_prevent_user_enumeration';
	public const OPTION_DISABLE_APPLICATION_PASSWORDS = DURABL_PREFIX . 'login_hardening_disable_application_passwords';
	public const OPTION_RESERVE_ADMIN_USERNAME        = DURABL_PREFIX . 'login_hardening_reserve_admin';
	public const OPTION_BLOCK_MISSING_HEADERS         = DURABL_PREFIX . 'login_hardening_block_missing_headers';
	public const OPTION_CHECK_PASSWORDS_ON_UPDATE     = DURABL_PREFIX . 'login_hardening_check_passwords_on_update';
	public const OPTION_BLOCK_COMPROMISED_PASSWORDS   = DURABL_PREFIX . 'login_hardening_block_compromised_passwords';
	public const OPTION_ENFORCE_STRONG_PASSWORDS      = DURABL_PREFIX . 'login_hardening_enforce_strong_passwords';
	public const OPTION_CHECK_COMPROMISED_ON_LOGIN    = DURABL_PREFIX . 'login_hardening_check_compromised_on_login';

	/**
	 * "Block compromised passwords": nobody, administrators only, or every account that
	 * can publish posts. Never every account: a subscriber's or a customer's breached
	 * password reaches nothing an attacker wants, and refusing it is friction on the
	 * sign-up forms with no protection behind it.
	 */
	public const COMPROMISED_OFF        = 'off';
	public const COMPROMISED_ADMINS     = 'admins';
	public const COMPROMISED_PUBLISHERS = 'publishers';
	public const COMPROMISED_MODES      = array( self::COMPROMISED_OFF, self::COMPROMISED_ADMINS, self::COMPROMISED_PUBLISHERS );

	/** "Enforce strong passwords": nobody, administrators, administrators and publishers, or every account. */
	public const STRONG_OFF               = 'off';
	public const STRONG_ADMINS            = 'admins';
	public const STRONG_ADMINS_PUBLISHERS = 'admins_publishers';
	public const STRONG_ALL               = 'all';
	public const STRONG_MODES             = array( self::STRONG_OFF, self::STRONG_ADMINS, self::STRONG_ADMINS_PUBLISHERS, self::STRONG_ALL );

	public const DEFAULT_MASK_LOGIN_ERRORS             = true;
	public const DEFAULT_PREVENT_USER_ENUMERATION      = true;
	public const DEFAULT_DISABLE_APPLICATION_PASSWORDS = false;
	public const DEFAULT_RESERVE_ADMIN_USERNAME        = true;

	/** Off: a server-to-server client may legitimately send neither header. */
	public const DEFAULT_BLOCK_MISSING_HEADERS = false;

	/** On: the check only reports a weak password, it never refuses one. */
	public const DEFAULT_CHECK_PASSWORDS_ON_UPDATE = true;

	/**
	 * Administrators only: the accounts a breached password costs the most on, and
	 * the refusal never reaches a visitor's own sign-up or store account.
	 */
	public const DEFAULT_BLOCK_COMPROMISED_PASSWORDS = self::COMPROMISED_ADMINS;

	public const DEFAULT_ENFORCE_STRONG_PASSWORDS = self::STRONG_ADMINS;

	/**
	 * "Check passwords at sign-in": the same choices as {@see self::COMPROMISED_MODES},
	 * off by default because each check sends a hash prefix to an external service
	 * (wordpress.org guideline 7), and independent of the save-time refusal above.
	 */
	public const DEFAULT_CHECK_COMPROMISED_ON_LOGIN = self::COMPROMISED_OFF;

	/** The login a self-registration may not claim while no account carries it. */
	public const RESERVED_USERNAME = 'admin';

	/** The `WP_Error` code of a registration refused for the reserved login. */
	public const RESERVED_USERNAME_CODE = 'durabl_reserved_username';

	/** Attempts at a free suffixed login before the last candidate is handed back as is. */
	private const RENAME_ATTEMPTS = 10;

	/**
	 * The `WP_Error` data key a masked login error keeps its real code under, so the
	 * lockout's unknown-username rule still sees `invalid_username` behind the mask.
	 */
	public const ORIGINAL_CODE_DATA = 'durabl_original_code';

	/**
	 * The `WP_Error` data key a masked login error keeps the refusal's own message under,
	 * for the one caller entitled to it: the passkey route, whose account holder the
	 * assertion has already proved ({@see self::original_message()}).
	 */
	public const ORIGINAL_MESSAGE_DATA = 'durabl_original_message';

	/**
	 * The codes whose messages tell an unknown user from a wrong password — and the
	 * "passkeys only" refusal, which names an existing account that signs in by passkey
	 * whether or not the password was right — and the two refusals that are answered
	 * only once the password *was* right (a required reset, a breach check that could
	 * not finish), which would otherwise tell a credential-stuffing run which pairs hit.
	 *
	 * Masking hides the **text** of all of these. It equalises the clock only for
	 * {@see self::UNHASHED_CODES}. The last two still cost more than a wrong password:
	 * the second password check, the breach lookup's panel call (up to
	 * `CompromisedPasswordService::SIGN_IN_TIMEOUT_SECONDS`, at most once per check
	 * interval per account) and, on a multisite network, the blog walk behind
	 * `PasswordScope::covers()`. The reset email is sent in the request and adds to the
	 * delay. The remaining difference is documented in `LoginSecurity/CLAUDE.md`.
	 */
	private const REVEALING_CODES = array(
		'invalid_username',
		'invalid_email',
		'incorrect_password',
		\Durabl\Plugin\LoginSecurity\PasswordAuthGate::ERROR_CODE,
		\Durabl\Plugin\QuickActions\PasswordResetGate::ERROR_CODE,
		\Durabl\Plugin\LoginSecurity\CompromisedPasswordSignInGuard::ERROR_CODE,
	);

	/**
	 * After {@see LoginLimiter::refuse_locked()} (99), so a lockout refusal is
	 * never rewritten into a plain "wrong password".
	 */
	private const MASK_PRIORITY = 100;

	/**
	 * The login error mask: after `PasswordResetGate::hold_sign_in()` (100), whose
	 * refusal it has to rewrite.
	 */
	private const LOGIN_MASK_PRIORITY = 101;

	/**
	 * Before {@see LoginLimiter::refuse_locked()} (99): the lockout replaces the error
	 * that tells an unknown user apart, and a locked IP must not keep a timing oracle
	 * its refused attempts no longer even count against.
	 */
	private const EQUALIZE_PRIORITY = 98;

	/**
	 * The codes answered before any password is checked: core's two for an unknown
	 * name, and the "passkeys only" refusal, which `wp_authenticate_user` returns ahead
	 * of the password check. Masked alike, so they must cost alike.
	 */
	private const UNHASHED_CODES = array(
		'invalid_username',
		'invalid_email',
		\Durabl\Plugin\LoginSecurity\PasswordAuthGate::ERROR_CODE,
	);

	/**
	 * The legacy reset mask runs after every other `lostpassword_post` subscriber — the
	 * lockout's refusal and any third-party check included — which is where 5.5+ runs
	 * `lostpassword_errors`.
	 */
	private const LEGACY_RESET_MASK_PRIORITY = PHP_INT_MAX;

	/** Core's users collection and single-user routes; `/users/me` is neither. */
	private const USERS_ROUTE = '#^/wp/v2/users/?$#i';
	private const USER_ROUTE  = '#^/wp/v2/users/(\d+)/?$#i';

	public static function register_hooks(): void {
		add_filter( 'authenticate', array( self::class, 'equalize_unknown_user' ), self::EQUALIZE_PRIORITY, 3 );
		add_filter( 'authenticate', array( self::class, 'mask_login_error' ), self::LOGIN_MASK_PRIORITY, 1 );
		if ( WpVersion::at_least( '5.5' ) ) {
			add_filter( 'lostpassword_errors', array( self::class, 'mask_unknown_reset' ), self::MASK_PRIORITY, 2 );
		} else {
			// WordPress < 5.5 has no `lostpassword_errors`: the last `lostpassword_post` is the
			// final word before core decides (see mask_unknown_reset_before_errors()).
			add_action( 'lostpassword_post', array( self::class, 'mask_unknown_reset_before_errors' ), self::LEGACY_RESET_MASK_PRIORITY, 2 );
		}
		add_filter( 'request', array( self::class, 'block_author_scan' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'block_rest_users' ), 10, 3 );
		add_filter( 'oembed_response_data', array( self::class, 'strip_oembed_author' ) );
		add_filter( 'wp_sitemaps_add_provider', array( self::class, 'drop_users_sitemap' ), 10, 2 );
		add_filter( 'wp_is_application_passwords_available', array( self::class, 'application_passwords_available' ) );
		add_filter( 'registration_errors', array( self::class, 'reserve_registration_username' ), 10, 2 );
		add_filter( 'wpmu_validate_user_signup', array( self::class, 'reserve_signup_username' ) );
		add_filter( 'woocommerce_registration_errors', array( self::class, 'reserve_store_registration_username' ), 10, 2 );
		add_filter( 'woocommerce_new_customer_username', array( self::class, 'rename_generated_username' ) );
	}

	// ── Settings ───────────────────────────────────────────────────────────

	public static function mask_login_errors(): bool {
		return (bool) NetworkOptions::get( self::OPTION_MASK_LOGIN_ERRORS, self::DEFAULT_MASK_LOGIN_ERRORS );
	}

	public static function prevent_user_enumeration(): bool {
		return (bool) NetworkOptions::get( self::OPTION_PREVENT_USER_ENUMERATION, self::DEFAULT_PREVENT_USER_ENUMERATION );
	}

	public static function disable_application_passwords(): bool {
		return (bool) NetworkOptions::get( self::OPTION_DISABLE_APPLICATION_PASSWORDS, self::DEFAULT_DISABLE_APPLICATION_PASSWORDS );
	}

	public static function reserve_admin_username(): bool {
		return (bool) NetworkOptions::get( self::OPTION_RESERVE_ADMIN_USERNAME, self::DEFAULT_RESERVE_ADMIN_USERNAME );
	}

	public static function block_missing_headers(): bool {
		return (bool) NetworkOptions::get( self::OPTION_BLOCK_MISSING_HEADERS, self::DEFAULT_BLOCK_MISSING_HEADERS );
	}

	public static function check_passwords_on_update(): bool {
		return (bool) NetworkOptions::get( self::OPTION_CHECK_PASSWORDS_ON_UPDATE, self::DEFAULT_CHECK_PASSWORDS_ON_UPDATE );
	}

	/** One of {@see self::COMPROMISED_MODES}; anything else stored reads as the default. */
	public static function block_compromised_passwords(): string {
		$mode = NetworkOptions::get( self::OPTION_BLOCK_COMPROMISED_PASSWORDS, self::DEFAULT_BLOCK_COMPROMISED_PASSWORDS );

		return in_array( $mode, self::COMPROMISED_MODES, true ) ? $mode : self::DEFAULT_BLOCK_COMPROMISED_PASSWORDS;
	}

	/** One of {@see self::COMPROMISED_MODES}; anything else stored reads as the default. */
	public static function check_compromised_on_login(): string {
		$mode = NetworkOptions::get( self::OPTION_CHECK_COMPROMISED_ON_LOGIN, self::DEFAULT_CHECK_COMPROMISED_ON_LOGIN );

		return in_array( $mode, self::COMPROMISED_MODES, true ) ? $mode : self::DEFAULT_CHECK_COMPROMISED_ON_LOGIN;
	}

	/** One of {@see self::STRONG_MODES}; anything else stored reads as the default. */
	public static function enforce_strong_passwords(): string {
		$mode = NetworkOptions::get( self::OPTION_ENFORCE_STRONG_PASSWORDS, self::DEFAULT_ENFORCE_STRONG_PASSWORDS );

		return in_array( $mode, self::STRONG_MODES, true ) ? $mode : self::DEFAULT_ENFORCE_STRONG_PASSWORDS;
	}

	// What is in force: the option **and** the tab's master switch
	// ({@see LoginLimiter::is_enabled()}), which turns every brute force option on or
	// off at once. The getters above answer the stored option alone, for the screen.

	public static function masking(): bool {
		return self::mask_login_errors() && LoginLimiter::is_enabled();
	}

	private static function hiding_users(): bool {
		return self::prevent_user_enumeration() && LoginLimiter::is_enabled();
	}

	/**
	 * The switch first: it is primed and off by default, so the ordinary request
	 * never reads the master option at all.
	 */
	private static function blocking_application_passwords(): bool {
		return self::disable_application_passwords() && LoginLimiter::is_enabled();
	}

	private static function reserving_admin_username(): bool {
		return self::reserve_admin_username() && LoginLimiter::is_enabled();
	}

	/**
	 * Whether the missing-headers refusal is in force. Public: the firewall layer
	 * asks it, once its own free test has matched. The switch first, for the same
	 * reason as {@see self::blocking_application_passwords()}.
	 */
	public static function blocking_missing_headers(): bool {
		return self::block_missing_headers() && LoginLimiter::is_enabled();
	}

	/**
	 * Whether a newly set password is checked. Public: the password-change hooks ask
	 * it before they keep anything ({@see \Durabl\Plugin\LoginSecurity\PasswordUpdateMonitor}).
	 */
	public static function checking_passwords_on_update(): bool {
		return self::check_passwords_on_update() && LoginLimiter::is_enabled();
	}

	/**
	 * Which accounts a breached password is refused for, as in force: `off` while the
	 * master switch is. Public: the password-save hooks ask it before anything else
	 * ({@see \Durabl\Plugin\LoginSecurity\CompromisedPasswordGuard}).
	 */
	public static function blocking_compromised_passwords(): string {
		$mode = self::block_compromised_passwords();

		return self::COMPROMISED_OFF !== $mode && LoginLimiter::is_enabled() ? $mode : self::COMPROMISED_OFF;
	}

	/**
	 * Which accounts have their password checked against known breaches when they sign
	 * in, as in force: `off` while the master switch is. Public: the sign-in check asks
	 * it before anything else ({@see \Durabl\Plugin\LoginSecurity\CompromisedPasswordSignInGuard}).
	 */
	public static function checking_compromised_on_login(): string {
		$mode = self::check_compromised_on_login();

		return self::COMPROMISED_OFF !== $mode && LoginLimiter::is_enabled() ? $mode : self::COMPROMISED_OFF;
	}

	/** Which accounts a weak password is refused for, as in force: `off` while the master switch is. */
	public static function enforcing_strong_passwords(): string {
		$mode = self::enforce_strong_passwords();

		return self::STRONG_OFF !== $mode && LoginLimiter::is_enabled() ? $mode : self::STRONG_OFF;
	}

	/**
	 * Seed the application-password and missing-headers switches with their
	 * defaults, autoloaded. Both are read on the request path, and until the form
	 * is first saved the rows do not exist: without a persistent object cache a
	 * missing option is not in `alloptions`, so on single-site each such request
	 * paid its own SELECT (a network's are primed with the other hot keys).
	 * Claim-shaped, so a saved value is never overwritten.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION_DISABLE_APPLICATION_PASSWORDS, (int) self::DEFAULT_DISABLE_APPLICATION_PASSWORDS, true );
		NetworkOptions::claim( self::OPTION_BLOCK_MISSING_HEADERS, (int) self::DEFAULT_BLOCK_MISSING_HEADERS, true );
	}

	/**
	 * The options read only after a cheap test of their own stay out of
	 * `alloptions`; the application-password and missing-headers switches are read
	 * on the request path and are autoloaded (see the class docblock).
	 *
	 * @param array{mask_login_errors: bool, prevent_user_enumeration: bool, reserve_admin_username: bool, disable_application_passwords: bool, block_missing_headers: bool, check_passwords_on_update: bool, block_compromised_passwords: string, enforce_strong_passwords: string, check_compromised_on_login: string} $settings
	 */
	public static function save_settings( array $settings ): void {
		NetworkOptions::update( self::OPTION_MASK_LOGIN_ERRORS, $settings['mask_login_errors'] ? 1 : 0, false );
		NetworkOptions::update( self::OPTION_PREVENT_USER_ENUMERATION, $settings['prevent_user_enumeration'] ? 1 : 0, false );
		NetworkOptions::update( self::OPTION_RESERVE_ADMIN_USERNAME, $settings['reserve_admin_username'] ? 1 : 0, false );
		NetworkOptions::update( self::OPTION_DISABLE_APPLICATION_PASSWORDS, $settings['disable_application_passwords'] ? 1 : 0, true );
		NetworkOptions::update( self::OPTION_BLOCK_MISSING_HEADERS, $settings['block_missing_headers'] ? 1 : 0, true );
		NetworkOptions::update( self::OPTION_CHECK_PASSWORDS_ON_UPDATE, $settings['check_passwords_on_update'] ? 1 : 0, false );
		NetworkOptions::update(
			self::OPTION_BLOCK_COMPROMISED_PASSWORDS,
			in_array( $settings['block_compromised_passwords'], self::COMPROMISED_MODES, true ) ? $settings['block_compromised_passwords'] : self::DEFAULT_BLOCK_COMPROMISED_PASSWORDS,
			false
		);
		NetworkOptions::update(
			self::OPTION_ENFORCE_STRONG_PASSWORDS,
			in_array( $settings['enforce_strong_passwords'], self::STRONG_MODES, true ) ? $settings['enforce_strong_passwords'] : self::DEFAULT_ENFORCE_STRONG_PASSWORDS,
			false
		);
		NetworkOptions::update(
			self::OPTION_CHECK_COMPROMISED_ON_LOGIN,
			in_array( $settings['check_compromised_on_login'], self::COMPROMISED_MODES, true ) ? $settings['check_compromised_on_login'] : self::DEFAULT_CHECK_COMPROMISED_ON_LOGIN,
			false
		);
	}

	// ── Login errors ───────────────────────────────────────────────────────

	/**
	 * `authenticate` filter: answer an unknown username, an unknown email and a
	 * wrong password with one sentence. Done here rather than on the login screen's
	 * own error filter so every form that goes through `wp_authenticate()` —
	 * WooCommerce's, a theme's — gets it too.
	 *
	 * The real code is kept in the error's data ({@see self::ORIGINAL_CODE_DATA}):
	 * `wp_login_failed` receives this error, and the lockout's unknown-username rule
	 * has to see past the mask.
	 *
	 * @param \WP_User|\WP_Error|null $user
	 * @return \WP_User|\WP_Error|null
	 */
	public static function mask_login_error( $user ) {
		if ( ! $user instanceof \WP_Error ) {
			return $user;
		}

		$code = (string) $user->get_error_code();
		if ( ! in_array( $code, self::REVEALING_CODES, true ) || ! self::masking() ) {
			return $user;
		}

		return new \WP_Error(
			'incorrect_password',
			sprintf(
				/* translators: %s: password reset URL */
				__( '<strong>Error:</strong> Incorrect sign-in details. <a href="%s">Reset your password</a> if needed.', 'durabl' ),
				esc_url( wp_lostpassword_url() )
			),
			array(
				self::ORIGINAL_CODE_DATA    => $code,
				self::ORIGINAL_MESSAGE_DATA => $user->get_error_message(),
			)
		);
	}

	/**
	 * `authenticate` filter: spend on an unknown username or email the password hash
	 * a real account costs. Core answers `invalid_username`/`invalid_email` without
	 * hashing anything, so an unknown name came back ~40ms faster than a wrong
	 * password on the stand — the mask hid the text and the clock told the rest.
	 *
	 * `wp_hash_password()` rather than a check against a fixed hash: it runs the
	 * algorithm and cost the site hashes with today (bcrypt on 6.8+, phpass before,
	 * or whatever a pluggable replacement does), which is what `wp_check_password()`
	 * pays for an account hashed the same way. Only while masking is in force: with
	 * the message unmasked there is nothing left to hide. Keyed on the original code, so
	 * a refusal that replaced core's error and kept its code in the data (the reCAPTCHA
	 * check, {@see self::ORIGINAL_CODE_DATA}) is equalised too. The "passkeys only"
	 * refusal is in the same position — it answers before the password is hashed — so
	 * without this the mask would hide the message while the clock still named an
	 * existing passkey-only account.
	 *
	 * **Never for a locked-out IP**: {@see LoginLimiter::refuse_locked_user()} refuses a
	 * real account on `wp_authenticate_user`, *before* core checks its password, so
	 * there a known name costs no hash — adding one to the unknown name would turn the
	 * oracle around rather than close it (measured on the stand).
	 *
	 * @param \WP_User|\WP_Error|null $user
	 * @param mixed                   $username
	 * @param mixed                   $password
	 * @return \WP_User|\WP_Error|null
	 */
	public static function equalize_unknown_user( $user, $username = '', $password = '' ) {
		if (
			! $user instanceof \WP_Error
			|| ! in_array( self::original_code( $user ), self::UNHASHED_CODES, true )
			|| ! is_string( $password )
			|| '' === $password
			|| ! self::masking()
			|| LoginLimiter::request_locked_out( is_scalar( $username ) ? (string) $username : '' )
		) {
			return $user;
		}

		wp_hash_password( $password );

		return $user;
	}

	/**
	 * The code a login error really carried: the one behind the mask when
	 * {@see self::mask_login_error()} rewrote it, its own code otherwise.
	 */
	public static function original_code( \WP_Error $error ): string {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data[ self::ORIGINAL_CODE_DATA ] )
			? (string) $data[ self::ORIGINAL_CODE_DATA ]
			: (string) $error->get_error_code();
	}

	/**
	 * The message a login error really carried: the one behind the mask when
	 * {@see self::mask_login_error()} rewrote it, its own message otherwise. Never for a
	 * login form: only a caller that has already proved the account holder may use it.
	 */
	public static function original_message( \WP_Error $error ): string {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data[ self::ORIGINAL_MESSAGE_DATA ] )
			? (string) $data[ self::ORIGINAL_MESSAGE_DATA ]
			: $error->get_error_message();
	}

	/**
	 * The error as the refusing layer wrote it, with the mask taken off. For a caller
	 * that has already proved the account holder (the passkey route) and nobody else.
	 */
	public static function unmasked( \WP_Error $error ): \WP_Error {
		return new \WP_Error( self::original_code( $error ), self::original_message( $error ) );
	}

	/**
	 * `lostpassword_errors`: on the login screen's reset form, answer a name no
	 * account carries exactly like a real one — with core's "check your email"
	 * redirect — instead of "There is no account with that username or email
	 * address".
	 *
	 * @param mixed $errors    The `WP_Error` retrieve_password() will return.
	 * @param mixed $user_data The account the name resolved to, `false` for none.
	 * @return mixed
	 */
	public static function mask_unknown_reset( $errors, $user_data = false ) {
		if ( ! self::hides_unknown_reset( $errors, $user_data ) ) {
			return $errors;
		}

		// Core's own lostpassword redirect, reproduced as is (wp-login.php, `lostpassword`):
		// the form carries no nonce, and wp_safe_redirect() refuses a foreign host.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$target = empty( $_REQUEST['redirect_to'] ) || ! is_string( $_REQUEST['redirect_to'] ) ? 'wp-login.php?checkemail=confirm' : wp_sanitize_redirect( wp_unslash( $_REQUEST['redirect_to'] ) );
		wp_safe_redirect( (string) $target );
		exit;
	}

	/**
	 * `lostpassword_post`, last, on WordPress before 5.5: the same answer as
	 * {@see self::mask_unknown_reset()}, which has no filter to run on there.
	 *
	 * Below 5.5 `retrieve_password()` stops on any error present after this hook, and only
	 * then adds the one that names a login no account carries (`invalidcombo`) — so at the
	 * hook an unknown email already carries `invalid_email` and an unknown login carries
	 * nothing at all. The account core resolved is not passed before 5.4, and
	 * {@see ResetRequestAccount} resolves it the same way; with no account behind the name
	 * the request gets core's own confirmation redirect, exactly what a real account gets
	 * once its mail is sent. An empty field and the lockout's refusal keep their messages,
	 * as on 5.5+.
	 *
	 * @param mixed $errors    The `WP_Error` retrieve_password() stops on when it is non-empty.
	 * @param mixed $user_data The account the name resolved to (WP 5.4+).
	 */
	public static function mask_unknown_reset_before_errors( $errors, $user_data = false ): void {
		self::mask_unknown_reset( $errors, ResetRequestAccount::resolve( $user_data ) );
	}

	/**
	 * Whether this reset request is one {@see self::mask_unknown_reset()} answers
	 * with the confirmation: masking on, the login screen's own form, no account
	 * behind the name, and no error but core's own "no such account" — an empty
	 * field, and the lockout's refusal, keep their messages.
	 *
	 * @param mixed $errors
	 * @param mixed $user_data
	 */
	public static function hides_unknown_reset( $errors, $user_data ): bool {
		if ( (bool) $user_data || ! $errors instanceof \WP_Error ) {
			return false;
		}

		if ( array() !== array_diff( $errors->get_error_codes(), array( 'invalid_email' ) ) ) {
			return false;
		}

		return 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) && self::masking();
	}

	// ── Username discovery ─────────────────────────────────────────────────

	/**
	 * `request` filter: a front-end `?author=N` becomes a 404. That query is how a
	 * scanner walks user ids — core answers it by redirecting to
	 * `/author/<login-slug>/`. A 404 set through the query vars also keeps
	 * `redirect_canonical()` from revealing the slug.
	 *
	 * A REST request is left alone: `?author=` there filters posts by id (the
	 * editor's Query Loop, API clients) and reveals no slug, while replacing the
	 * query vars would drop `rest_route` and answer the call with an HTML 404.
	 * Only a non-empty `rest_route` is one: core serves `?rest_route=` as an
	 * ordinary page (`rest_api_loaded()` tests `empty()`), so that is a scan too.
	 * So is a site on plain permalinks: there `?author=N` *is* the author archive
	 * link (`get_author_posts_url()`), and with no rewrite rules the canonical
	 * redirect that reveals the slug never happens.
	 *
	 * @param mixed $query_vars
	 * @return mixed
	 */
	public static function block_author_scan( $query_vars ) {
		if ( ! is_array( $query_vars ) || ! isset( $query_vars['author'] ) || ! empty( $query_vars['rest_route'] ) || is_admin() ) {
			return $query_vars;
		}

		// Whether the visitor sent the author query itself, rather than a rewrite rule
		// producing it. Only presence is read: the value tested is the query var, the
		// one `WP_Query` decodes and uses.
		// phpcs:ignore WordPress.Security.NonceVerification
		$sent = isset( $_GET['author'] ) || isset( $_POST['author'] );

		if ( ! $sent || ! self::is_author_id( $query_vars['author'] ) || '' === (string) get_option( 'permalink_structure' ) || ! self::hiding_users() ) {
			return $query_vars;
		}

		return array( 'error' => '404' );
	}

	/**
	 * `rest_request_before_callbacks`: an anonymous (or low-privilege) caller may
	 * neither list the users nor read another user by id. Anyone who can edit
	 * other people's posts keeps both, which is what the block editor's author
	 * picker needs; `/users/me` is untouched.
	 *
	 * @param mixed                 $response
	 * @param mixed                 $handler
	 * @param \WP_REST_Request|null $request
	 * @return mixed
	 */
	public static function block_rest_users( $response, $handler = null, $request = null ) {
		unset( $handler );

		if ( ! $request instanceof \WP_REST_Request ) {
			return $response;
		}

		$route = $request->get_route();
		$list  = 1 === preg_match( self::USERS_ROUTE, $route );
		$one   = 1 === preg_match( self::USER_ROUTE, $route, $matches );

		if ( ( ! $list && ! $one ) || current_user_can( 'edit_others_posts' ) || ! self::hiding_users() ) {
			return $response;
		}

		if ( $one && get_current_user_id() === (int) $matches[1] ) {
			return $response;
		}

		return $list
			? new \WP_Error( 'rest_user_cannot_view', __( 'Sorry, you are not allowed to list users.', 'durabl' ), array( 'status' => rest_authorization_required_code() ) )
			: new \WP_Error( 'rest_user_invalid_id', __( 'Invalid user ID.', 'durabl' ), array( 'status' => 404 ) );
	}

	/**
	 * `oembed_response_data`: drop the author's display name and archive URL, the
	 * last of which carries the login slug.
	 *
	 * @param mixed $data
	 * @return mixed
	 */
	public static function strip_oembed_author( $data ) {
		if ( ! is_array( $data ) || ! self::hiding_users() ) {
			return $data;
		}

		unset( $data['author_name'], $data['author_url'] );

		return $data;
	}

	/**
	 * `wp_sitemaps_add_provider`: no users sitemap, which lists every author's
	 * archive URL — the login slugs, one per line.
	 *
	 * @param mixed $provider
	 * @param mixed $name
	 * @return mixed
	 */
	public static function drop_users_sitemap( $provider, $name = '' ) {
		return 'users' === $name && self::hiding_users() ? false : $provider;
	}

	// ── Reserved username ──────────────────────────────────────────────────

	/**
	 * `registration_errors`: refuse a self-registration on wp-login.php's own form
	 * that claims the reserved login. Core hands over the login after
	 * `sanitize_user()`; the message carries the prefix that screen's errors use.
	 *
	 * @param mixed $errors   The registration's `WP_Error`.
	 * @param mixed $username The login asked for.
	 * @return mixed
	 */
	public static function reserve_registration_username( $errors, $username = '' ) {
		return self::refuse_reserved(
			$errors,
			$username,
			__( '<strong>Error:</strong> This username is reserved. Please choose another one.', 'durabl' )
		);
	}

	/**
	 * `woocommerce_registration_errors`: the same refusal on the store's account and
	 * checkout forms, which render their notices without a prefix. The login is the
	 * one the customer typed, or the one already generated from the email address —
	 * which {@see self::rename_generated_username()} has moved off the reserved name.
	 *
	 * @param mixed $errors   The registration's `WP_Error`.
	 * @param mixed $username The login asked for.
	 * @return mixed
	 */
	public static function reserve_store_registration_username( $errors, $username = '' ) {
		return self::refuse_reserved( $errors, $username, self::reserved_message() );
	}

	/**
	 * `wpmu_validate_user_signup`: the same refusal on a network's sign-up form,
	 * filed under the `user_name` field the form shows its errors beside. A name
	 * core already refused there is left with core's message alone — a network's
	 * default `illegal_names` lists `admin` too.
	 *
	 * @param mixed $result `{user_name, orig_username, user_email, errors}`.
	 * @return mixed
	 */
	public static function reserve_signup_username( $result ) {
		if (
			! is_array( $result )
			|| ! isset( $result['user_name'], $result['errors'] )
			|| ! $result['errors'] instanceof \WP_Error
			|| array() !== $result['errors']->get_error_messages( 'user_name' )
			|| ! self::reserves( $result['user_name'] )
		) {
			return $result;
		}

		$result['errors']->add( 'user_name', self::reserved_message() );

		return $result;
	}

	/**
	 * `woocommerce_new_customer_username`: a login the store generated from an
	 * email address (`admin@example.com` → `admin`) is renamed rather than refused —
	 * the customer never chose it and could not correct it. The rename appends a
	 * four-digit suffix, the shape the store itself uses for a taken name, and
	 * retries a few times for one no account carries; the store's own existence
	 * check still refuses the rare collision that leaves.
	 *
	 * @param mixed $username The generated login.
	 * @return mixed
	 */
	public static function rename_generated_username( $username ) {
		if ( ! self::reserves( $username ) ) {
			return $username;
		}

		$candidate = self::RESERVED_USERNAME;
		for ( $attempt = 0; $attempt < self::RENAME_ATTEMPTS; $attempt++ ) {
			$candidate = self::RESERVED_USERNAME . '-' . sprintf( '%04d', wp_rand( 0, 9999 ) );
			if ( ! (bool) username_exists( $candidate ) ) {
				break;
			}
		}

		return $candidate;
	}

	/**
	 * Whether this login is the reserved one and the reservation applies: the name
	 * first (free, and false for every other registration), then the option and the
	 * master switch, then the request — someone who may create users, or WP-CLI, is
	 * an administrator adding an account, which this never refuses — and only then
	 * the one query asking whether an `admin` account exists: once one does, core
	 * refuses the duplicate itself and there is nothing left to reserve.
	 *
	 * @param mixed $username
	 */
	private static function reserves( $username ): bool {
		if ( ! is_string( $username ) || self::RESERVED_USERNAME !== mb_strtolower( sanitize_user( $username ) ) ) {
			return false;
		}

		if ( ! self::reserving_admin_username() || ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'create_users' ) ) {
			return false;
		}

		return ! (bool) username_exists( self::RESERVED_USERNAME );
	}

	/**
	 * Add the refusal to a registration's errors when it claims the reserved login.
	 *
	 * @param mixed $errors
	 * @param mixed $username
	 * @return mixed
	 */
	private static function refuse_reserved( $errors, $username, string $message ) {
		if ( $errors instanceof \WP_Error && self::reserves( $username ) ) {
			$errors->add( self::RESERVED_USERNAME_CODE, $message );
		}

		return $errors;
	}

	private static function reserved_message(): string {
		return __( 'This username is reserved. Please choose another one.', 'durabl' );
	}

	// ── Application passwords ──────────────────────────────────────────────

	/**
	 * `wp_is_application_passwords_available`: off when the operator switched them
	 * off. Core asks this before every Basic-auth REST sign-in and before every
	 * XML-RPC one that carries an application password, so both stop working, and
	 * the profile screen stops offering to create one.
	 *
	 * @param mixed $available
	 */
	public static function application_passwords_available( $available ): bool {
		return (bool) $available && ! self::blocking_application_passwords();
	}

	/**
	 * A user id as a scanner sends it — `1`, `-1`, `1,2`, an array — rather than
	 * an `author_name` slug: anything with digits left once everything else is
	 * stripped.
	 *
	 * @param mixed $value
	 */
	private static function is_author_id( $value ): bool {
		if ( is_array( $value ) ) {
			return true;
		}

		return is_scalar( $value ) && '' !== preg_replace( '/\D/', '', (string) $value );
	}
}
