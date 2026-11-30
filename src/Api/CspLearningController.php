<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Hardening\CspLearning;
use Durabl\Plugin\Service\CspLearningService;

defined( 'ABSPATH' ) || exit;

/**
 * CSP (Content Security Policy) learning mode on Settings → Security headers: the
 * session's state, Start, Stop and Done, the detected sources, and Allow and Dismiss.
 *
 * Network-scoped on every verb, reads included: the policy the sources are allowed in
 * answers for every blog, and the Settings page is registered in the network admin only.
 */
class CspLearningController extends RestController {

	/** @var CspLearningService */
	private $learning;

	public function __construct( CspLearningService $learning ) {
		parent::__construct();
		$this->rest_base = 'settings/security-headers/csp/learning';
		$this->learning  = $learning;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );
		$ids     = array(
			'ids' => array(
				'type'     => 'array',
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'minItems' => 1,
				'maxItems' => CspLearning::MAX_SOURCES,
				'required' => true,
			),
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_status' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => $network,
					'args'                => array(
						'days' => array(
							'type'     => 'integer',
							'enum'     => CspLearning::DURATIONS,
							'required' => true,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'done' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/stop',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'stop' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sources',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_sources' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sources/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_source' ),
				'permission_callback' => $network,
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sources/allow',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'allow' ),
				'permission_callback' => $network,
				'args'                => $ids,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sources/dismiss',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => $network,
				'args'                => $ids,
			)
		);
	}

	/**
	 * The session's state and review counts.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_status( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->respond( $this->learning->overview() );
	}

	/**
	 * Start a session of `days` days; answers the status.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start( $request ) {
		return $this->then_status( $this->learning->begin( (int) $request->get_param( 'days' ) ) );
	}

	/**
	 * End the running session now; answers the status.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function stop( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->then_status( $this->learning->stop() );
	}

	/**
	 * Close the review, removing what the session collected; answers the status.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function done( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->then_status( $this->learning->done() );
	}

	/**
	 * The detected sources, grouped by card row.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_sources( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->respond( $this->learning->listing() );
	}

	/**
	 * One detected source with every page it was reported on.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_source( $request ) {
		return $this->respond( $this->learning->source( (int) $request->get_param( 'id' ) ) );
	}

	/**
	 * Allow the sources named by `ids`.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function allow( $request ) {
		return $this->respond( $this->learning->allow( self::ids( $request ) ) );
	}

	/**
	 * Dismiss the sources named by `ids`.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dismiss( $request ) {
		return $this->respond( $this->learning->dismiss( self::ids( $request ) ) );
	}

	/**
	 * The status after a state change that succeeded, or its refusal.
	 *
	 * @param mixed $changed
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function then_status( $changed ) {
		if ( $changed instanceof \WP_Error ) {
			return $changed;
		}

		return $this->respond( $this->learning->overview() );
	}

	/**
	 * A service answer as the response, or its refusal as it is.
	 *
	 * @param array<string, mixed>|\WP_Error $result
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function respond( $result ) {
		return $result instanceof \WP_Error ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * The `ids` the schema checked, as integers.
	 *
	 * @param \WP_REST_Request $request
	 * @return int[]
	 */
	private static function ids( $request ): array {
		$ids = $request->get_param( 'ids' );

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}
}
