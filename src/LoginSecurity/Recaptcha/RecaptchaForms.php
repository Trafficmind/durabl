<?php

namespace Durabl\Plugin\LoginSecurity\Recaptcha;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\LoginSecurity\SignInContext;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopSignInProof;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Waf\LoginLimit\LockoutUnlock;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;

defined( 'ABSPATH' ) || exit;

/**
 * Every hook reCAPTCHA puts on WordPress: which screens render the field and the
 * scripts, which submissions are verified, and the error each refusal takes there.
 * {@see RecaptchaGate} makes every decision; nothing here does.
 *
 * **Scoped positively.** A submission is verified only when it is recognisably one of
 * the protected forms — `wp-login.php`'s sign-in (with the interim login and every
 * `wp_login_form()`, which posts there), its registration, and a network's `wp-signup.php`
 * — and never by "every `authenticate` pass but…": a passkey sign-in runs the full
 * `wp_authenticate()` chain over REST, and a negative scope would veto it. The sign-in is
 * every `wp-login.php` action without a case of its own, because that is what core runs
 * the login branch for (`entered_recovery_mode`, and any action a plugin hooks through
 * `login_form_{action}` without exiting).
 *
 * **The shop's forms are a second named context, switched on from outside.** While the
 * WooCommerce integration is on, {@see \Durabl\Plugin\LoginSecurity\WooCommerce\ShopRecaptcha}
 * renders the fields and calls {@see self::protect_shop_forms()}: from then on a WooCommerce
 * login submission ({@see SignInContext::is_woocommerce_login_submission()}) is verified by
 * the same sign-in check, with its email link landing on My Account, and
 * {@see self::check_shop_registration()} verifies the My Account registration form. Until
 * then neither form is touched. The shop's sign-in is checked first by its pre-check
 * ({@see SignInContext::is_shop_precheck()}), which spends the token; a pass there is noted
 * for {@see ShopSignInProof}, the pre-checks after it in the same sequence present that
 * proof again, and the form's own submit carrying it passes without a second token.
 *
 * **Lost and reset password are not protected and load nothing.** The login limiter and
 * the reset mask already cover that form, and fail-closed there would leave someone who
 * forgot their password no way back in while Google is unreachable.
 *
 * **`authenticate` at 90**: after core's credential check (20), so a wrong password is
 * scored too — that is the credential-stuffing case — and before the timing equaliser
 * (98), the login limiter (99) and the second factor (100), so a refused sign-in never
 * reaches the code step. The refusal keeps the code it replaced in its data, so the
 * limiter's unknown-username rule and the equaliser still see it.
 *
 * **The email link goes only to an account whose credentials core accepted**, and it is
 * sent from `shutdown`, after the response where the server can close it first (PHP-FPM,
 * LiteSpeed): a wrong password and an unknown login get the same error, in the same time,
 * as a right password the check refused.
 *
 * Rendering callbacks read {@see RecaptchaPolicy::renders()} first and verifying ones
 * {@see RecaptchaPolicy::is_active()}.
 */
final class RecaptchaForms {

	public const AUTHENTICATE_PRIORITY = 90;

	/** `shutdown` priority of the deferred send: after core flushes the output buffers (1). */
	public const SEND_PRIORITY = PHP_INT_MAX;

	public const ERROR_VERIFY  = 'durabl_recaptcha_verify';
	public const ERROR_BLOCKED = 'durabl_recaptcha_blocked';
	public const ERROR_MISSING = 'durabl_recaptcha_missing';

	/** `wp-login.php` actions with a case of their own; core runs every other one as the sign-in. */
	private const NON_LOGIN_ACTIONS = array(
		'confirm_admin_email',
		'postpass',
		'logout',
		'lostpassword',
		'retrievepassword',
		'resetpass',
		'rp',
		'register',
		'checkemail',
		'confirmaction',
		LockoutUnlock::ACTION,
	);

	/** The `wp-signup.php` stages that create a signup; both validate the user. */
	private const SIGNUP_STAGES = array( 'validate-user-signup', 'validate-blog-signup' );

	/** @var RecaptchaGate */
	private $gate;
	/** @var RecaptchaEmailVerification */
	private $email;

