<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\OWASPRulesService;

defined( 'ABSPATH' ) || exit;

class OWASPRulesController extends RestController {


	/** @var OWASPRulesService */
	private $service;

	public function __construct( OWASPRulesService $service ) {
		parent::__construct();
		$this->rest_base = 'owasp-rules';
		$this->service   = $service;
	}

	public function register_routes(): void {
		// The WAF is the network's: one rule set, one firewall, one Under Attack switch for
		// every site behind it — so reads are network-scoped too, and a subsite gets no WAF
		// page at all (`Admin::pages()`).
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/groups',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_groups' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $network,
					'args'                => array(
						'category' => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'severity' => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/toggle',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'toggle_bulk' ),
					'permission_callback' => $network,
					'args'                => array(
						'rule_ids' => array(
							'type'     => 'array',
							'required' => true,
							'maxItems' => 1000,
							'items'    => array(
								'type' => 'integer',
							),
						),
						'enabled'  => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)/toggle',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'toggle' ),
					'permission_callback' => $network,
					'args'                => array(
						'id'      => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * List the OWASP rules, filtered by category and severity, from the set that owns
	 * the configuration (the bound zone or the local tables, `remote_or_local()`).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$filters = array_filter(
			array(
				'category' => $request->get_param( 'category' ),
				'severity' => $request->get_param( 'severity' ),
			),
			static function ( $value ): bool {
				return ! empty( $value );
			}
		);

		return rest_ensure_response(
			$this->service->get_rules( $filters )
		);
	}

	public function get_groups(): \WP_REST_Response {
		return new \WP_REST_Response( $this->service->get_groups(), 200 );
	}

	/**
	 * Enable or disable a single OWASP rule.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function toggle( $request ) {
		$error = $this->service->set_enabled(
			(int) $request->get_param( 'id' ),
			(bool) $request->get_param( 'enabled' )
		);

		return null !== $error ? $error : new \WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * Enable or disable the given OWASP rules in one request.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function toggle_bulk( $request ) {
		$rule_ids = array_map( 'absint', (array) $request->get_param( 'rule_ids' ) );
		$rule_ids = array_values(
			array_filter(
				array_unique( $rule_ids ),
				static function ( int $id ): bool {
					return 0 !== $id;
				}
			)
		);

		$error = $this->service->set_bulk_enabled( $rule_ids, (bool) $request->get_param( 'enabled' ) );

		return null !== $error ? $error : new \WP_REST_Response( array( 'success' => true ), 200 );
	}
}
