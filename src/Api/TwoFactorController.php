<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\TwoFactor\EmailCode;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → My 2FA: the current user's own two-factor authentication.
 *
 * Site-scoped for the same reason as {@see PasskeysController}: every route serves
 * `wp_get_current_user()` and takes no account id, so there is nothing here a network
 * capability would be *about* — an account is installation-wide and the one making the
 * request is the one being served. What narrows it on a network is
 * {@see \Durabl\Plugin\Access\SubsiteAccessPolicy}, the page being `FULL`.
 * Disabling 2FA, replacing the backup codes and switching the method require a valid
 * code, not only a session.
 *
 * **The role baseline is a signed-in session, not `manage_options`** — see
 * {@see PasskeysController} for why: {@see \Durabl\Plugin\LoginSecurity\MethodPolicy}
 * can require 2FA from any role.
 */
class TwoFactorController extends RestController {

	/** @var TwoFactorService */
	private $service;

	public function __construct( TwoFactorService $service ) {
		parent::__construct();
		$this->rest_base = 'two-factor';
		$this->service   = $service;
	}

	/** This account's own second factor — open to every signed-in user, see the class docblock. */
	public function permission_callback(): bool {
		return is_user_logged_in();
	}

	public function register_routes(): void {
		$own  = $this->require_all();
		$code = array(
			'code' => array(
				'type'     => 'string',
				'required' => true,
			),
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => $own,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/setup',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'begin_setup' ),
				'permission_callback' => $own,
				'args'                => array(
					'method'         => array(
						'type'    => 'string',
						'enum'    => TwoFactorService::METHODS,
						'default' => TwoFactorService::METHOD_TOTP,
					),
					// A code of the current factor, when switching the method.
					'code'           => array(
						'type'    => 'string',
						'default' => '',
					),
					// The address the owner was shown, when moving email codes to it.
					'expected_email' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/email-code',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'send_email_code' ),
				'permission_callback' => $own,
				'args'                => array(
					'purpose' => array(
						'type'     => 'string',
						'enum'     => EmailCode::REQUESTABLE_PURPOSES,
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/activate',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'activate' ),
				'permission_callback' => $own,
				'args'                => $code,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/disable',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'disable' ),
				'permission_callback' => $own,
				'args'                => $code,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/recovery-codes',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'regenerate_recovery_codes' ),
				'permission_callback' => $own,
				'args'                => $code,
			)
		);
	}

	public function get_status( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->status( wp_get_current_user() ), 200 );
	}

	/**
	 * Start setting up a two-factor method for the current user.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function begin_setup( \WP_REST_Request $request ) {
		$result = $this->service->begin_setup(
			wp_get_current_user(),
			(string) $request->get_param( 'method' ),
			self::code( $request ),
			(string) $request->get_param( 'expected_email' )
		);

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Email a two-factor code for the given purpose to the current user.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send_email_code( \WP_REST_Request $request ) {
		$result = $this->service->send_email_code( wp_get_current_user(), (string) $request->get_param( 'purpose' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Activate the pending two-factor method once a code proves it.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function activate( \WP_REST_Request $request ) {
		$user   = wp_get_current_user();
		$result = $this->service->activate( $user, self::code( $request ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( array_merge( $this->service->status( $user ), $result ), 200 );
	}

	/**
	 * Turn two-factor authentication off for the current user after a valid code.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function disable( \WP_REST_Request $request ) {
		$user   = wp_get_current_user();
		$result = $this->service->disable( $user, self::code( $request ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $this->service->status( $user ), 200 );
	}

	/**
	 * Replace the current user's backup codes after a valid code.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function regenerate_recovery_codes( \WP_REST_Request $request ) {
		$user   = wp_get_current_user();
		$result = $this->service->regenerate_recovery_codes( $user, self::code( $request ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( array_merge( $this->service->status( $user ), $result ), 200 );
	}

	/**
	 * The submitted code, bounded: room for a backup code typed with spaces and dashes.
	 */
	private static function code( \WP_REST_Request $request ): string {
		return (string) substr( sanitize_text_field( (string) $request->get_param( 'code' ) ), 0, 32 );
	}
}
