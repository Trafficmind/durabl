<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\OWASPLogsService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

class OWASPLogsController extends RestController {

	/** @var OWASPLogsService */
	private $service;

	public function __construct( OWASPLogsService $service ) {
		parent::__construct();
		$this->rest_base = 'owasp-logs';
		$this->service   = $service;
	}

	/**
	 * Network-scoped, reads included: an entry carries the request's URI and the match
	 * evidence, and the OWASP rule set is the network's, configured on a page only the
	 * network administrator gets.
	 */
	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/entries',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_entries' ),
				'permission_callback' => $network,
				'args'                => $this->entries_args(),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/summary',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_summary' ),
				'permission_callback' => $network,
				'args'                => array(
					'group_by' => array(
						'type'              => 'string',
						'required'          => true,
						'enum'              => OWASPLogsService::VALID_GROUP_BY,
						'sanitize_callback' => 'sanitize_key',
					),
					'period'   => array(
						'type'              => 'string',
						'required'          => false,
						'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
						'enum'              => AnalyticsPeriod::LOG_PERIODS,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	public function get_entries( \WP_REST_Request $request ): \WP_REST_Response {
		$filters = array_filter(
			array(
				'date_from' => $request->get_param( 'date_from' ),
				'date_to'   => $request->get_param( 'date_to' ),
				'ip'        => $request->get_param( 'ip' ),
				'rule_id'   => $request->get_param( 'rule_id' ),
				'action'    => $request->get_param( 'action' ),
			),
			static function ( $v ) {
				return null !== $v && '' !== $v;
			}
		);

		return new \WP_REST_Response(
			$this->service->get_entries(
				$filters,
				(int) $request->get_param( 'page' ),
				(int) $request->get_param( 'per_page' )
			),
			200
		);
	}

	public function get_summary( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->service->get_summary(
				(string) $request->get_param( 'group_by' ),
				(string) $request->get_param( 'period' )
			),
			200
		);
	}

	/**
	 * The entries route's filter and paging arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function entries_args(): array {
		return array(
			'date_from' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => static function ( $v ) {
					return (bool) preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v );
				},
			),
			'date_to'   => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => static function ( $v ) {
					return (bool) preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v );
				},
			),
			'ip'        => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'rule_id'   => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'action'    => array(
				'type' => 'string',
				'enum' => OWASPLogsService::VALID_ACTIONS,
			),
			'page'      => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page'  => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 25,
			),
		);
	}
}
