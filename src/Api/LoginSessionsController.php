<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\LoginSessionsService;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Activity → Logged-in users: the open sessions of the current network's
 * accounts (every account of an installation with one network) and the administrator's
 * actions of ending one, or every one but their own current session. Network-scoped,
 * reads included: sessions belong to accounts, which sign in to every blog of the
 * network, and the tab is the network administrator's.
 *
 * A session is addressed by its account and its verifier, the SHA-256 of its token;
 * whether this administrator may end it is {@see LoginSessionsService}'s.
 */
class LoginSessionsController extends RestController {

	/** @var LoginSessionsService */
	private $service;

	public function __construct( LoginSessionsService $service ) {
		parent::__construct();
		$this->rest_base = 'login-security/sessions';
		$this->service   = $service;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $network,
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 10,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_items' ),
					'permission_callback' => $network,
					'args'                => array(
						// The `next` of the previous batch; 0 starts the run.
						'after' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);

		// A verifier is core's SHA-256 of the token, or SHA-1 where PHP lacks `hash()`.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<user_id>[0-9]+)/(?P<verifier>[0-9a-f]{40}(?:[0-9a-f]{24})?)',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_item' ),
				'permission_callback' => $network,
			)
		);
	}

	/**
	 * One page of open sessions, the most recently active first.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		try {
			$page = $this->service->page( (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ), wp_get_current_user() );
		} catch ( \Throwable $e ) {
			self::log( 'Login sessions listing failed.', $e );
			$page = null;
		}

		if ( null === $page ) {
			// The repository or the handler above has logged the cause.
			return ApiError::internal( 'login_sessions_failed' );
		}

		return rest_ensure_response( $page );
	}

	/**
	 * Ends one session of an account.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$target = get_userdata( (int) $request->get_param( 'user_id' ) );
		if ( ! $target instanceof \WP_User ) {
			return ApiError::not_found( 'login_security_user_not_found', __( 'That user no longer exists', 'durabl' ) );
		}

		try {
			return rest_ensure_response( $this->service->end( $target, (string) $request->get_param( 'verifier' ), wp_get_current_user() ) );
		} catch ( \Throwable $e ) {
			self::log( 'Ending a login session failed.', $e );
			return ApiError::internal( 'login_session_end_failed' );
		}
	}

	/**
	 * One batch of Log out all users: ends the sessions stored after `after`, except the
	 * caller's current one, and answers where the next batch starts.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_items( $request ) {
		try {
			$result = $this->service->end_all( wp_get_current_user(), (int) $request->get_param( 'after' ) );
		} catch ( \Throwable $e ) {
			self::log( 'Ending every login session failed.', $e );
			$result = null;
		}

		if ( null === $result ) {
			// The repository or the handler above has logged the cause.
			return ApiError::internal( 'login_sessions_end_all_failed' );
		}

		return rest_ensure_response( $result );
	}

	private static function log( string $message, \Throwable $e ): void {
		Logger::log_error(
			$message,
			array(
				'exception' => get_class( $e ),
				'message'   => $e->getMessage(),
			)
		);
	}
}
