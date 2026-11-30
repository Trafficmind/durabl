<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\IncrementalFindingsService;
use Durabl\Plugin\Service\SecurityTasksService;

defined( 'ABSPATH' ) || exit;

/**
 * The Security Tasks block ({@see SecurityTasksService}).
 *
 * Network-scoped, reads included: the tasks describe the installation's one scan,
 * firewall, login policy and zone, and both pages that render the block — the
 * Dashboard and the Vulnerability Scanner — are registered in the network admin only.
 */
class SecurityTasksController extends RestController {

	/** @var SecurityTasksService */
	private $service;

	public function __construct( SecurityTasksService $service ) {
		$this->service = $service;
		parent::__construct();
		$this->rest_base = 'security-tasks';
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
				),
			)
		);

		// The Vulnerability Scanner's Dismiss on a scan finding task.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<key>' . implode( '|', SecurityTasksService::DISMISSIBLE ) . ')/dismiss',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'dismiss' ),
					'permission_callback' => $network,
					'args'                => array(
						// The previous answer's `dismiss.after`, sent while it was partial.
						'after'     => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						// The previous answer's `dismiss.run_id` and `dismiss.watermark`, both
						// required with `after`: a later call is refused once another run closed,
						// and ignores background findings up to the watermark only.
						'run_id'    => array(
							'type'    => array( 'integer', 'null' ),
							'minimum' => 0,
						),
						'watermark' => array(
							'type'    => array( 'string', 'null' ),
							'pattern' => trim( IncrementalFindingsService::WATERMARK_PATTERN, '/' ),
						),
						// What the task showed when Dismiss was chosen; the first call is
						// refused when the latest closed run or the task's count differs.
						'expect'    => array(
							'type'                 => 'object',
							'properties'           => array(
								'run_id' => array(
									'type'    => array( 'integer', 'null' ),
									'minimum' => 0,
								),
								'count'  => array(
									'type'    => 'integer',
									'minimum' => 0,
								),
							),
							'required'             => array( 'run_id', 'count' ),
							'additionalProperties' => false,
						),
					),
				),
			)
		);
	}

	public function get_items( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->summary(), 200 );
	}

	/**
	 * Dismiss a scan finding task and answer with the block as it now reads.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dismiss( \WP_REST_Request $request ) {
		$after  = $request->get_param( 'after' );
		$expect = $request->get_param( 'expect' );
		$sent   = $request->get_params();
		$round  = null;
		if ( array_key_exists( 'run_id', $sent ) && array_key_exists( 'watermark', $sent ) ) {
			$round = array(
				'run_id'    => null !== $sent['run_id'] ? (int) $sent['run_id'] : null,
				'watermark' => null !== $sent['watermark'] ? (string) $sent['watermark'] : null,
			);
		}
		$summary = $this->service->dismiss(
			(string) $request->get_param( 'key' ),
			null !== $after ? (int) $after : null,
			is_array( $expect ) ? array(
				'run_id' => null !== ( $expect['run_id'] ?? null ) ? (int) $expect['run_id'] : null,
				'count'  => (int) ( $expect['count'] ?? 0 ),
			) : null,
			$round
		);

		return is_wp_error( $summary ) ? $summary : new \WP_REST_Response( $summary, 200 );
	}
}