	/**
	 * Completes the response before the deferred send.
	 *
	 * @var callable(): void
	 */
	private $finish_response;

	/** The account a link is queued for in this request.
	 *
	 * @var int|null */
	private $queued_user_id;

	/** The sign-in form the queued link lands on; `''` is `wp-login.php`.
	 *
	 * @var string */
	private $queued_landing = '';

	/**
	 * The shop sign-in's landing URL while the shop forms are protected, `null` otherwise.
	 * A callable because the URL needs the rewrite rules, which do not exist yet when the
	 * hooks are registered.
	 *
	 * @var (callable(): string)|null
	 */
	private $shop_landing = null;

	/**
	 * Protected forms on this page outside `wp-login.php`: selector => form id.
	 *
	 * @var array<string, string>
	 */
	private $front_forms = array();

	/**
	 * Decided verdicts already reached in this request, by form: `wp-signup.php` validates
	 * the user twice on its blog step, and a token can be verified only once.
	 *
	 * @var array<string, RecaptchaVerdict>
	 */
	private $verdicts = array();

	/**
	 * Builds the hook set around the gate and the link mailer.
	 *
	 * @param (callable(): void)|null $finish_response Defaults to the server's own finish call: PHP-FPM's or LiteSpeed's.
	 */
	public function __construct(
		RecaptchaGate $gate,
		RecaptchaEmailVerification $email,
		?callable $finish_response = null
	) {
		$this->gate            = $gate;
		$this->email           = $email;
		$this->finish_response = $finish_response ?? static function (): void {
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			} elseif ( function_exists( 'litespeed_finish_request' ) ) {
				litespeed_finish_request();
			}
		};
	}

	public function register(): void {
		// wp-login.php sign-in, including the interim login.
		add_action( 'login_enqueue_scripts', array( $this, 'enqueue_login_screen' ) );
		add_action( 'login_form', array( $this, 'render_login_field' ) );
		add_filter( 'authenticate', array( $this, 'check_sign_in' ), self::AUTHENTICATE_PRIORITY, 3 );
		add_filter( 'authenticate', array( RecaptchaEmailVerification::class, 'consume_on_success' ), 99, 1 );
		add_action( 'wp_login', array( RecaptchaEmailVerification::class, 'on_login' ), 10, 0 );
		add_filter( 'wp_login_errors', array( RecaptchaEmailVerification::class, 'landing_notice' ) );

		// wp_login_form() on any page; it posts to wp-login.php, so the sign-in check verifies it.
		add_filter( 'login_form_middle', array( $this, 'front_form_field' ), 10, 2 );
		add_action( 'wp_footer', array( $this, 'enqueue_front_forms' ), 5 );

		// wp-login.php registration.
		add_action( 'register_form', array( $this, 'render_register_field' ) );
		add_filter( 'registration_errors', array( $this, 'check_registration' ), 10, 3 );

		// A network's wp-signup.php, which replaces wp-login.php registration there.
		if ( Scope::network_installation() ) {
			add_action( 'signup_header', array( $this, 'enqueue_signup' ) );
			add_action( 'signup_extra_fields', array( $this, 'render_signup_field' ) );
			add_action( 'signup_blogform', array( $this, 'render_signup_field' ) );
			add_filter( 'wpmu_validate_user_signup', array( $this, 'check_signup' ) );
		}
	}

	// ── Rendering ──────────────────────────────────────────────────────────

	public function enqueue_login_screen(): void {
		if ( ! RecaptchaPolicy::renders() ) {
			return;
		}

		$action = self::login_action();
		if ( 'register' === $action ) {
			RecaptchaScript::enqueue( array( '#registerform' => RecaptchaForm::REGISTER ) );
		} elseif ( self::signs_in( $action ) ) {
			RecaptchaScript::enqueue( array( '#loginform' => RecaptchaForm::LOGIN ) );
		}
	}

	public function render_login_field(): void {
		if ( RecaptchaPolicy::renders() ) {
			RecaptchaScript::print_field( RecaptchaForm::LOGIN );
		}
	}

	public function render_register_field(): void {
		if ( RecaptchaPolicy::renders() ) {
			RecaptchaScript::print_field( RecaptchaForm::REGISTER );
		}
	}

	/**
	 * `login_form_middle`: the fields inside a `wp_login_form()`, whose final id arrives
	 * here. A form without an id is still recorded, so the page loads the scripts and the
	 * script binds it through its field.
	 *
	 * @param mixed $content
	 * @param mixed $args
	 * @return mixed
	 */
	public function front_form_field( $content, $args = array() ) {
		if ( ! RecaptchaPolicy::renders() ) {
			return $content;
		}

		$form_id = is_array( $args ) && is_string( $args['form_id'] ?? null ) && '' !== $args['form_id'] ? $args['form_id'] : 'loginform';

		$this->front_forms[ '#' . $form_id ] = RecaptchaForm::LOGIN;

		return (string) $content . RecaptchaScript::field( RecaptchaForm::LOGIN );
	}

	/**
	 * Records a protected form rendered on this page outside `wp-login.php`, so the
	 * footer loads the scripts for it.
	 *
	 * @param string $selector CSS selector of the form, or of a control inside it (the script binds that control's form).
	 * @param string $form     {@see RecaptchaForm} id.
	 */
	public function add_front_form( string $selector, string $form ): void {
		$this->front_forms[ $selector ] = $form;
	}

	/**
	 * Verify the WooCommerce login form as a sign-in, with its email link landing on
	 * `$landing_url()`, and accept {@see self::check_shop_registration()}'s verdicts.
	 *
	 * @param callable(): string $landing_url
	 */
	public function protect_shop_forms( callable $landing_url ): void {
		$this->shop_landing = $landing_url;
	}

	/**
	 * `wp_footer`, before the footer scripts print: load the scripts only on a page that
	 * rendered a login form.
	 */
	public function enqueue_front_forms(): void {
		if ( array() !== $this->front_forms ) {
			RecaptchaScript::enqueue( $this->front_forms );
		}
	}

	public function enqueue_signup(): void {
		if ( RecaptchaPolicy::renders() && ! is_user_logged_in() ) {
			RecaptchaScript::enqueue( array( '#setupform' => RecaptchaForm::SIGNUP ) );
		}
	}

	/**
	 * The signup steps' field, and the refusal's message: `wp-signup.php` prints only the
	 * errors it knows by code.
	 *
	 * @param mixed $errors
	 */
	public function render_signup_field( $errors = null ): void {
		if ( ! RecaptchaPolicy::renders() || is_user_logged_in() ) {
			return;
		}

		if ( $errors instanceof \WP_Error ) {
			foreach ( array( self::ERROR_BLOCKED, self::ERROR_MISSING ) as $code ) {
				$message = $errors->get_error_message( $code );
				if ( '' !== $message ) {
					echo '<p class="error">' . wp_kses_post( $message ) . '</p>';
				}
			}
		}

		RecaptchaScript::print_field( RecaptchaForm::SIGNUP );
	}

	// ── Verification ───────────────────────────────────────────────────────

	/**
	 * `authenticate` at {@see self::AUTHENTICATE_PRIORITY}, for the two named sign-in
	 * contexts: a `wp-login.php` sign-in, and the WooCommerce login form — its pre-check, and
	 * its submit — while {@see self::protect_shop_forms()} is in effect. Both get the same
	 * verdict, error and Live Traffic entry; only the email link's landing differs. A shop
	 * submit whose {@see ShopSignInProof} records a passed pre-check is not verified again:
	 * the token it was minted for is spent.
	 *
	 * @param \WP_User|\WP_Error|null $user
	 * @param mixed                   $username
	 * @param mixed                   $password
	 * @return \WP_User|\WP_Error|null
	 */
	public function check_sign_in( $user, $username = '', $password = '' ) {
		$wp_login = self::is_login_submission();
		$shop     = ! $wp_login && $this->is_shop_login_submission();
		if ( ( ! $wp_login && ! $shop ) || ! RecaptchaPolicy::is_active() ) {
			return $user;
		}

		unset( $username );

		$account  = $user instanceof \WP_User ? $user : null;
		$precheck = $shop && SignInContext::is_shop_precheck();

		// A pre-check carries the proof of its sequence's pass; the form's submit spends it.
		if ( $shop && null !== $account ) {
			$proof = $precheck ? ShopSignInProof::peek( $account ) : ShopSignInProof::redeem( $account );

			if ( null !== $proof && $proof['recaptcha'] ) {
				if ( $precheck ) {
					ShopSignInProof::note_recaptcha( (int) $account->ID, false );
				}

				return $user;
			}
		}

		$verdict = $this->verdict( RecaptchaForm::LOGIN, $account, $user, $password );
		if ( $verdict->passes() ) {
			if ( $precheck && null !== $account ) {
				ShopSignInProof::note_recaptcha( (int) $account->ID );
			}

			return $user;
		}

		// The same answer whether or not the credentials were right; only they earn a link.
		if ( null !== $account ) {
			$this->queue_link( (int) $account->ID, $shop && null !== $this->shop_landing ? (string) ( $this->shop_landing )() : '' );
		}

		return self::verify_error( $user instanceof \WP_Error ? array( LoginHardening::ORIGINAL_CODE_DATA => LoginHardening::original_code( $user ) ) : '' );
	}

	/**
	 * The refusal of a sign-in that did not pass: the same answer whatever the reason.
	 *
	 * @param mixed $data The error's data.
	 */
	public static function verify_error( $data = '' ): \WP_Error {
		return new \WP_Error(
			self::ERROR_VERIFY,
			__( '<strong>Error:</strong> We could not confirm this sign-in automatically. If an account matches these details, we have emailed it a link to continue.', 'durabl' ),
			$data
		);
	}

	/**
	 * `shutdown` at {@see self::SEND_PRIORITY}: complete the response, then mail the link
	 * queued in this request.
	 */
	public function send_queued_link(): void {
		if ( null === $this->queued_user_id ) {
			return;
		}

		$user_id              = $this->queued_user_id;
		$landing              = $this->queued_landing;
		$this->queued_user_id = null;

		( $this->finish_response )();

		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}

		// Shutdown handlers have no caller to report to; a throw here would only end the request with a fatal.
		try {
			$this->email->send_link( $user, $landing );
		} catch ( \Throwable $e ) {
			// The class only: a mailer exception's message can carry the recipient's address.
			Logger::log_error( '[recaptcha] verification email not sent', array( 'error' => get_class( $e ) ) );
		}
	}

	/**
	 * `registration_errors` on `wp-login.php?action=register`.
	 *
	 * @param mixed $errors
	 * @param mixed $sanitized_user_login
	 * @param mixed $user_email
	 * @return mixed
	 */
	public function check_registration( $errors, $sanitized_user_login = '', $user_email = '' ) {
		unset( $sanitized_user_login, $user_email );

		if ( ! $errors instanceof \WP_Error || ! self::on_login_screen( 'register' ) || 'POST' !== self::request_method() || ! RecaptchaPolicy::is_active() ) {
			return $errors;
		}

		self::add_refusal( $errors, $this->verdict( RecaptchaForm::REGISTER ) );

		return $errors;
	}

	/**
	 * `wpmu_validate_user_signup` on `wp-signup.php`'s two signup steps — and nowhere else:
	 * the same filter validates a user an administrator adds from the network admin.
	 *
	 * @param mixed $result
	 * @return mixed
	 */
	public function check_signup( $result ) {
		if (
			! is_array( $result )
			|| ! ( $result['errors'] ?? null ) instanceof \WP_Error
			|| 'wp-signup.php' !== ( $GLOBALS['pagenow'] ?? '' )
			|| 'POST' !== self::request_method()
			|| ! in_array( self::signup_stage(), self::SIGNUP_STAGES, true )
			|| is_user_logged_in()
			|| ! RecaptchaPolicy::is_active()
		) {
			return $result;
		}

		self::add_refusal( $result['errors'], $this->verdict( RecaptchaForm::SIGNUP ) );

		return $result;
	}

	/**
	 * `woocommerce_process_registration_errors` — the My Account registration form only.
	 *
	 * Never `woocommerce_registration_errors` or `woocommerce_register_post`: those run
	 * inside `wc_create_new_customer()` for every caller, classic and block checkout and
	 * the order-confirmation block included, which render no token field — fail-closed
	 * there would refuse orders.
	 *
	 * @param mixed $errors
	 * @param mixed $username
	 * @param mixed $password
	 * @param mixed $email
	 * @return mixed
	 */
	public function check_shop_registration( $errors, $username = '', $password = '', $email = '' ) {
		unset( $username, $password, $email );

		if ( ! $errors instanceof \WP_Error || null === $this->shop_landing || ! SignInContext::is_woocommerce_registration_submission() || ! RecaptchaPolicy::is_active() ) {
			return $errors;
		}

		self::add_refusal( $errors, $this->verdict( RecaptchaForm::REGISTER ), true );

		return $errors;
	}

	private function is_shop_login_submission(): bool {
		return null !== $this->shop_landing && ( SignInContext::is_shop_precheck() || SignInContext::is_woocommerce_login_submission() );
	}

	private function queue_link( int $user_id, string $landing ): void {
		if ( null === $this->queued_user_id ) {
			add_action( 'shutdown', array( $this, 'send_queued_link' ), self::SEND_PRIORITY, 0 );
		}

		$this->queued_user_id = $user_id;
		$this->queued_landing = $landing;
	}

	/**
	 * The verdict for `$form`; a decided one is evaluated at most once per request.
	 *
	 * @param mixed $authenticated
	 * @param mixed $password
	 */
	private function verdict( string $form, ?\WP_User $account = null, $authenticated = null, $password = null ): RecaptchaVerdict {
		if ( isset( $this->verdicts[ $form ] ) ) {
			return $this->verdicts[ $form ];
		}

		$verdict = $this->gate->evaluate( $form, $account, $authenticated, $password );

		// An exemption is about this pass only (a `determine_current_user` plugin's, say), never the next.
		if ( RecaptchaVerdict::EXEMPT !== $verdict->decision() ) {
			$this->verdicts[ $form ] = $verdict;
		}

		return $verdict;
	}

	/**
	 * Add the refusal of a registration that did not pass.
	 *
	 * @param bool $shop WooCommerce prints its own "Error:" before every registration
	 *                   error, so the shop's sentences carry none.
	 */
	private static function add_refusal( \WP_Error $errors, RecaptchaVerdict $verdict, bool $shop = false ): void {
		if ( $verdict->passes() ) {
			return;
		}

		if ( $verdict->missing_token() ) {
			$errors->add(
				self::ERROR_MISSING,
				$shop
					? __( 'The security check did not load. Please make sure JavaScript is enabled, reload the page and try again.', 'durabl' )
					: __( '<strong>Error:</strong> The security check did not load. Please make sure JavaScript is enabled, reload the page and try again.', 'durabl' )
			);
			return;
		}

		$errors->add(
			self::ERROR_BLOCKED,
			$shop
				? __( 'This registration could not be verified. Please reload the page and try again.', 'durabl' )
				: __( '<strong>Error:</strong> This registration could not be verified. Please reload the page and try again.', 'durabl' )
		);
	}

	/**
	 * A `wp-login.php` sign-in posted with a username: the one shape of request the
	 * sign-in check applies to.
	 */
	private static function is_login_submission(): bool {
		return 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' )
			&& self::signs_in( self::login_action() )
			&& 'POST' === self::request_method()
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence check only; wp-login.php's form carries no nonce.
			&& ! empty( $_POST['log'] );
	}

	/** Whether `wp-login.php` runs its sign-in for `$action`. */
	private static function signs_in( string $action ): bool {
		return ! in_array( $action, self::NON_LOGIN_ACTIONS, true );
	}

	private static function on_login_screen( string $action ): bool {
		return 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' ) && self::login_action() === $action;
	}

	/** `wp-login.php`'s resolved action (its global `$action`). */
	private static function login_action(): string {
		return is_string( $GLOBALS['action'] ?? null ) ? $GLOBALS['action'] : '';
	}

	private static function signup_stage(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- wp-signup.php checks its own nonce on this filter.
		return isset( $_POST['stage'] ) && is_string( $_POST['stage'] ) ? sanitize_key( wp_unslash( $_POST['stage'] ) ) : '';
	}

	/** The request's HTTP method, upper-case; `''` outside a web request. */
	public static function request_method(): string {
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	}
}
