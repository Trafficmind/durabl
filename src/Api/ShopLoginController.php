<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Compat\Rest;
use Durabl\Plugin\Container;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopScreen;
use Durabl\Plugin\TwoFactor\LoginChallenge;

defined( 'ABSPATH' ) || exit;

/**
 * Public WooCommerce credential/code pre-check shared by admin-ajax and cached REST clients.
 *
 * Both transports use the same validation and LoginChallenge flow, create no session,
 * and share one throttle bucket (per IP, per /64 on IPv6, and per submitted name on a
 * shared IP — {@see RestThrottle}). Any returned proof is single-use and bound to
 * the account and address. Disabled integrations answer 404 for native-form fallback.
 */
class ShopLoginController extends RestController {

	/** Throttled in {@see RestThrottle::RULES}. */
	public const ROUTE_PRECHECK = '/durabl/v1/login-security/shop/precheck';

	public const AJAX_ACTION = 'durabl_shop_precheck';

	/** Longest code accepted: a TOTP code or a backup code, as on the code step. */
	private const CODE_LENGTH = 32;

	/** Inline markup a notice may carry, as the refusals do (`ApiError::sign_in_refused()`). */
	private const NOTICE_MARKUP = array(
		'a'      => array( 'href' => true ),
		'strong' => array(),
		'em'     => array(),
		'br'     => array(),
	);

	/** @var LoginChallenge */
	private $challenge;

	public function __construct( LoginChallenge $challenge ) {
		$this->challenge = $challenge;
		parent::__construct();

		$this->rest_base = 'login-security/shop';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/precheck',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'precheck' ),
					'permission_callback' => '__return_true',
					'args'                => self::precheck_args(),
				),
			)
		);
	}

	/**
	 * Shared validation contract for REST and the public AJAX adapter.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function precheck_args(): array {
		return array(
			'username' => array(
				'type'    => 'string',
				'default' => '',
			),
			'password' => array(
				'type'    => 'string',
				'default' => '',
			),
			// The code the form's second-factor field holds; absent on the first check.
			'code'     => array(
				'type'    => 'string',
				'default' => '',
			),
			// "Resend code": send another emailed code, check none.
			'resend'   => array(
				'type'    => 'boolean',
				'default' => false,
			),
		);
	}

	/** Register lazily, independently of REST dispatch and privileged admin actions. */
	public static function register_ajax( Container $container ): void {
		$callback = static function () use ( $container ): void {
			$container->make( self::class )->ajax_precheck();
		};
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, $callback, 10, 0 );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, $callback, 10, 0 );
	}

	/** Public form pre-check; no authentication cookie is created here. */
	public function ajax_precheck(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			$response = new \WP_Error(
				'durabl_shop_precheck_method',
				__( 'This sign-in check requires a POST request.', 'durabl' ),
				array(
					'status' => 405,
					'kind'   => ApiError::VALIDATION,
				)
			);
		} else {
			// Built before the throttle, which reads the submitted name from it on a shared
			// IP; building it has no side effect and validates nothing yet.
			$request  = $this->ajax_request();
			$response = RestThrottle::throttle_route( self::ROUTE_PRECHECK, $request );
			if ( null === $response ) {
				$response = $request->has_valid_params();
				if ( ! is_wp_error( $response ) ) {
					$response = $request->sanitize_params();
				}
				if ( ! is_wp_error( $response ) ) {
					$response = $this->precheck( $request );
				}
			}
		}
		if ( is_wp_error( $response ) ) {
			$response = Rest::convert_error_to_response( $response );
		}
		wp_send_json( $response->get_data(), $response->get_status() );
	}

	/** Build an unslashed request with exactly the REST argument validation contract. */
	protected function ajax_request(): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', self::ROUTE_PRECHECK );
		$body    = array();
		foreach ( array_merge( array_keys( self::precheck_args() ), array( 'rememberme' ) ) as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public credential check; a password is never sanitized, the REST schema validates each field.
			if ( isset( $_POST[ $name ] ) ) {
				$body[ $name ] = wp_unslash( $_POST[ $name ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- as above.
			}
		}
		$request->set_body_params( $body );
		$request->set_attributes( array( 'args' => self::precheck_args() ) );
		$request->set_default_params(
			array_map(
				static function ( array $arg ) {
					return $arg['default'];
				},
				self::precheck_args()
			)
		);
		return $request;
	}

	/**
	 * Check the form's credentials, and its code when one is posted.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function precheck( $request ) {
		if ( ! ShopScreen::applies() ) {
			return ApiError::not_found( 'durabl_shop_precheck_unavailable', __( 'This sign-in check is not available on this site.', 'durabl' ) );
		}

		// Both transports supply unslashed form fields; WooCommerce authenticates the slashed password.
		$credentials = apply_filters(
			'woocommerce_login_credentials', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter.
			array(
				'user_login'    => trim( (string) $request->get_param( 'username' ) ),
				'user_password' => wp_slash( (string) $request->get_param( 'password' ) ),
				'remember'      => null !== $request->get_param( 'rememberme' ),
			)
		);
		$answer      = $this->challenge->shop_precheck(
			(string) $credentials['user_login'],
			(string) $credentials['user_password'],
			(string) substr( sanitize_text_field( (string) $request->get_param( 'code' ) ), 0, self::CODE_LENGTH ),
			(bool) $request->get_param( 'resend' ),
			$credentials
		);

		if ( is_wp_error( $answer ) ) {
			return ApiError::sign_in_refused( $answer );
		}

		if ( isset( $answer['notices'] ) && is_array( $answer['notices'] ) ) {
			foreach ( $answer['notices'] as $index => $notice ) {
				$answer['notices'][ $index ]['message'] = wp_kses( (string) ( $notice['message'] ?? '' ), self::NOTICE_MARKUP );
			}
		}

		return new \WP_REST_Response( $answer, 200 );
	}
}
