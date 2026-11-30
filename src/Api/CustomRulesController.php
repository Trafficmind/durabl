<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\CustomRulesService;

defined( 'ABSPATH' ) || exit;

class CustomRulesController extends RestController {


	private const ACTIONS = array( 'challenge', 'block', 'allow' );

	/** @var CustomRulesService */
	private $service;

	public function __construct( CustomRulesService $service ) {
		parent::__construct();
		$this->rest_base = 'custom-rules';
		$this->service   = $service;
	}

	public function register_routes(): void {
		// The WAF is the network's: one rule set, one firewall, one Under Attack switch for
		// every site behind it — so reads are network-scoped too, and a subsite gets no WAF
		// page at all (`Admin::pages()`).
		$network    = $this->require_all( Scope::requires( Scope::NETWORK ) );
		$id_pattern = '(?P<id>[0-9a-f]{32})';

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
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => $network,
					'args'                => $this->item_schema( true ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/stats',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_stats' ),
					'permission_callback' => $network,
					'args'                => array(
						'hours' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 168,
							'default' => 24,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $id_pattern,
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $network,
					'args'                => $this->item_schema( false ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $id_pattern . '/toggle',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'toggle_item' ),
					'permission_callback' => $network,
					'args'                => array(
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
	 * List custom rules, filtered and paginated, from the set that owns the
	 * configuration (the bound zone or the local tables, `remote_or_local()`).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$filters = array_filter(
			array(
				'search' => $request->get_param( 'search' ),
				'action' => $request->get_param( 'action' ),
			),
			static function ( $value ): bool {
				return ! empty( $value );
			}
		);

		$page     = (int) $request->get_param( 'page' );
		$per_page = (int) $request->get_param( 'per_page' );

		return rest_ensure_response(
			$this->service->list( $filters, $page, $per_page )
		);
	}

	/**
	 * Create a custom rule from the request parameters.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$rule = $this->service->create(
			array(
				'name'       => $request->get_param( 'name' ),
				'action'     => $request->get_param( 'action' ),
				'enabled'    => $request->get_param( 'enabled' ),
				'expression' => $request->get_param( 'expression' ),
			)
		);
		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $rule, 201 );
	}

	/**
	 * Update the supplied fields of a custom rule.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$fields = array();
		foreach ( array( 'name', 'action', 'expression', 'enabled' ) as $key ) {
			$val = $request->get_param( $key );
			if ( null !== $val ) {
				$fields[ $key ] = $val;
			}
		}

		$rule = $this->service->update( $request->get_param( 'id' ), $fields );
		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $rule, 200 );
	}

	/**
	 * Delete a custom rule by its id.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$error = $this->service->delete( $request->get_param( 'id' ) );
		if ( null !== $error ) {
			return $error;
		}
		return new \WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $request->get_param( 'id' ),
			),
			200
		);
	}

	/**
	 * Return the custom rule statistics for the last given number of hours.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_stats( \WP_REST_Request $request ) {
		$hours = (int) $request->get_param( 'hours' );
		return rest_ensure_response(
			$this->service->stats_last_hours( $hours )
		);
	}

	/**
	 * Enable or disable a custom rule.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function toggle_item( \WP_REST_Request $request ) {
		$rule = $this->service->set_enabled(
			$request->get_param( 'id' ),
			(bool) $request->get_param( 'enabled' )
		);
		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $rule, 200 );
	}

	/**
	 * The list route's search, filter and paging arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function list_args(): array {
		$args = array(
			'search'   => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'action'   => array(
				'type' => 'string',
				'enum' => self::ACTIONS,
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
		);

		return $args;
	}

	/**
	 * Arguments of the create route, or of the update route when `$create` is false.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function item_schema( bool $create ): array {
		$schema = array(
			'name'       => array(
				'type'              => 'string',
				'maxLength'         => 255,
				'required'          => $create,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'action'     => array(
				'type'     => 'string',
				'enum'     => self::ACTIONS,
				'required' => $create,
			),
			'expression' => array(
				'type'     => 'string',
				'required' => $create,
			),
			'enabled'    => array(
				'type' => 'boolean',
			),
		);

		if ( $create ) {
			$schema['enabled']['default'] = true;
		}

		return $schema;
	}
}
