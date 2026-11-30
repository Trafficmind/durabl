<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\VisitorLockoutService;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Visitor Lockout (`GET`/`PUT /tools/lockout`): whether the site is closed
 * to visitors and the message they see. Network-scoped, reads included: one switch
 * closes every blog of the network, and a subsite has no Tools page.
 */
class VisitorLockoutController extends RestController {

	/** @var VisitorLockoutService */
	private $service;

	public function __construct( VisitorLockoutService $service ) {
		parent::__construct();
		$this->rest_base = 'tools/lockout';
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
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $network,
					'args'                => array(
						'enabled' => array( 'type' => 'boolean' ),
						// Cleaned by the service to the editor's own tags: visitors are served it.
						'message' => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	/**
	 * The switch and the message.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_item( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->get(), 200 );
	}

	/**
	 * Change the switch, the message or both.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$enabled = $request->get_param( 'enabled' );
		$message = $request->get_param( 'message' );
		if ( null === $enabled && null === $message ) {
			return ApiError::validation( 'visitor_lockout_empty', __( 'Send the lockout switch, the message or both', 'durabl' ) );
		}

		$state = $this->service->update(
			null === $enabled ? null : (bool) $enabled,
			null === $message ? null : (string) $message
		);
		return is_wp_error( $state ) ? $state : new \WP_REST_Response( $state, 200 );
	}
}
