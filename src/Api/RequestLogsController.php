<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Service\FirewallEventPresenter;
use Durabl\Plugin\Service\RequestLogsService;

defined( 'ABSPATH' ) || exit;

class RequestLogsController extends RestController {

	/** @var RequestLogsService */
	private $service;
	/** @var FirewallEventPresenter */
	private $presenter;

	/**
	 * The presenter is the controller's, not the service's: `RequestRecorder`
	 * builds `RequestLogsService` by hand on the shutdown path, which must not
	 * construct the rule repositories.
	 */
	public function __construct( RequestLogsService $service, FirewallEventPresenter $presenter ) {
		parent::__construct();
		$this->rest_base = 'request-logs';
		$this->service   = $service;
		$this->presenter = $presenter;
	}

	/**
	 * Network-scoped, reads included: a row carries the request's URI, query and match
	 * evidence, which on a network includes a super administrator signing in on a
	 * subsite's login form. Live Traffic is a network admin page, and it lists every
	 * blog's rows there ({@see \Durabl\Plugin\Repository\Query\BlogScope::report_where()}).
	 */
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
					'args'                => $this->list_args(),
				),
			)
		);
	}

	public function get_items( $request ): \WP_REST_Response {
		$filters = array_filter(
			array(
				'system_type'     => $request->get_param( 'system_type' ),
				'ip'              => $request->get_param( 'ip' ),
				'country'         => $request->get_param( 'country' ),
				'method'          => $request->get_param( 'method' ),
				'url'             => $request->get_param( 'url' ),
				'referer'         => $request->get_param( 'referer' ),
				'user_agent'      => $request->get_param( 'user_agent' ),
				'username'        => $request->get_param( 'username' ),
				'user_id'         => $request->get_param( 'user_id' ),
				'response_status' => $request->get_param( 'response_status' ),
				'since'           => $request->get_param( 'since' ),
				'until'           => $request->get_param( 'until' ),
			),
			static function ( $v ): bool {
				return null !== $v && '' !== $v;
			}
		);

		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = (int) $request->get_param( 'per_page' );
		$group_by = (string) ( $request->get_param( 'group_by' ) ?? '' );

		$result = $this->service->list( $filters, $page, $per_page, $group_by );
		// Grouped rows are aggregates: no single decision to present.
		if ( 'list' === $result['mode'] ) {
			$result['data'] = $this->presenter->decorate_log_rows( $result['data'] );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * The list route's filter, paging and grouping arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function list_args(): array {
		return array(
			'system_type'     => array(
				'type' => 'string',
				'enum' => RequestLogType::SYSTEM_TYPES,
			),
			'ip'              => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'country'         => array(
				'type'              => 'string',
				'maxLength'         => 2,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'method'          => array(
				'type'              => 'string',
				'maxLength'         => 10,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'url'             => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
			'referer'         => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
			'user_agent'      => array(
				'type'      => 'string',
				'maxLength' => 500,
			),
			'username'        => array(
				'type'              => 'string',
				'maxLength'         => 255,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'user_id'         => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'response_status' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'maximum' => 999,
			),
			'since'           => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'until'           => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'page'            => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page'        => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 25,
			),
			'group_by'        => array(
				'type' => 'string',
				'enum' => array_merge( array( '' ), RequestLogsRepository::GROUPS ),
			),
		);
	}
}
