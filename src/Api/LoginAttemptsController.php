<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Model\LoginAttempt;
use Durabl\Plugin\Service\LoginAttemptsService;

defined( 'ABSPATH' ) || exit;

class LoginAttemptsController extends RestController {

	/** @var LoginAttemptsService */
	private $service;

	public function __construct( LoginAttemptsService $service ) {
		parent::__construct();
		$this->rest_base = 'login-attempts';
		$this->service   = $service;
	}

	public function register_routes(): void {
		// Sign-ins of every blog: the history is the network's, like the lockout.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => $this->require_all( Scope::requires( Scope::NETWORK ) ),
				'args'                => array(
					// Omitted means every status; `all` is a view, never a stored status, so a
					// value that is present must still be one of the two.
					'status'   => array(
						'type' => 'string',
						'enum' => LoginAttempt::STATUSES,
					),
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
			)
		);
	}

	/**
	 * List the recorded login attempts, paginated and optionally filtered by status.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$status = $request->get_param( 'status' );
		$page   = $this->service->list(
			null === $status ? null : (string) $status,
			(int) $request->get_param( 'page' ),
			(int) $request->get_param( 'per_page' )
		);
		if ( null === $page ) {
			// The repository has logged the cause.
			return ApiError::internal( 'login_attempts_failed' );
		}

		return rest_ensure_response( $page );
	}
}
