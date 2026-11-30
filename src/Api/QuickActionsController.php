<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\QuickActions\AdminAccounts;
use Durabl\Plugin\QuickActions\QuickActionsService;

defined( 'ABSPATH' ) || exit;

/**
 * The quick actions. Network-scoped, reads included: every action
 * acts on the whole installation.
 */
class QuickActionsController extends RestController {

	/** @var QuickActionsService */
	private $service;

	/** @var AdminAccounts */
	private $accounts;

	public function __construct( QuickActionsService $service, AdminAccounts $accounts ) {
		parent::__construct();
		$this->rest_base = 'quick-actions';
		$this->service   = $service;
		$this->accounts  = $accounts;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		// The roles Reset passwords can be narrowed to.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/roles',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_roles' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<action>[a-z_]+)',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'run' ),
				'permission_callback' => $network,
				'args'                => array(
					'confirm' => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'args'    => array(
						'type'    => 'object',
						'default' => array(),
					),
				),
			)
		);
	}

	/**
	 * Run one quick action. Nothing runs without an explicit `confirm: true`.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run( $request ) {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return ApiError::validation( 'quick_action_unconfirmed', __( 'Confirm this action to continue', 'durabl' ) );
		}

		$args  = $request->get_param( 'args' );
		$entry = $this->service->run( (string) $request->get_param( 'action' ), is_array( $args ) ? $args : array() );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}

		return new \WP_REST_Response( $entry, 200 );
	}

	/**
	 * List the roles a quick action can target.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_roles( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->accounts->role_choices(), 200 );
	}
}
