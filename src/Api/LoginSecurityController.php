<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\PasskeyAccountReset;
use Durabl\Plugin\Service\LoginSecurityTodoService;
use Durabl\Plugin\Service\LoginSecurityUsersService;
use Durabl\Plugin\Service\LoginSecurityUserSummaryService;
use Durabl\Plugin\TwoFactor\TwoFactorReset;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security's installation-wide surface: the Settings tab's User Summary and To do
 * checklist, the users tables of the 2FA and Passkeys tabs, and the administrator's
 * actions on one account from those tables. Network-scoped, reads included: all of it
 * lists, counts or changes accounts of the whole installation — one `wp_users` table,
 * one sign-in — and is shown only on a screen that has Settings, which a subsite does
 * not. Roles are necessarily the current blog's.
 *
 * The actions address an account by id; whether this administrator may act on that
 * account is {@see \Durabl\Plugin\LoginSecurity\ManagedAccount}'s, asked by the
 * class performing the action.
 */
class LoginSecurityController extends RestController {

	/** @var LoginSecurityUserSummaryService */
	private $summary;

	/** @var LoginSecurityUsersService */
	private $users;

	/** @var TwoFactorReset */
	private $two_factor_reset;

	/** @var PasskeyAccountReset */
	private $passkey_reset;

	/** @var LoginSecurityTodoService */
	private $todo;

	public function __construct(
		LoginSecurityUserSummaryService $summary,
		LoginSecurityUsersService $users,
		TwoFactorReset $two_factor_reset,
		PasskeyAccountReset $passkey_reset,
		LoginSecurityTodoService $todo
	) {
		$this->summary          = $summary;
		$this->users            = $users;
		$this->two_factor_reset = $two_factor_reset;
		$this->passkey_reset    = $passkey_reset;
		$this->todo             = $todo;
		parent::__construct();
		$this->rest_base = 'login-security';
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/summary',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_summary' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/users',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_users' ),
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
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/todo',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_todo' ),
					'permission_callback' => $network,
				),
			)
		);

		$user_route = '/' . $this->rest_base . '/users/(?P<id>[0-9]+)';

		register_rest_route(
			$this->namespace,
			$user_route . '/two-factor/reset',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'reset_two_factor' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$user_route . '/passkeys',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_passkeys' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$user_route . '/passkeys/password-auth',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'enable_password_auth' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	/**
	 * The Login Security summary of user enrollment figures.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_summary( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return self::respond(
			function () {
				return $this->summary->summary();
			},
			'Login Security user summary failed.',
			'login_security_summary_failed'
		);
	}

	/**
	 * One page of accounts with their sign-in methods.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_users( $request ) {
		return self::respond(
			function () use ( $request ) {
				return $this->users->page( (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ), wp_get_current_user() );
			},
			'Login Security users listing failed.',
			'login_security_users_failed'
		);
	}

	/**
	 * The To do checklist for the administrator viewing it.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_todo( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return self::respond(
			function () {
				return $this->todo->checklist( wp_get_current_user() );
			},
			'Login Security checklist failed.',
			'login_security_todo_failed'
		);
	}

	/**
	 * Removes another account's second factor.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reset_two_factor( $request ) {
		return $this->act_on(
			$request,
			function ( \WP_User $target ) {
				return $this->two_factor_reset->reset( $target, wp_get_current_user(), true, TwoFactorReset::SOURCE_USERS_TABLE );
			}
		);
	}

	/**
	 * Removes every passkey of another account.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function remove_passkeys( $request ) {
		return $this->act_on(
			$request,
			function ( \WP_User $target ) {
				return $this->passkey_reset->remove_all( $target, wp_get_current_user() );
			}
		);
	}

	/**
	 * Turns password sign-in back on for another account.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function enable_password_auth( $request ) {
		return $this->act_on(
			$request,
			function ( \WP_User $target ) {
				return $this->passkey_reset->enable_password_auth( $target, wp_get_current_user() );
			}
		);
	}

	/**
	 * Runs an action on the account the route addresses, or answers 404 for one that
	 * no longer exists.
	 *
	 * @param \WP_REST_Request $request
	 * @param callable(\WP_User): (array<string, mixed>|\WP_Error) $action
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function act_on( $request, callable $action ) {
		$target = get_userdata( (int) $request->get_param( 'id' ) );
		if ( ! $target instanceof \WP_User ) {
			return ApiError::not_found( 'login_security_user_not_found', __( 'That user no longer exists', 'durabl' ) );
		}

		return self::respond(
			function () use ( $action, $target ) {
				return $action( $target );
			},
			'Login Security account action failed.',
			'login_security_account_action_failed'
		);
	}

	/**
	 * The answer of `$build`, or a fixed `internal` error with the cause in the log: the
	 * work reaches other modules' storage, and nothing it throws may reach the wire.
	 *
	 * @param callable(): (array<string, mixed>|\WP_Error) $build
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function respond( callable $build, string $failure, string $code ) {
		try {
			return rest_ensure_response( $build() );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				$failure,
				array(
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return ApiError::internal( $code );
		}
	}
}
