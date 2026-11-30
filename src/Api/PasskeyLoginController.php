<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\PasskeySession;
use Durabl\Plugin\LoginSecurity\SignInContext;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopScreen;
use Durabl\Plugin\Service\PasskeyService;
use Durabl\Plugin\QuickActions\PasswordResetGate;
use Durabl\Plugin\TwoFactor\LoginChallenge;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;

defined( 'ABSPATH' ) || exit;

/**
 * The unauthenticated half of a passkey sign-in: the two calls `wp-login.php` makes
 * before anyone is signed in.
 *
 * **Public by necessity, and kept apart from `PasskeysController` for that reason
 * alone.** Everything in that controller serves `wp_get_current_user()`; there is no
 * current user here, so folding these two routes in would make "the account making the
 * request" a rule with exceptions. Separate, each controller's reach is one sentence.
 *
 * **Nothing here is a capability check, so the proofs are the ceremony's own**: a signed,
 * single-use token binds the answer to the challenge this site issued
 * ({@see \Durabl\Plugin\LoginSecurity\PasskeyTokens}), the assertion is verified
 * against a key already on file, and both routes are throttled per client before dispatch
 * ({@see RestThrottle}) — the cheapest place to stop a flood, since a refusal there costs
 * no signature verification at all. On a shared IP the throttle stands aside, so neither
 * route may write anything per request before a ceremony succeeds: `begin` writes nothing
 * to the database, `complete` spends the token only once the assertion has verified, and a
 * refused `complete` is logged at most
 * {@see \Durabl\Plugin\Service\PasskeyService::REFUSAL_LOG_MAX} times per address
 * per minute — that throttle's one counter entry per address per window is all it writes.
 *
 * **The session is established here rather than in the service**, because this is the
 * only caller that has a browser to set a cookie on — through
 * {@see \Durabl\Plugin\LoginSecurity\PasskeySession}, which runs the account
 * through WordPress's own `authenticate` pipeline first so every veto on it, core's
 * multisite spam check included, gets its say before the cookie exists.
 */
class PasskeyLoginController extends RestController {

	/** Throttled in {@see RestThrottle::RULES}; the paths are declared there too. */
	public const ROUTE_BEGIN = '/durabl/v1/login-security/passkeys/login';

	public const ROUTE_COMPLETE = '/durabl/v1/login-security/passkeys/login/complete';

	/** The `context` of a sign-in started from the shop's login form. */
	public const CONTEXT_SHOP = 'shop';

	/** @var PasskeyService */
	private $service;

	public function __construct( PasskeyService $service ) {
		$this->service = $service;
		parent::__construct();

		$this->rest_base = 'login-security/passkeys/login';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'begin' ),
					'permission_callback' => '__return_true',
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/complete',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'complete' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'token'       => array(
							'type'     => 'string',
							'required' => true,
						),
						'credential'  => array(
							'type'     => 'object',
							'required' => true,
						),
						'remember'    => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'redirect_to' => array(
							'type'    => 'string',
							'default' => '',
						),
						// The form the button sat on: `shop` for WooCommerce's login form,
						// honoured only while the integration applies. It chooses the wording
						// of a refusal, the shop's notices and how the redirect is finished —
						// it grants nothing.
						'context'     => array(
							'type'    => 'string',
							'enum'    => array( '', self::CONTEXT_SHOP ),
							'default' => '',
						),
					),
				),
			)
		);
	}

	/**
	 * Mint a challenge.
	 *
	 * The answer names no account and no credential — the credentials are discoverable,
	 * so the browser offers what it holds for this site and the assertion says whose it
	 * is. That is also why this route tells an anonymous caller nothing: two requests a
	 * second apart look identical whether or not this site has a single passkey.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function begin( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$ceremony = $this->service->begin_login();

		return is_wp_error( $ceremony ) ? $ceremony : new \WP_REST_Response( $ceremony, 200 );
	}

	/**
	 * Verify the assertion and, if it holds, sign the account in.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function complete( $request ) {
		$credential = $request->get_param( 'credential' );

		if ( ! is_array( $credential ) ) {
			return ApiError::validation(
				'passkey_credential_invalid',
				__( 'The passkey response was incomplete. Please try again.', 'durabl' )
			);
		}

		$shop = self::CONTEXT_SHOP === $request->get_param( 'context' ) && ShopScreen::applies();

		if ( $shop ) {
			SignInContext::mark_shop_sign_in();
		}

		$result = $this->service->finish_login( (string) $request->get_param( 'token' ), $credential );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$authenticated = PasskeySession::establish( $result['user'], (bool) $request->get_param( 'remember' ) );

		if ( is_wp_error( $authenticated ) ) {
			Logger::log_warning(
				'Passkey sign-in refused.',
				array( 'reason' => 'authentication chain: ' . $authenticated->get_error_code() )
			);

			// The second factor's requirement and a required password reset are told to the
			// account holder the assertion just proved; any other refusal was written for its
			// own form and may name the account, the rule or the attempts left, so it gets the
			// route's one sentence.
			$original_code = LoginHardening::original_code( $authenticated );
			if ( in_array( $original_code, array( LoginChallenge::ERROR_REQUIRED, PasswordResetGate::ERROR_CODE ), true ) ) {
				// The gate's own sentence, not the login mask's: the passkey proved the account.
				return ApiError::sign_in_refused( LoginHardening::unmasked( $authenticated ) );
			}

			return ApiError::unprocessable(
				'passkey_login_failed',
				__( 'That passkey could not be used to sign in', 'durabl' )
			);
		}

		if ( $shop ) {
			ShopScreen::join_blog( $authenticated );
		}

		return new \WP_REST_Response(
			array( 'redirect' => $this->destination( (string) $request->get_param( 'redirect_to' ), $authenticated, $shop ) ),
			200
		);
	}

	/**
	 * Where to send the browser next.
	 *
	 * The requested URL is whatever was in `wp-login.php`'s `redirect_to`, which is to
	 * say attacker-supplied: it reaches the login page as a query parameter. It therefore
	 * goes through the same two filters core applies — `login_redirect`, so plugins that
	 * route a role somewhere still do, and `wp_validate_redirect()`, which refuses any
	 * host but this one and falls back to the dashboard.
	 *
	 * A sign-in from the shop's form is finished the way WooCommerce finishes its own
	 * ({@see ShopScreen::validated_redirect()}): its filter, and My Account as the
	 * fallback, since a customer has no dashboard.
	 */
	private function destination( string $requested, \WP_User $user, bool $shop ): string {
		if ( $shop ) {
			return ShopScreen::validated_redirect( $requested, $user );
		}

		/** This filter is documented in wp-login.php. */
		$redirect = apply_filters( 'login_redirect', '' !== $requested ? $requested : admin_url(), $requested, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.

		return wp_validate_redirect( $redirect, admin_url() );
	}
}
