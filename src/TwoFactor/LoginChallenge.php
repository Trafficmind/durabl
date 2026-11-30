<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;
use Durabl\Plugin\LoginSecurity\MethodRequirement;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\PasskeySession;
use Durabl\Plugin\LoginSecurity\PasswordAuthGate;
use Durabl\Plugin\LoginSecurity\CustomerSurface;
use Durabl\Plugin\LoginSecurity\SignInContext;
use Durabl\Plugin\LoginSecurity\XmlrpcPolicy;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopScreen;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopSessionFlows;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopSignInProof;
use Durabl\Plugin\Repository\PasskeyRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Enforces the second factor at sign-in, through two gates.
 *
 * - `authenticate` (priority 100, after core's handlers): on `wp-login.php`'s login
 *   action a correct password is answered with a code form and a one-time token instead
 *   of a cookie; the form posts to `?action=durabl_2fa`, where the code is checked
 *   and only then the cookie set and `wp_login` fired. For an email factor the form mails
 *   a sign-in code, and its "Resend code" button another, both behind the token. Over
 *   `admin-ajax.php` the password check is answered as is (some login screens check
 *   the password there before submitting the form). Anywhere else a 2FA account is
 *   refused.
 * - `attach_session_information` (inside the `final` `WP_Session_Tokens::create()`): a
 *   new session for a 2FA account is refused unless the code step creates it — or
 *   WooCommerce's login handler, for a shop login whose second factor was proven — whatever
 *   creates it. Re-issuing an existing session, as a password change does, creates none
 *   from WordPress 6.8; before it the new session continues a live one the request carries
 *   and is let through. A password change with no session to re-issue (WP-CLI, an application password)
 *   completes, and the session it creates is destroyed unsent. Inside an `admin-ajax.php`
 *   sign-in (a theme's login popup) the refusal is a JSON error rather than a page.
 *
 * **Two screens, one state machine.** Everything above — token, attempts, resend,
 * remembered device, completion — is decided here; what the person sees goes through a
 * {@see ChallengeScreen}. `wp-login.php` gets {@see LoginScreen}.
 *
 * **The shop's login form asks for the code inside itself.** While the WooCommerce
 * integration applies, the form's script first sends its fields to the sign-in pre-check
 * ({@see self::shop_precheck()}): the whole `authenticate` chain runs, no session is
 * created, and the answer says whether the form may be submitted, needs a code (checked
 * there, against the same budget), or leaves for enrolment. A checked code — and a passed
 * reCAPTCHA check — come back as a single-use {@see ShopSignInProof}, and the form's own
 * submit carries it: WooCommerce's login handler then signs the account in itself, and
 * {@see self::gate_session()} lets exactly that session through. A shop login without a
 * proof (no JavaScript) is refused for a 2FA account, with a link to `wp-login.php`.
 *
 * Enrolment does not fit inside a login form, so an account owing a factor is held in the
 * shop's {@see EnrollmentScreen} instead: the held state carries `origin => shop` and
 * WooCommerce's own return URL, the browser is handed to My Account with the token in an
 * HttpOnly cookie, the steps are drawn there and posted back to it
 * ({@see self::handle_shop()}, `wp_loaded` 10, before WooCommerce's handlers at 20). A token
 * is accepted only by the screen of its own origin, so one minted on `wp-login.php` cannot be
 * replayed into the shop or the other way round. Where My Account cannot draw the steps
 * ({@see ShopScreen::in_shop()}) the enrolment is handed to `wp-login.php` instead, as that
 * page's own state with the shop's return URL ({@see self::start_shop_enrolment()}), and
 * shown there by a GET ({@see self::present_login_handoff()}).
 *
 * Inside WooCommerce's own session-creating flows (a password reset on My Account,
 * account creation at registration or checkout — {@see ShopSessionFlows}) a session the
 * second gate refuses is withheld instead: destroyed unsent like the password-change
 * case, with a shop notice saying to sign in, so the reset or the order completes.
 *
 * Both gates stand down together while the installation offers no 2FA
 * ({@see TwoFactorPolicy::two_factor_enabled()}) — the session gate above all, since it
 * refuses a session for every account holding a factor, armed or not.
 *
 * **Both also yield to a verified passkey sign-in**, the way Wordfence's gate yields to
 * its passkey marker: an assertion with user verification already proves possession and
 * a PIN or biometric, so the code step would be a factor for nothing. The marker is
 * {@see PasskeySession}'s, held only between a verified assertion and the end of its own
 * run, and never read from the request. It replaces the code step only — an account with
 * no factor that its role requires is still held by the enrolment requirement, which a
 * passkey satisfies only where the role requires passkeys and, where it requires
 * two-factor authentication as well, only while the account's password sign-in is off
 * ({@see MethodRequirement}) — and every other veto on the `authenticate` chain still
 * answers.
 *
 * Not covered: an `admin-ajax.php` handler that turns `wp_authenticate()` into a
 * credential other than a WordPress session.
 *
 * Application passwords pass, but only for the exact user and password core accepted
 * in this request ({@see SignInContext}): one XML-RPC `system.multicall` runs several
 * sign-ins.
 */
class LoginChallenge {

	public const ACTION = 'durabl_2fa';

	/** The enrolment step a required-but-unmet account is held on. */
	public const ACTION_SETUP = 'durabl_2fa_setup';

	/** Where a held sign-in started, stored in its state as `origin`. */
	public const ORIGIN_LOGIN = 'login';
	public const ORIGIN_SHOP  = 'shop';

	/**
	 * The code of every refusal that asks for a second factor, or for its enrolment, from
	 * an account whose credential the `authenticate` chain has already accepted: the
	 * {@see self::intercept()} gates only answer a `WP_User`, never a guess. `wp_login_failed`
	 * carries it all the same, which is why
	 * {@see \Durabl\Plugin\Waf\LoginLimit\LoginLimiter::record_failure()} does not
	 * count it as a failed attempt.
	 */
	public const ERROR_REQUIRED = 'durabl_2fa_required';

	/** The shop pre-check's answers ({@see self::shop_precheck()}), as `result`. */
	public const PRECHECK_LOGIN      = 'login';
	public const PRECHECK_TWO_FACTOR = 'two_factor';
	public const PRECHECK_ENROLL     = 'enroll';

	private const FIELD_TOKEN  = ChallengeScreen::FIELD_TOKEN;
	private const FIELD_CODE   = ChallengeScreen::FIELD_CODE;
	private const FIELD_RESEND = ChallengeScreen::FIELD_RESEND;
	private const FIELD_METHOD = ChallengeScreen::FIELD_METHOD;
	private const FIELD_DONE   = ChallengeScreen::FIELD_DONE;
	private const FIELD_TRUST  = ChallengeScreen::FIELD_TRUST;

	/** Enrolment steps, in order. */
	private const STEP_CHOOSE = 'choose';
	private const STEP_VERIFY = 'verify';
	private const STEP_CODES  = 'codes';

	private const TRANSIENT_PREFIX = DURABL_PREFIX . '2fa_login_';

	/**
	 * Seconds a code-step token stays valid.
	 */
	private const TOKEN_TTL = 600;

	/**
	 * Wrong codes per token before the password must be entered again. The bound on
	 * guessing is the per-user budget in {@see TwoFactorService}.
	 */
	private const TOKEN_ATTEMPTS = 3;

	/**
	 * The user {@see self::complete_sign_in()} is creating a session for, 0 otherwise.
	 *
	 * @var int
	 */
	private static $signing_in = 0;

	/**
	 * The user a shop login submission carrying a valid second-factor proof was admitted
	 * for ({@see self::admit_shop_login()}): WooCommerce creates that session, and the gate
	 * lets exactly one through. 0 otherwise.
	 *
	 * @var int
	 */
	private static $shop_pass = 0;

	/**
	 * What {@see self::intercept()} decided for the account inside the shop's pre-check,
	 * read back by {@see self::shop_precheck()}: `result`, and the enrolment `url`.
	 *
	 * @var array<string, string>|null
	 */
	private static $precheck;

	/**
	 * Set by {@see self::discard_session_before_send()} on WordPress before 6.2 between
	 * `set_auth_cookie` and the `send_auth_cookies` filter of the same
	 * `wp_set_auth_cookie()` call, which {@see self::withhold_discarded_cookies()} spends.
	 *
	 * @var bool
	 */
	private static $withhold_cookies = false;

	/**
	 * Users whose session, just created by a password change or a WooCommerce flow
	 * ({@see self::withhold_shop_session()}), is dropped before its cookie is sent:
	 * user id → true.
	 *
	 * @var array<int, bool>
	 */
	private static $discard = array();

	/** @var TwoFactorService */
	private $service;

	/** @var PasskeyRepository */
	private $passkeys;

	/** @var LoginScreen */
	private $login;

	/** @var ShopScreen */
	private $shop;

	/** Whether {@see self::handle_shop()} answered this request, so the display path stands down.
	 *
	 * @var bool */
	private $shop_handled = false;

	public function __construct( TwoFactorService $service, PasskeyRepository $passkeys, LoginScreen $login, ShopScreen $shop ) {
		$this->service  = $service;
		$this->passkeys = $passkeys;
		$this->login    = $login;
		$this->shop     = $shop;
	}

	/**
	 * Whether the session being created for `$user_id` is one this class lets through
	 * after a second factor: the code step, or a shop login carrying its proof.
	 */
	public static function is_opening_session( int $user_id ): bool {
		return $user_id > 0 && ( self::$signing_in === $user_id || self::$shop_pass === $user_id );
	}

	public function register(): void {
		add_filter( 'authenticate', array( $this, 'intercept' ), 100, 3 );
		add_action( 'login_form_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'login_form_' . self::ACTION_SETUP, array( $this, 'handle_setup' ) );
		add_filter( 'attach_session_information', array( $this, 'gate_session' ), PHP_INT_MAX, 2 );
		if ( WpVersion::at_least( '6.2' ) ) {
			add_filter( 'send_auth_cookies', array( $this, 'discard_session' ), PHP_INT_MAX, 6 );
		} else {
			// WordPress < 6.2 passes `send_auth_cookies` one argument, so the filter cannot
			// tell whose cookie it is. `set_auth_cookie` fires just before it inside the same
			// `wp_set_auth_cookie()` call with the user and the token (the token since 4.9,
			// read back out of the cookie before it): the session is destroyed there and the
			// filter right after it refuses the send. Before 4.7.4 that filter does not exist,
			// so the cookie still goes out, carrying a session that no longer validates.
			add_action( 'set_auth_cookie', array( $this, 'discard_session_before_send' ), PHP_INT_MAX, 6 );
			add_filter( 'send_auth_cookies', array( $this, 'withhold_discarded_cookies' ), PHP_INT_MAX, 1 );
		}

		// The shop's enrolment, only where the integration applies: its POST before
		// WooCommerce's own form handlers (`wp_loaded` 20), its display before output.
		if ( ShopScreen::applies() ) {
			add_action( 'wp_loaded', array( $this, 'handle_shop' ), 10, 0 );
			add_action( 'template_redirect', array( $this, 'present_shop' ), 10, 0 );
			$this->shop->register();
		}
	}

	/**
	 * The password gate (see the class doc).
	 *
	 * @param \WP_User|\WP_Error|null $user
	 * @param string                  $username
	 * @param string                  $password
	 * @return \WP_User|\WP_Error|null
	 */
	public function intercept( $user, $username = '', $password = '' ) {
		if ( ! $user instanceof \WP_User ) {
			return $user;
		}

		// A trusted address skips both gates, over every transport — the form, XML-RPC
		// and REST alike — the way the list's label promises. `gate_session()` lets the
		// session through on the same answer; one without the other is a lockout.
		if ( GeneralPolicy::request_trusted() ) {
			return $user;
		}

		// Ahead of both gates rather than only the code step: an application password is
		// a credential the account created for one integration and can revoke on its own,
		// and it is already let past a *configured* second factor. Refusing it only for an
		// account that has not configured one yet would be stricter on the people who have
		// not complied than on the people who have.
		if ( SignInContext::is_application_password_sign_in( $user, $password ) ) {
			return $user;
		}

		if ( ! $this->service->is_enabled( $user->ID ) ) {
			return $this->require_enrollment( $user, $password );
		}

		if ( ! TwoFactorPolicy::two_factor_enabled() ) {
			return $user;
		}

		// A verified passkey stands in for the code (see the class doc). Ahead of the API
		// refusal below, which this run would otherwise meet: the ceremony's last step is
		// a REST request.
		if ( PasskeySession::is_verified_run( $user, $password ) ) {
			return $user;
		}

		// The shop's pre-check holds nothing: it answers what the form's own submit will
		// meet, and a remembered browser will be let through there as it is here.
		if ( SignInContext::is_shop_precheck() ) {
			self::$precheck = array( 'result' => RememberedDevice::remembers( $user ) ? self::PRECHECK_LOGIN : self::PRECHECK_TWO_FACTOR );

			return $user;
		}

		// XML-RPC is the one API context with a policy of its own: it carries no way to
		// ask for a code, so a second factor there can only ever be a refusal, and the
		// switch is the documented escape hatch for the WordPress app and Jetpack. Off,
		// the password alone is accepted — a session is never created on this path
		// (`wp_xmlrpc_server` sets no cookie), so `gate_session()` has nothing to let by.
		if ( SignInContext::is_xmlrpc_request() ) {
			return XmlrpcPolicy::second_factor_required() ? self::required_error() : $user;
		}

		if ( SignInContext::is_api_request() ) {
			return self::required_error();
		}

		if ( self::shop_login_submission() ) {
			return $this->admit_shop_login( $user );
		}

		if ( ! self::is_login_submission() ) {
			// A session the check leads to is refused by gate_session().
			return wp_doing_ajax() ? $user : self::required_error();
		}

		$state = self::sign_in_state( $user, false ) + array(
			'attempts' => 0,
			'expires'  => time() + self::TOKEN_TTL,
		);

		// A browser that proved a code within the remembered window skips the step
		// entirely. The cookie carries the account, the password and the factor inside
		// its signature, so one that any of those has outlived verifies as nothing.
		if ( RememberedDevice::remembers( $user ) ) {
			$this->finish_sign_in( $user, $state );
			exit;
		}

		$token = bin2hex( random_bytes( 32 ) );

		set_site_transient( self::transient_key( $token ), $state, self::TOKEN_TTL );

		$notice = $this->opening_notice( $user );

		$this->login->code_form( $token, $this->uses_email( $user ), (bool) $state['interim'], $notice );
		exit;
	}

	/**
	 * What the code step says when it is first shown: the wrong codes since the last
	 * sign-in, and — for an email factor — that a code was just sent, or why it was not.
	 */
	private function opening_notice( \WP_User $user ): ?\WP_Error {
		$notice = $this->failures_notice( $user );
		if ( $this->uses_email( $user ) ) {
			$sent = $this->send_code( $user );
			if ( null === $notice ) {
				$notice = $sent;
			} else {
				$notice->add( (string) $sent->get_error_code(), $sent->get_error_message(), $sent->get_error_data() );
			}
		}

		return $notice;
	}

	private function uses_email( \WP_User $user ): bool {
		return TwoFactorService::METHOD_EMAIL === $this->service->active_method( $user->ID );
	}

	/**
	 * The shop's sign-in pre-check: the login form's fields, checked before the form is
	 * submitted. `wp_authenticate()` runs the whole chain — the login limiter counts a
	 * failure, error masking applies, reCAPTCHA verifies — inside {@see SignInContext::run_shop_precheck()},
	 * and nothing creates a session or fires `wp_login`.
	 *
	 * Answers, as `result`:
	 * - `login`: submit the form, with `proof` ({@see ShopSignInProof}) when it has to carry
	 *   what this request proved — a code, a reCAPTCHA check.
	 * - `two_factor`: ask for a code (`method`, `remember` = whether "remember this device"
	 *   is offered, `notices`, and the `proof` of a reCAPTCHA pass that the following
	 *   pre-checks present instead of a new token). An email factor is sent a sign-in code by
	 *   every pre-check without one and by `$resend`, at most once per
	 *   {@see EmailCode::RESEND_AFTER}. With `$code`, the code is checked through
	 *   {@see TwoFactorService::verify_active()}, whose budget and lockout apply as on
	 *   `wp-login.php`; a wrong one is the error.
	 * - `enroll`: the account owes a factor and is past its grace; `url` is where its
	 *   enrolment runs, its hand-off cookie set on this response.
	 *
	 * @param array<string, mixed>|null $credentials WooCommerce-filtered credentials, including cookie policy.
	 * @return array<string, mixed>|\WP_Error The chain's refusal (masked as the form would
	 *                                        print it), or a wrong code's.
	 */
	public function shop_precheck( string $username, string $password, string $code, bool $resend, ?array $credentials = null ) {
		return SignInContext::run_shop_precheck(
			function () use ( $username, $password, $code, $resend, $credentials ) {
				self::$precheck = null;
				if ( null !== $credentials ) {
					$credentials['remember'] = ! empty( $credentials['remember'] );
				}

				// What `wp_signon()` fires before authenticating: some limiters count here.
				do_action_ref_array( 'wp_authenticate', array( &$username, &$password ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook.
				if ( null !== $credentials ) {
					$credentials['user_login']    = $username;
					$credentials['user_password'] = $password;
					SignInContext::set_shop_session_policy(
						$credentials['remember'],
						(bool) apply_filters( 'secure_signon_cookie', is_ssl(), $credentials ) // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.
					);
				}

				$user    = wp_authenticate( $username, $password );
				$outcome = self::precheck_outcome() ?? array( 'result' => self::PRECHECK_LOGIN );

				self::$precheck = null;

				if ( ! $user instanceof \WP_User ) {
					return $user instanceof \WP_Error ? $user : new \WP_Error( 'authentication_failed', __( '<strong>Error:</strong> Invalid username, email address or password', 'durabl' ) );
				}

				if ( self::PRECHECK_ENROLL === $outcome['result'] ) {
					return $outcome;
				}

				if ( self::PRECHECK_TWO_FACTOR === $outcome['result'] ) {
					return $this->precheck_second_factor( $user, $code, $resend );
				}

				return self::precheck_admitted( $user, false );
			}
		);
	}

	/**
	 * What {@see self::intercept()} stored while `wp_authenticate()` ran, or null when
	 * it stored nothing. A method call rather than a property read, so the value is
	 * read again after the `authenticate` chain instead of assumed unchanged.
	 *
	 * @return array<string, string>|null
	 */
	private static function precheck_outcome(): ?array {
		return self::$precheck;
	}

	/**
	 * The pre-check's second-factor half: ask for the code, or check it.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private function precheck_second_factor( \WP_User $user, string $code, bool $resend ) {
		if ( '' === $code ) {
			if ( $resend ) {
				$notice = $this->uses_email( $user ) ? $this->send_code( $user ) : null;
			} else {
				$notice = $this->opening_notice( $user );
			}

			$answer = array(
				'result'   => self::PRECHECK_TWO_FACTOR,
				'method'   => (string) $this->service->active_method( $user->ID ),
				'remember' => TwoFactorPolicy::remember_device(),
				'notices'  => self::notice_list( $notice ),
			);

			// The pass Google gave this pre-check, for the pre-checks of the code to present.
			if ( ShopSignInProof::recaptcha_fresh( $user->ID ) ) {
				$answer['proof'] = ShopSignInProof::mint( $user->ID, false, true, ShopSignInProof::CODE_STEP_TTL );
			}

			return $answer;
		}

		$result = $this->service->verify_active( $user->ID, $code, EmailCode::PURPOSE_SIGN_IN );

		if ( true !== $result ) {
			do_action( 'wp_login_failed', $user->user_login, $result ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook.

			return $result;
		}

		return self::precheck_admitted( $user, true );
	}

	/**
	 * The pre-check's `login` answer, with the proof of what this request established.
	 *
	 * @param bool $factor Whether a second-factor code was accepted.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function precheck_admitted( \WP_User $user, bool $factor ) {
		$recaptcha = ShopSignInProof::recaptcha_noted( $user->ID );
		$answer    = array( 'result' => self::PRECHECK_LOGIN );

		if ( $factor || $recaptcha ) {
			$proof = ShopSignInProof::finalize( $user->ID, $factor );

			if ( null === $proof ) {
				return new \WP_Error( 'shop_proof_expired', __( 'The sign-in verification expired. Please sign in again.', 'durabl' ) );
			}

			$answer['proof'] = $proof;
		}

		return $answer;
	}

	/**
	 * `$notice`'s messages as `{ type: info|error, message }`: one whose data is `message`
	 * is informational, as on the code step.
	 *
	 * @return array<int, array{type: string, message: string}>
	 */
	private static function notice_list( ?\WP_Error $notice ): array {
		$list = array();

		if ( null === $notice ) {
			return $list;
		}

		foreach ( $notice->get_error_codes() as $code ) {
			$type = 'message' === $notice->get_error_data( $code ) ? 'info' : 'error';

			foreach ( $notice->get_error_messages( $code ) as $message ) {
				$list[] = array(
					'type'    => $type,
					'message' => (string) $message,
				);
			}
		}

		return $list;
	}

	/**
	 * A shop login submission by a 2FA account: WooCommerce signs it in itself once the
	 * second factor is settled — a remembered browser, or the pre-check's proof of a code
	 * (spent here). The "remember this device" box counts only behind such a proof. Without
	 * either the form was posted around its script, and the account is sent to `wp-login.php`.
	 *
	 * @return \WP_User|\WP_Error
	 */
	private function admit_shop_login( \WP_User $user ) {
		if ( RememberedDevice::remembers( $user ) ) {
			self::$shop_pass = $user->ID;

			return $user;
		}

		$proof = ShopSignInProof::redeem( $user );

		if ( null === $proof || ! $proof['factor'] ) {
			return self::shop_form_error( $user );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce's login nonce was verified (SignInContext).
		if ( ! empty( $_POST[ self::FIELD_TRUST ] ) ) {
			// wp_signon()'s secure-cookie decision (`use_ssl`, `secure_signon_cookie`).
			$this->remember_device( $user, ! empty( $GLOBALS['auth_secure_cookie'] ) );
		}

		self::$shop_pass = $user->ID;

		return $user;
	}

	/**
	 * Remember this browser for `$user`: {@see RememberedDevice::remember()}, behind a seam
	 * because `setcookie()` is an internal function no test can stand in for.
	 */
	protected function remember_device( \WP_User $user, bool $secure ): void {
		RememberedDevice::remember( $user, $secure );
	}

	/** The refusal of a shop login that reached the server without the code its script asks for. */
	private static function shop_form_error( \WP_User $user ): \WP_Error {
		return new \WP_Error(
			self::ERROR_REQUIRED,
			sprintf(
				/* translators: %s: URL of the WordPress login page. */
				__( 'This account uses two-factor authentication, and this form needs JavaScript to ask for the code. Turn JavaScript on and try again, or <a href="%s">sign in on the login page</a>.', 'durabl' ),
				esc_url( wp_login_url( ShopScreen::return_url( $user ) ) )
			)
		);
	}

	/**
	 * The requirement gate: an account whose role demands a second factor, holds none,
	 * and is out of grace does not get a session until it sets one up.
	 *
	 * **Only on the login screen.** `authenticate` fires for XML-RPC, application
	 * passwords and every `determine_current_user` pass, and none of those can show
	 * anyone a setup form — enforcing there would refuse a sign-in with no way to comply,
	 * and stamping there would spend the grace of someone who was never told. The clock
	 * therefore starts the first time the person is actually standing at the login form
	 * — or when {@see self::gate_session()} sees a session being created for the account.
	 *
	 * **A verified passkey run** is answered here rather than by {@see self::gate_session()}:
	 * its refusal is what the passkey sign-in route shows, so it carries the advice of
	 * {@see self::owed_enrollment_error()}, and the clock starts as it would for the session.
	 *
	 * @param mixed $password What the chain received as the password.
	 * @return \WP_User|\WP_Error
	 */
	private function require_enrollment( \WP_User $user, $password = '' ) {
		if ( PasskeySession::is_verified_run( $user, $password ) ) {
			return $this->owes_enrollment( $user->ID, true ) ? $this->owed_enrollment_error( $user->ID ) : $user;
		}

		$precheck = SignInContext::is_shop_precheck();
		$shop     = $precheck || self::shop_login_submission();

		if ( ! $shop && ! self::is_login_submission() ) {
			// Nowhere to show a form, so nothing is stamped here — but an account whose
			// clock has already run out is refused rather than waved through. Letting it
			// past would invert the whole feature: the accounts that complied are refused
			// over XML-RPC by `xmlrpc_requires_2fa` while the ones still owing a factor
			// authenticate with the password alone, which is the shape of a bypass rather
			// than of a grace period.
			return $this->owes_enrollment( $user->ID ) ? self::required_error() : $user;
		}

		$requirement = MethodRequirement::for_user(
			$user,
			function () use ( $user ): bool {
				return $this->passkeys->count_for_user( $user->ID ) > 0;
			},
			false
		);

		// Starts the clock on first sight, and clears it once nothing is owed — so a
		// requirement added later is not instantly overdue.
		$requirement->stamp( $user );

		if ( GeneralPolicy::request_trusted() || ! $requirement->enforceable() ) {
			return $user;
		}

		$state = self::sign_in_state( $user, $shop ) + array(
			'step'     => self::STEP_CHOOSE,
			'method'   => '',
			'codes'    => array(),
			'attempts' => 0,
			'expires'  => time() + self::TOKEN_TTL,
		);

		$token = bin2hex( random_bytes( 32 ) );

		if ( $shop ) {
			$url = $this->start_shop_enrolment( $token, $state );

			// The pre-check answers with the URL and creates nothing; the form posted without
			// its script is redirected.
			if ( $precheck ) {
				self::$precheck = array(
					'result' => self::PRECHECK_ENROLL,
					'url'    => $url,
				);

				return $user;
			}

			wp_safe_redirect( $url );
			exit;
		}

		set_site_transient( self::transient_key( $token ), $state, self::TOKEN_TTL );

		$this->login->choose( $token, (bool) $state['interim'], null );
		exit;
	}

	/**
	 * Holds a shop sign-in for enrolment and answers where its steps run: on My Account where
	 * the page can draw them ({@see ShopScreen::in_shop()}), otherwise on `wp-login.php` — the
	 * state then becomes the login page's own (`origin => login`, `handoff`), keeping
	 * WooCommerce's return URL, so the same POST handlers finish it and
	 * {@see self::complete_sign_in()} brings the customer back to the shop. The hand-off
	 * cookie is set on this response.
	 *
	 * @param array<string, mixed> $state
	 */
	private function start_shop_enrolment( string $token, array $state ): string {
		if ( ShopScreen::in_shop() ) {
			set_site_transient( self::transient_key( $token ), $state, self::TOKEN_TTL );

			return $this->shop->hand_off( $token, self::TOKEN_TTL );
		}

		$state['origin']  = self::ORIGIN_LOGIN;
		$state['handoff'] = true;
		set_site_transient( self::transient_key( $token ), $state, self::TOKEN_TTL );

		return $this->shop->hand_off_to_login( $token, self::TOKEN_TTL );
	}

	/**
	 * The enrolment step's own POST handler: choose a method, prove it, keep the codes.
	 *
	 * The token is the request's proof, exactly as it is for the code step — there is no
	 * session yet to carry a nonce. Every step re-reads it, so a stale tab cannot jump
	 * ahead, and the last one is what finally calls {@see self::complete_sign_in()}.
	 */
	public function handle_setup(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the single-use token is the request's proof.
		$method_field = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'post' !== $method_field ) {
			if ( $this->present_login_handoff() ) {
				exit;
			}
			wp_safe_redirect( wp_login_url() );
			exit;
		}

		$token  = isset( $_POST[ self::FIELD_TOKEN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_TOKEN ] ) ) : '';
		$choice = isset( $_POST[ self::FIELD_METHOD ] ) ? sanitize_key( wp_unslash( $_POST[ self::FIELD_METHOD ] ) ) : '';
		$code   = isset( $_POST[ self::FIELD_CODE ] ) ? (string) substr( sanitize_text_field( wp_unslash( $_POST[ self::FIELD_CODE ] ) ), 0, 32 ) : '';
		$resend = ! empty( $_POST[ self::FIELD_RESEND ] );
		$done   = ! empty( $_POST[ self::FIELD_DONE ] );
		// phpcs:enable

		$this->process_setup( $this->login, self::ORIGIN_LOGIN, $token, $choice, $code, $resend, $done );
		exit;
	}

	/**
	 * One enrolment POST, on either screen.
	 *
	 * @param string $origin The origin the state must carry: a token is honoured only by
	 *                       the screen it was minted for.
	 * @return bool Whether the sign-in was completed (the caller ends the request).
	 */
	private function process_setup( EnrollmentScreen $screen, string $origin, string $token, string $choice, string $code, bool $resend, bool $done ): bool {
		$state = self::held_state( $token );
		$user  = is_array( $state ) ? get_userdata( (int) ( $state['user_id'] ?? 0 ) ) : false;

		if ( ! $user instanceof \WP_User || (int) ( $state['expires'] ?? 0 ) < time() || self::origin_of( $state ) !== $origin ) {
			if ( '' !== $token ) {
				delete_site_transient( self::transient_key( $token ) );
			}
			$screen->expired( new \WP_Error( 'durabl_2fa_expired', __( 'Your setup session has expired. Sign in again.', 'durabl' ) ) );

			return false;
		}

		switch ( (string) ( $state['step'] ?? self::STEP_CHOOSE ) ) {
			case self::STEP_VERIFY:
				$this->setup_verify( $screen, $token, $state, $user, $code, $resend );
				return false;
			case self::STEP_CODES:
				return $this->setup_finish( $screen, $token, $state, $user, $done );
			default:
				$this->setup_choose( $screen, $token, $state, $user, $choice );
				return false;
		}
	}

	/**
	 * Step one: start a setup for the chosen method.
	 *
	 * The role policy is deliberately **not** enforced here — see
	 * {@see TwoFactorService::begin_setup()}. The account is being held at the door; a
	 * policy that closes the only method this page can enrol would leave it with no way
	 * through.
	 *
	 * @param array<string, mixed> $state
	 */
	private function setup_choose( EnrollmentScreen $screen, string $token, array $state, \WP_User $user, string $choice ): void {
		$method = TwoFactorService::METHOD_EMAIL === $choice
			? TwoFactorService::METHOD_EMAIL
			: TwoFactorService::METHOD_TOTP;

		$setup = $this->service->begin_setup( $user, $method, '', '', false );

		if ( is_wp_error( $setup ) ) {
			$screen->choose( $token, (bool) ( $state['interim'] ?? false ), $setup );

			return;
		}

		$state['step']   = self::STEP_VERIFY;
		$state['method'] = $method;
		set_site_transient( self::transient_key( $token ), $state, self::TOKEN_TTL );

		$screen->verify(
			$token,
			$method,
			(string) ( $setup['secret'] ?? '' ),
			(string) ( $setup['otpauth_uri'] ?? '' ),
			(bool) ( $state['interim'] ?? false ),
			null
		);
	}

	/**
	 * Step two: prove the pending factor, or send another emailed code.
	 *
	 * A wrong code re-renders the same step **without** the secret: it was shown once
	 * and the authenticator already holds it, while reprinting it on every mistake turns
	 * a shoulder-surfed screen into a copy of the key.
	 *
	 * @param array<string, mixed> $state
	 */
	private function setup_verify( EnrollmentScreen $screen, string $token, array $state, \WP_User $user, string $code, bool $resend ): void {
		$method  = (string) ( $state['method'] ?? TwoFactorService::METHOD_TOTP );
		$interim = (bool) ( $state['interim'] ?? false );

		if ( $resend && TwoFactorService::METHOD_EMAIL === $method ) {
			$sent = $this->service->send_email_code( $user, EmailCode::PURPOSE_SETUP );
			$screen->verify(
				$token,
				$method,
				'',
				'',
				$interim,
				is_wp_error( $sent ) ? $sent : new \WP_Error(
					'durabl_2fa_sent',
					__( 'Another code is on its way', 'durabl' ),
					'message'
				)
			);

			return;
		}

		$activated = $this->service->activate( $user, $code );

		if ( is_wp_error( $activated ) ) {
			$state['attempts'] = (int) ( $state['attempts'] ?? 0 ) + 1;

			if ( $state['attempts'] >= self::TOKEN_ATTEMPTS ) {
				delete_site_transient( self::transient_key( $token ) );
				$screen->expired( $activated );

				return;
			}

			set_site_transient( self::transient_key( $token ), $state, self::TOKEN_TTL );
			$screen->verify( $token, $method, '', '', $interim, $activated );

			return;
		}

		$codes = array_map( 'strval', (array) ( $activated['recovery_codes'] ?? array() ) );

		// Sealed, not stored as typed. Every other copy of a backup code is an unsalted
		// sha256, so the transient would otherwise be the one place the plaintext of a
		// credential that bypasses the second factor is persisted — for ten minutes, in
		// a row any database read reaches.
		$state['step']  = self::STEP_CODES;
		$state['codes'] = SecretBox::seal( implode( ' ', $codes ) );
		set_site_transient( self::transient_key( $token ), $state, self::TOKEN_TTL );

		$screen->codes( $token, $codes, $interim );
	}

	/**
	 * Step three: the codes have been seen, so finish the sign-in.
	 *
	 * The token is dropped **before** the session is created, so a replayed POST cannot
	 * mint a second one — and the factor is live by now, which is what the next sign-in
	 * will be asked for.
	 *
	 * @param array<string, mixed> $state
	 * @return bool Whether the sign-in was completed.
	 */
	private function setup_finish( EnrollmentScreen $screen, string $token, array $state, \WP_User $user, bool $done ): bool {
		if ( ! $done ) {
			$screen->codes( $token, self::stored_codes( $state ), (bool) ( $state['interim'] ?? false ) );

			return false;
		}

		delete_site_transient( self::transient_key( $token ) );

		$this->finish_sign_in( $user, $state );

		return true;
	}

	/**
	 * What the sign-in being held has to remember about itself: everything
	 * {@see self::complete_sign_in()} will need once the person is let through.
	 *
	 * Read here rather than at the end because by then the POST is gone — the code step
	 * and the enrolment step are both new requests.
	 *
	 * A shop sign-in also records its origin and the URL WooCommerce would have
	 * returned the person to; it has no interim (modal) form. A controller pre-check holds
	 * its filtered cookie policy; native shop enrollment uses wp_signon()'s normalized
	 * remember choice. Other callers retain their existing fallback.
	 *
	 * @return array<string, mixed>
	 */
	private static function sign_in_state( \WP_User $user, bool $shop ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- wp-login.php's own login POST, which carries no nonce; the shop's was verified (SignInContext), and its pre-check proves the password.
		$policy = SignInContext::shop_session_policy();
		$state  = array(
			'user_id'     => $user->ID,
			'remember'    => $policy['remember'] ?? ( $shop ? SignInContext::native_shop_remember() : null ) ?? ! empty( $_POST['rememberme'] ),
			// wp_signon()'s secure-cookie decision (`use_ssl`, `secure_signon_cookie`).
			'secure'      => $policy['secure'] ?? ( SignInContext::is_shop_precheck() ? is_ssl() : ! empty( $GLOBALS['auth_secure_cookie'] ) ),
			'redirect_to' => isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '',
			'interim'     => ! empty( $_REQUEST['interim-login'] ),
			'origin'      => self::ORIGIN_LOGIN,
		);
		// phpcs:enable

		if ( $shop ) {
			$state['origin']      = self::ORIGIN_SHOP;
			$state['redirect_to'] = ShopScreen::return_url( $user );
			$state['interim']     = false;
		}

		return $state;
	}

	/**
	 * The state a well-formed token is stored under, or false.
	 *
	 * @return array<string, mixed>|false
	 */
	private static function held_state( string $token ) {
		$state = 1 === preg_match( '/^[a-f0-9]{64}$/', $token ) ? get_site_transient( self::transient_key( $token ) ) : false;

		return is_array( $state ) ? $state : false;
	}

	/**
	 * Where a held sign-in started; a state written before origins existed is the login
	 * page's.
	 *
	 * @param array<string, mixed> $state
	 */
	private static function origin_of( array $state ): string {
		return (string) ( $state['origin'] ?? self::ORIGIN_LOGIN );
	}

	/**
	 * The backup codes held for the step, unsealed.
	 *
	 * An empty list for a seal that will not open — a rotated salt, a hand-edited row —
	 * which renders an empty block rather than failing the sign-in. The codes cannot be
	 * read back from the account: only their sha256 hashes are stored
	 * (`TwoFactorService::recovery_hashes()`), so the person has to generate a new set
	 * from My 2FA.
	 *
	 * @param array<string, mixed> $state
	 * @return string[]
	 */
	private static function stored_codes( array $state ): array {
		$sealed = (string) ( $state['codes'] ?? '' );
		$codes  = '' === $sealed ? null : SecretBox::open( $sealed );

		return is_string( $codes ) && '' !== $codes ? explode( ' ', $codes ) : array();
	}

	/**
	 * Tells whoever just entered the right password how many wrong codes were tried since
	 * the last correct one: to the owner, a sign that someone else knows it.
	 */
	private function failures_notice( \WP_User $user ): ?\WP_Error {
		$failures = $this->service->recent_failures( $user->ID );
		$count    = (int) ( $failures['count'] ?? 0 );
		if ( $count < 1 ) {
			return null;
		}

		return new \WP_Error(
			'durabl_2fa_failures',
			sprintf(
				/* translators: 1: number of wrong codes, 2: time since the latest one, e.g. "5 mins" */
				_n(
					'%1$s wrong verification code was entered for this account, the last one %2$s ago. If it wasn’t you, someone knows your password: change it after you sign in.',
					'%1$s wrong verification codes were entered for this account, the last one %2$s ago. If it wasn’t you, someone knows your password: change it after you sign in.',
					$count,
					'durabl'
				),
				number_format_i18n( $count ),
				human_time_diff( (int) ( $failures['last'] ?? 0 ), time() )
			),
			'message'
		);
	}

	/**
	 * The session gate (see the class doc): ends the request before the token is stored.
	 *
	 * @param array<string, mixed> $session
	 * @param int|null             $user_id
	 * @return array<string, mixed>
	 */
	public function gate_session( $session, $user_id = null ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || self::$signing_in === $user_id ) {
			return $session;
		}

		// The one session WooCommerce's login handler creates for a shop login admitted
		// with its second factor proven ({@see self::admit_shop_login()}).
		if ( self::$shop_pass === $user_id ) {
			self::$shop_pass = 0;

			return $session;
		}

		// Ahead of both branches: changing your own password re-issues your cookie, and
		// without one to reuse core creates a session. That is as true for an account
		// held by the enrolment requirement as for one with a factor — refusing it there
		// would `wp_die()` in the middle of `wp_update_user()` and take away the session
		// the person could have enrolled from.
		if ( get_current_user_id() === $user_id && self::inside_user_update() ) {
			// Before WordPress 6.8 core re-issues the cookie of a browser session through a
			// new session rather than the current token. A request carrying a live session of
			// this same account is that browser: its successor is let through, as 6.8 keeps
			// the token itself. The token is checked, not the cookie — the cookie's HMAC
			// carries the password hash core has just replaced.
			$current = (string) wp_get_session_token();
			if ( '' !== $current && \WP_Session_Tokens::get_instance( $user_id )->verify( $current ) ) {
				return $session;
			}

			self::$discard[ $user_id ] = true;

			return $session;
		}

		if ( ! $this->service->is_enabled( $user_id ) ) {
			// No factor on file. A session minted outside this plugin's own flow — single
			// sign-on, a magic link, a front-end login form calling
			// `wp_set_auth_cookie()` — is the other way an account reaches wp-admin, so
			// this is where the requirement is observed for it: the clock is started on first sight and the session refused once it
			// has run out. Unlike XML-RPC that is fair as well as enforceable, because the
			// person lands on a screen where they can comply — except the one account for
			// whom that screen is not reachable, see owed_enrollment_error().
			if ( ! $this->owes_enrollment( $user_id, true ) ) {
				return $session;
			}

			return self::withhold_shop_session( $user_id, true )
				? $session
				: self::refuse_session( $this->owed_enrollment_error( $user_id ) );
		}

		// The gate the switch has to reach: this one refuses a session for *any* account
		// with a factor on file, so leaving it armed while the installation asks for no
		// second factor would lock out exactly the accounts that set one up.
		if ( ! TwoFactorPolicy::two_factor_enabled() ) {
			return $session;
		}

		// The session a verified passkey sign-in creates, once the chain — this class's
		// `intercept()` included — has accepted it.
		if ( PasskeySession::is_establishing( $user_id ) ) {
			return $session;
		}

		// The other half of `intercept()`'s trusted-address pass: the sign-in it let
		// through, and a session minted outside this plugin's flow (single sign-on, a
		// magic link) from the same address, as `owes_enrollment()` already does for an
		// account with no factor.
		if ( GeneralPolicy::request_trusted() ) {
			return $session;
		}

		return self::withhold_shop_session( $user_id, false ) ? $session : self::refuse_session();
	}

	/**
	 * Withholds, rather than refuses, a session WooCommerce creates in one of its own
	 * flows ({@see ShopSessionFlows}): the session is stored and then destroyed unsent by
	 * {@see self::discard_session()}, the request goes on signed out, and an account
	 * creation is told on the next shop page why it is not signed in. A password reset
	 * adds nothing — WooCommerce already says the password was reset, over its sign-in
	 * form.
	 *
	 * @param bool $owes_enrollment whether the account has no factor and owes one, rather
	 *                              than holding a factor this flow did not ask for
	 * @return bool false outside such a flow, where the caller refuses as usual
	 */
	private static function withhold_shop_session( int $user_id, bool $owes_enrollment ): bool {
		$flow = ShopSessionFlows::flow( $user_id );

		if ( null === $flow ) {
			return false;
		}

		self::$discard[ $user_id ] = true;
		ShopSessionFlows::withhold( $user_id );

		if ( ShopSessionFlows::FLOW_ACCOUNT_CREATED !== $flow ) {
			return true;
		}

		// Each sentence a literal at its call site: `ErrorMessageLiteralTest`'s rule,
		// kept for every account-facing message in this class.
		if ( $owes_enrollment ) {
			ShopSessionFlows::notify( __( 'Your account was created. Sign in to finish setting up two-factor authentication.', 'durabl' ) );
		} else {
			ShopSessionFlows::notify( __( 'Your account was created. It uses two-factor authentication, so sign in to continue.', 'durabl' ) );
		}

		return true;
	}

	/**
	 * Whether this account is past its grace with nothing set up.
	 *
	 * Deliberately narrow, because this runs on **every** session creation and a wrong
	 * answer here is a lockout: it is true only for an account that has already been
	 * started its clock (the sign-in path, an administrator's grant, or this method's own
	 * `$start_clock` call from the session gate), still holds no required method, and
	 * could be enrolled if it went back to the login page.
	 */
	private function owes_enrollment( int $user_id, bool $start_clock = false ): bool {
		// One meta read, and it is the whole answer for an account whose clock has not
		// started — unless the caller is the one place allowed to start it, since an
		// account that only ever signs in through another plugin would otherwise never
		// be stamped and the requirement would be inert for exactly those people.
		if ( ! $start_clock && ! MethodRequirement::grace_started( $user_id ) ) {
			return false;
		}

		$user = get_userdata( $user_id );

		if ( ! $user instanceof \WP_User || GeneralPolicy::request_trusted() ) {
			return false;
		}

		$requirement = MethodRequirement::for_user(
			$user,
			function () use ( $user_id ): bool {
				return $this->passkeys->count_for_user( $user_id ) > 0;
			},
			false
		);

		if ( $start_clock ) {
			$requirement->stamp( $user );
		}

		return $requirement->enforceable();
	}

	/**
	 * The refusal of an owed requirement met outside the login form — a verified passkey
	 * run or the session gate — almost always {@see self::required_error()}, but not for
	 * an account that chose passkeys only.
	 *
	 * "Sign in through the WordPress login page" is the whole answer for most
	 * accounts: the password field there reaches {@see self::require_enrollment()},
	 * which shows the setup form. It is circular advice for an account with
	 * {@see PasskeyPolicy::password_auth_enabled()} false — its password field is
	 * refused before this plugin ever sees the attempt
	 * ({@see PasswordAuthGate::refuse_password_login()}), and its passkey button is
	 * the very sign-in this refusal just interrupted. The one way back in is the
	 * same one `PasswordAuthGate` already offers for a lost authenticator: a
	 * password reset turns password sign-in back on, which is what reaches the
	 * enrolment form. Named here rather than left for the person to discover by
	 * trial and error between two unrelated-sounding refusals.
	 */
	private function owed_enrollment_error( int $user_id ): \WP_Error {
		$user = get_userdata( $user_id );

		// The question `PasswordAuthGate` asks: any credential on file takes the password away.
		if ( ! $user instanceof \WP_User
			|| PasskeyPolicy::password_auth_enabled( $user, $this->passkeys->count_for_user( $user_id ) > 0 ) ) {
			return self::required_error();
		}

		// Every spelling is built here rather than in a helper: `ErrorMessageLiteralTest`
		// reads the sources and requires the message argument to be a `__()` literal at
		// the call site.
		if ( self::in_shop() ) {
			if ( ! PasswordAuthGate::password_reset_available( $user ) ) {
				return new \WP_Error(
					self::ERROR_REQUIRED,
					__( 'This account signs in with a passkey, and your role also requires two-factor authentication that has not been set up yet. A passkey alone does not satisfy that requirement, and password sign-in is off for this account, so there is no self-service way in right now — ask the site administrator to grant more time or turn password sign-in back on.', 'durabl' )
				);
			}

			// The section is linked only where the account manages it from My Account.
			if ( CustomerSurface::uses_account_page( $user ) ) {
				return new \WP_Error(
					self::ERROR_REQUIRED,
					sprintf(
						/* translators: %s: URL of the Two-factor authentication section of My Account. */
						__( 'This account signs in with a passkey, and your role also requires two-factor authentication that has not been set up yet. A passkey alone does not satisfy that requirement. Reset your password to turn password sign-in back on, then sign in with it to set up two-factor authentication. You can manage it afterwards under <a href="%s">Two-factor authentication</a> in My Account.', 'durabl' ),
						esc_url( CustomerSurface::manage_url( $user, CustomerSurface::SECTION_TWO_FACTOR ) )
					)
				);
			}

			return new \WP_Error(
				self::ERROR_REQUIRED,
				__( 'This account signs in with a passkey, and your role also requires two-factor authentication that has not been set up yet. A passkey alone does not satisfy that requirement. Reset your password to turn password sign-in back on, then sign in with it to set up two-factor authentication.', 'durabl' )
			);
		}

		if ( ! PasswordAuthGate::password_reset_available( $user ) ) {
			return new \WP_Error(
				self::ERROR_REQUIRED,
				__( 'This account signs in with a passkey, and your role also requires two-factor authentication that has not been set up yet. A passkey alone does not satisfy that requirement, and password sign-in is off for this account, so there is no self-service way in right now — ask an administrator to grant more time or turn password sign-in back on.', 'durabl' )
			);
		}

		return new \WP_Error(
			self::ERROR_REQUIRED,
			__( 'This account signs in with a passkey, and your role also requires two-factor authentication that has not been set up yet. A passkey alone does not satisfy that requirement. Reset your password from the WordPress login page to turn password sign-in back on, then set up two-factor authentication from Login Security in your account.', 'durabl' )
		);
	}

	/**
	 * Ends the request before the token is stored. Never returns.
	 *
	 * The message is a translated literal; a link is the one markup it may carry. Inside an
	 * `admin-ajax.php` sign-in outside `wp-login.php` — a theme's login popup calling
	 * `wp_signon()` — the refusal is the JSON error such a script can show, with where to
	 * sign in instead, rather than an HTML page it would swallow.
	 *
	 * @return never
	 */
	private static function refuse_session( ?\WP_Error $error = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only.
		if ( wp_doing_ajax() && ! self::is_login_screen() && empty( $_REQUEST['interim-login'] ) ) {
			$shop = ShopScreen::applies();

			wp_send_json_error(
				array(
					'message'  => wp_kses( ( $error ?? self::ajax_required_error( $shop ) )->get_error_message(), array( 'a' => array( 'href' => true ) ) ),
					'redirect' => $shop ? ShopScreen::account_url() : wp_login_url(),
				),
				403
			);
			// @phpstan-ignore deadCode.unreachable (a wp_die_handler may return.)
			exit;
		}

		wp_die(
			wp_kses( ( $error ?? self::required_error() )->get_error_message(), array( 'a' => array( 'href' => true ) ) ),
			esc_html__( 'Two-Factor Authentication', 'durabl' ),
			array( 'response' => 403 )
		);
		// @phpstan-ignore deadCode.unreachable (a `wp_die_handler` may return; the session must not be stored either way.)
		exit;
	}

	/**
	 * Destroys a session {@see self::gate_session()} let a password change or a
	 * WooCommerce flow create, and keeps its cookie from being sent.
	 *
	 * @param bool   $send
	 * @param int    $expire
	 * @param int    $expiration
	 * @param int    $user_id
	 * @param string $scheme
	 * @param string $token
	 * @return bool
	 */
	public function discard_session( $send, $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', $token = '' ) {
		$user_id = (int) $user_id;
		if ( ! isset( self::$discard[ $user_id ] ) ) {
			return $send;
		}

		unset( self::$discard[ $user_id ] );
		if ( is_string( $token ) && '' !== $token ) {
			\WP_Session_Tokens::get_instance( $user_id )->destroy( $token );
		}

		return false;
	}

	/**
	 * {@see self::discard_session()} on WordPress before 6.2, from `set_auth_cookie`.
	 *
	 * Below 6.2 `send_auth_cookies` carries no user and no token, so the filter alone would
	 * read every cookie as user 0 and let the withheld session reach the browser — the one
	 * protection for a password change with no cookie to re-issue and for WooCommerce's
	 * withheld flows. `set_auth_cookie` fires inside the same `wp_set_auth_cookie()` call,
	 * after the session is created and right before that filter, with the same user and
	 * token `send_auth_cookies` gets from 6.2: the session is destroyed here, by the same
	 * method, and {@see self::withhold_discarded_cookies()} refuses the send that follows.
	 * Nothing runs between the two but `set_logged_in_cookie`, so the answer cannot reach
	 * another call; it is spent by the first filter run whatever it answers.
	 *
	 * Before 4.9 the hook passes no token. The cookie it does pass was generated around
	 * that token a moment earlier (`login|expiration|token|hmac`), so the token is read
	 * back from it: the same session is destroyed.
	 *
	 * @param string $auth_cookie The cookie `wp_set_auth_cookie()` has just generated.
	 * @param int    $expire
	 * @param int    $expiration
	 * @param int    $user_id
	 * @param string $scheme
	 * @param string $token
	 */
	public function discard_session_before_send( $auth_cookie, $expire = 0, $expiration = 0, $user_id = 0, $scheme = '', $token = '' ): void {
		if ( '' === $token && ! WpVersion::at_least( '4.9' ) ) {
			$cookie = wp_parse_auth_cookie( (string) $auth_cookie, 'secure_auth' === $scheme ? 'secure_auth' : 'auth' );
			$token  = is_array( $cookie ) ? (string) $cookie['token'] : '';
		}

		if ( false === $this->discard_session( true, $expire, $expiration, $user_id, $scheme, $token ) ) {
			self::$withhold_cookies = true;
		}
	}

	/**
	 * `send_auth_cookies` on WordPress before 6.2: refuse the send
	 * {@see self::discard_session_before_send()} just asked to withhold.
	 *
	 * @param bool $send
	 * @return bool
	 */
	public function withhold_discarded_cookies( $send ) {
		if ( ! self::$withhold_cookies ) {
			return $send;
		}

		self::$withhold_cookies = false;

		return false;
	}

	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the single-use token is the request's proof.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'post' !== $method ) {
			wp_safe_redirect( wp_login_url() );
			exit;
		}

		$token  = isset( $_POST[ self::FIELD_TOKEN ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_TOKEN ] ) ) : '';
		$code   = isset( $_POST[ self::FIELD_CODE ] ) ? (string) substr( sanitize_text_field( wp_unslash( $_POST[ self::FIELD_CODE ] ) ), 0, 32 ) : '';
		$resend = ! empty( $_POST[ self::FIELD_RESEND ] );
		$trust  = ! empty( $_POST[ self::FIELD_TRUST ] );
		// phpcs:enable

		$this->process_code( $token, $code, $resend, $trust );
		exit;
	}

	/**
	 * One code-step POST on `wp-login.php`: the resend, the check and its budget, and the
	 * sign-in a correct code completes. A shop state is refused here, as every state of
	 * another origin.
	 */
	private function process_code( string $token, string $code, bool $resend, bool $trust ): void {
		$screen = $this->login;
		$state  = self::held_state( $token );
		$user   = is_array( $state ) ? get_userdata( (int) ( $state['user_id'] ?? 0 ) ) : false;

		if ( ! $user instanceof \WP_User || ! $this->service->is_enabled( $user->ID ) || (int) ( $state['expires'] ?? 0 ) < time() || self::origin_of( $state ) !== self::ORIGIN_LOGIN ) {
			if ( '' !== $token ) {
				delete_site_transient( self::transient_key( $token ) );
			}
			$screen->expired( new \WP_Error( 'durabl_2fa_expired', __( 'Your verification session has expired. Sign in again.', 'durabl' ) ) );

			return;
		}

		$interim = ! empty( $state['interim'] );
		$email   = $this->uses_email( $user );

		if ( $resend && $email ) {
			$screen->code_form( $token, $email, $interim, $this->send_code( $user ) );

			return;
		}

		$result = '' === $code
			? new \WP_Error( 'durabl_2fa_empty', __( 'Enter the verification code to continue signing in', 'durabl' ) )
			: $this->service->verify_active( $user->ID, $code, EmailCode::PURPOSE_SIGN_IN );

		if ( true !== $result ) {
			if ( '' !== $code ) {
				do_action( 'wp_login_failed', $user->user_login, $result ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook.
			}

			// A parallel request may have dropped the token meanwhile; never revive it.
			$current = get_site_transient( self::transient_key( $token ) );
			if ( ! is_array( $current ) ) {
				$screen->expired( new \WP_Error( 'durabl_2fa_expired', __( 'Your verification session has expired. Sign in again.', 'durabl' ) ) );

				return;
			}
			$state['attempts'] = max( (int) ( $state['attempts'] ?? 0 ), (int) ( $current['attempts'] ?? 0 ) );

			$reason = $result->get_error_code();
			if ( TwoFactorService::ERROR_INVALID_CODE === $reason ) {
				++$state['attempts'];
			}

			if ( TwoFactorService::ERROR_LOCKED === $reason || (int) ( $state['attempts'] ?? 0 ) >= self::TOKEN_ATTEMPTS ) {
				delete_site_transient( self::transient_key( $token ) );
				$screen->expired(
					TwoFactorService::ERROR_LOCKED === $reason
						? $result
						: new \WP_Error( 'durabl_2fa_attempts', __( 'Too many incorrect codes. Sign in again.', 'durabl' ) )
				);

				return;
			}

			set_site_transient( self::transient_key( $token ), $state, max( 1, (int) $state['expires'] - time() ) );
			$screen->code_form( $token, $email, $interim, $result );

			return;
		}

		delete_site_transient( self::transient_key( $token ) );

		// Only here: the cookie records a code actually proved, not a box ticked on a
		// form anyone can post.
		if ( $trust ) {
			RememberedDevice::remember( $user, ! empty( $state['secure'] ) );
		}

		$this->finish_sign_in( $user, $state );
	}

	/**
	 * The shop enrolment's POST (`wp_loaded` 10, before WooCommerce's form handlers): an
	 * enrolment step or a cancel, from the form {@see ShopScreen} drew on My Account.
	 *
	 * The token is the request's proof, as on `wp-login.php`, and it has to match the
	 * hand-off cookie: the form is only ever drawn for the browser holding it, so a token
	 * posted from anywhere else — another site, another browser — is refused. Anything
	 * short of a completed sign-in stages the next screen and lets the request go on to
	 * render My Account.
	 */
	public function handle_shop(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the single-use token, matched with the hand-off cookie, is the request's proof.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'post' !== $method || ! isset( $_POST[ ShopScreen::FIELD_ACTION ] ) || is_user_logged_in()
			|| ShopScreen::ACTION_SETUP !== sanitize_key( wp_unslash( (string) $_POST[ ShopScreen::FIELD_ACTION ] ) ) ) {
			return;
		}

		$token  = isset( $_POST[ self::FIELD_TOKEN ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD_TOKEN ] ) ) : '';
		$code   = isset( $_POST[ self::FIELD_CODE ] ) ? (string) substr( sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD_CODE ] ) ), 0, 32 ) : '';
		$choice = isset( $_POST[ self::FIELD_METHOD ] ) ? sanitize_key( wp_unslash( (string) $_POST[ self::FIELD_METHOD ] ) ) : '';
		$resend = ! empty( $_POST[ self::FIELD_RESEND ] );
		$done   = ! empty( $_POST[ self::FIELD_DONE ] );
		$cancel = ! empty( $_POST[ ShopScreen::FIELD_CANCEL ] );
		// phpcs:enable

		$this->shop_handled = true;
		nocache_headers();
		SignInContext::mark_shop_sign_in();

		$held = ShopScreen::handoff_token();

		if ( '' === $token || '' === $held || ! hash_equals( $held, $token ) ) {
			$this->shop->expired( new \WP_Error( 'durabl_2fa_expired', __( 'Your setup session has expired. Sign in again.', 'durabl' ) ) );

			return;
		}

		if ( $cancel ) {
			delete_site_transient( self::transient_key( $token ) );
			$this->shop->forget();
			wp_safe_redirect( ShopScreen::account_url() );
			exit;
		}

		if ( $this->process_setup( $this->shop, self::ORIGIN_SHOP, $token, $choice, $code, $resend, $done ) ) {
			exit;
		}
	}

	/**
	 * The shop enrolment's display (`template_redirect`): a guest's GET of My Account with a
	 * hand-off cookie gets the step its token holds instead of the login form.
	 *
	 * A state from another origin, an expired one, or one not held for enrolment drops the
	 * cookie and leaves the login form under a notice. Only GET: a failed shop login
	 * re-renders My Account in its own POST, and must show its error over the login form
	 * rather than a stale step.
	 */
	public function present_shop(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		if ( $this->shop_handled || ! in_array( $method, array( 'get', 'head' ), true ) || is_user_logged_in()
			|| ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}

		$token = ShopScreen::handoff_token();
		if ( '' === $token ) {
			return;
		}

		nocache_headers();

		$this->present_held( $this->shop, self::ORIGIN_SHOP, $token );
	}

	/**
	 * A shop enrolment handed to `wp-login.php` ({@see self::start_shop_enrolment()}): a GET
	 * of the setup action from the browser holding {@see ShopScreen::LOGIN_COOKIE} shows the
	 * step its token holds, on the login page's own screens. Only a state minted for that
	 * hand-off (`handoff`) is shown; an invalid one drops the cookie and says to sign in again.
	 *
	 * @return bool Whether a screen was drawn (the caller ends the request).
	 */
	private function present_login_handoff(): bool {
		$token = ShopScreen::login_handoff_token();
		if ( '' === $token ) {
			return false;
		}

		nocache_headers();

		$this->present_held(
			$this->login,
			self::ORIGIN_LOGIN,
			$token,
			function () {
				$this->shop->forget_login_handoff();
			}
		);

		return true;
	}

	/**
	 * Shows the enrolment step a handed-off token holds on `$screen`. A state from another
	 * origin, an expired one, one not minted for a hand-off, or one not held for enrolment
	 * is dropped and answered with `expired()`.
	 *
	 * @param (callable(): void)|null $drop_cookie Runs before an `expired()` screen draws, while headers can still be sent.
	 */
	private function present_held( EnrollmentScreen $screen, string $origin, string $token, ?callable $drop_cookie = null ): void {
		$state = self::held_state( $token );
		$user  = is_array( $state ) ? get_userdata( (int) ( $state['user_id'] ?? 0 ) ) : false;

		if ( ! $user instanceof \WP_User || ! isset( $state['step'] ) || (int) ( $state['expires'] ?? 0 ) < time() || self::origin_of( $state ) !== $origin
			|| ( self::ORIGIN_LOGIN === $origin && empty( $state['handoff'] ) ) ) {
			delete_site_transient( self::transient_key( $token ) );
			if ( null !== $drop_cookie ) {
				$drop_cookie();
			}
			$screen->expired( new \WP_Error( 'durabl_2fa_expired', __( 'Your setup session has expired. Sign in again.', 'durabl' ) ) );

			return;
		}

		switch ( (string) $state['step'] ) {
			case self::STEP_VERIFY:
				// Without the key: it was shown once, with the step that minted it.
				$screen->verify( $token, (string) ( $state['method'] ?? TwoFactorService::METHOD_TOTP ), '', '', false, null );
				return;
			case self::STEP_CODES:
				$screen->codes( $token, self::stored_codes( $state ), false );
				return;
			default:
				$screen->choose( $token, false, null );
		}
	}

	/**
	 * Lets the person in, the way their sign-in started: `wp-login.php`'s completion, or
	 * the shop's.
	 *
	 * @param array<string, mixed> $state
	 */
	private function finish_sign_in( \WP_User $user, array $state ): void {
		if ( self::ORIGIN_SHOP === self::origin_of( $state ) ) {
			$this->complete_shop_sign_in( $user, $state );

			return;
		}

		// A shop sign-in finished on wp-login.php: what WooCommerce's login handler does for
		// the membership, and the hand-off cookie has done its job.
		if ( ! empty( $state['handoff'] ) ) {
			ShopScreen::join_blog( $user );
			$this->shop->forget_login_handoff();
		}

		$this->complete_sign_in(
			$user,
			! empty( $state['remember'] ),
			! empty( $state['secure'] ),
			(string) ( $state['redirect_to'] ?? '' ),
			! empty( $state['interim'] )
		);
	}

	/**
	 * What WooCommerce's login handler does after `wp_signon()`: on a network, make the
	 * account a customer of this blog when it is not a member; then return to where the
	 * sign-in started. The hand-off cookie has done its job.
	 *
	 * @param array<string, mixed> $state
	 */
	private function complete_shop_sign_in( \WP_User $user, array $state ): void {
		$this->open_session( $user, ! empty( $state['remember'] ), ! empty( $state['secure'] ) );
		ShopScreen::join_blog( $user );
		$this->shop->forget();

		$target = (string) ( $state['redirect_to'] ?? '' );
		wp_safe_redirect( '' !== $target ? $target : ShopScreen::account_url() );
	}

	/**
	 * What `wp_signon()` and `wp-login.php` do after the credentials are accepted.
	 */
	private function complete_sign_in( \WP_User $user, bool $remember, bool $secure, string $requested, bool $interim ): void {
		$this->open_session( $user, $remember, $secure );

		if ( $interim ) {
			// login_header() adds the body class wp-auth-check.js closes its modal on.
			$GLOBALS['interim_login'] = 'success'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			login_header( '', '<p class="message">' . esc_html__( 'You have logged in successfully', 'durabl' ) . '</p>' );
			echo '</div>';
			do_action( 'login_footer' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook.
			echo '</body></html>';
			return;
		}

		$redirect_to = '' !== $requested ? $requested : admin_url();
		if ( $secure && Str::contains( $redirect_to, 'wp-admin' ) ) {
			$redirect_to = (string) preg_replace( '|^http://|', 'https://', $redirect_to );
		}
		$redirect_to = apply_filters( 'login_redirect', $redirect_to, $requested, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.

		// The admin email check arrived in 5.3. Below it wp-login.php has no such action and
		// shows the login form, and `admin_email_lifespan` is never written, so every
		// administrator would land there after a correct code.
		if ( WpVersion::at_least( '5.3' ) && $user->has_cap( 'manage_options' ) ) {
			$interval = (int) apply_filters( 'admin_email_check_interval', 6 * MONTH_IN_SECONDS ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.

			if ( $interval > 0 && time() > (int) get_option( 'admin_email_lifespan' ) ) {
				$redirect_to = add_query_arg(
					array(
						'action'  => 'confirm_admin_email',
						'wp_lang' => get_user_locale( $user ),
					),
					wp_login_url( $redirect_to )
				);
			}
		}

		if ( empty( $redirect_to ) || 'wp-admin/' === $redirect_to || admin_url() === $redirect_to ) {
			if ( is_multisite() && ! is_object( get_active_blog_for_user( $user->ID ) ) && ! is_super_admin( $user->ID ) ) {
				$redirect_to = user_admin_url();
			} elseif ( is_multisite() && ! $user->has_cap( 'read' ) ) {
				$redirect_to = get_dashboard_url( $user->ID );
			} elseif ( ! $user->has_cap( 'edit_posts' ) ) {
				$redirect_to = $user->has_cap( 'read' ) ? admin_url( 'profile.php' ) : home_url();
			}
		}

		wp_safe_redirect( $redirect_to );
	}

	/**
	 * The session itself, as `wp_signon()` creates it: the cookie (the one session the
	 * gate lets by), the unused reset key invalidated, `wp_login` fired.
	 */
	private function open_session( \WP_User $user, bool $remember, bool $secure ): void {
		global $wpdb;

		self::$signing_in = $user->ID;
		try {
			wp_set_auth_cookie( $user->ID, $remember, $secure );
		} finally {
			self::$signing_in = 0;
		}

		// Invalidates an unused password-reset link, as wp_signon() does.
		if ( ! empty( $user->user_activation_key ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the same write wp_signon() makes.
			$wpdb->update( $wpdb->users, array( 'user_activation_key' => '' ), array( 'ID' => $user->ID ) );
			$user->user_activation_key = '';
		}

		wp_set_current_user( $user->ID );
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook, fired where core would fire it.
	}

	/**
	 * Emails a sign-in code; the answer is shown above the form, the address masked — this
	 * screen is shown to anyone who has the password.
	 */
	private function send_code( \WP_User $user ): \WP_Error {
		$sent = $this->service->send_email_code( $user, EmailCode::PURPOSE_SIGN_IN );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}

		return new \WP_Error(
			'durabl_2fa_sent',
			sprintf(
				/* translators: %s: masked email address, e.g. a***@example.com */
				__( 'A verification code has been sent to %s', 'durabl' ),
				EmailCode::mask( $sent['email'] )
			),
			'message'
		);
	}

	private static function is_login_screen(): bool {
		return isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow']
			&& function_exists( 'login_header' );
	}

	/**
	 * `wp-login.php`'s login action (its global `$action`).
	 */
	private static function is_login_submission(): bool {
		return self::is_login_screen() && 'login' === ( $GLOBALS['action'] ?? '' );
	}

	/**
	 * The shop's login form, where the integration applies: the other form a step can be
	 * shown for.
	 */
	private static function shop_login_submission(): bool {
		return ShopScreen::applies() && SignInContext::is_woocommerce_login_submission();
	}

	/**
	 * Whether the refusal being written is read in the shop — a sign-in started on its
	 * login form, by password or by passkey — where "the WordPress login page" is not
	 * where the person is.
	 */
	private static function in_shop(): bool {
		return ShopScreen::applies() && SignInContext::is_shop_sign_in();
	}

	/**
	 * Whether core's `wp_update_user()` is on the call stack.
	 */
	private static function inside_user_update(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			if ( 'wp_update_user' === $frame['function'] && ! isset( $frame['class'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The 2FA refusal of a session an `admin-ajax.php` sign-in created: where the code can
	 * be asked for — the shop's account page while the integration applies, otherwise the
	 * login page.
	 */
	private static function ajax_required_error( bool $shop ): \WP_Error {
		if ( $shop ) {
			return new \WP_Error(
				self::ERROR_REQUIRED,
				__( 'This account uses two-factor authentication. Sign in on the account page to continue.', 'durabl' )
			);
		}

		return self::required_error();
	}

	private static function required_error(): \WP_Error {
		// One literal per context, at its call site (`ErrorMessageLiteralTest`).
		if ( self::in_shop() ) {
			return new \WP_Error(
				self::ERROR_REQUIRED,
				__( 'This account uses two-factor authentication. Sign in with your username and password on this form to continue.', 'durabl' )
			);
		}

		return new \WP_Error(
			self::ERROR_REQUIRED,
			__( 'This account uses two-factor authentication. Sign in through the WordPress login page.', 'durabl' )
		);
	}

	private static function transient_key( string $token ): string {
		return self::TRANSIENT_PREFIX . substr( hash( 'sha256', $token ), 0, 40 );
	}
}
