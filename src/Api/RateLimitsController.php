<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\RateLimitsService;

defined( 'ABSPATH' ) || exit;

class RateLimitsController extends RestController {


	private const SCOPE_TYPES     = array( 'domain', 'links', 'expression' );
	private const ACTIONS         = array( 'block', 'challenge' );
	private const CONTENT_TYPES   = array( '', 'fetch', 'doc', 'css', 'js', 'font', 'img', 'media', 'ws' );
	private const INTERVAL_VALUES = array( '100ms', '500ms', '1s', '5s', '10s', '30s', '1m' );
	private const DURATION_VALUES = array( '5m', '10m', '15m', '30m', '1h', '4h', '12h', '24h' );

	/** @var RateLimitsService */
	private $service;

	public function __construct( RateLimitsService $service ) {
		parent::__construct();
		$this->rest_base = 'rate-limits';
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
	 * Return the rate limit statistics of the last 24 hours from the set that owns
	 * the configuration (the bound zone or the local tables, `remote_or_local()`).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_stats( \WP_REST_Request $request ) {
		return rest_ensure_response( $this->service->stats_last_24h() );
	}

	/**
	 * List rate limit rules, filtered and paginated, from the set that owns the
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
	 * Create a rate limit rule from the request parameters.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$content_types = $request->get_param( 'content_types' );
		$rule          = $this->service->create(
			array(
				'name'               => $request->get_param( 'name' ),
				'scope_type'         => $request->get_param( 'scope_type' ),
				'threshold'          => $request->get_param( 'threshold' ),
				'threshold_interval' => $request->get_param( 'threshold_interval' ),
				'threshold_action'   => $request->get_param( 'threshold_action' ),
				'action_duration'    => $request->get_param( 'action_duration' ),
				'content_types'      => is_array( $content_types ) ? $content_types : array(),
				'expression'         => $request->get_param( 'expression' ),
				'enabled'            => $request->get_param( 'enabled' ),
			)
		);
		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $rule, 201 );
	}

	/**
	 * Update the supplied fields of a rate limit rule.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$updatable = array( 'name', 'scope_type', 'threshold', 'threshold_interval', 'threshold_action', 'action_duration', 'expression', 'enabled' );
		$fields    = array();
		foreach ( $updatable as $key ) {
			$val = $request->get_param( $key );
			if ( null !== $val ) {
				$fields[ $key ] = $val;
			}
		}

		$content_types = $request->get_param( 'content_types' );
		if ( null !== $content_types ) {
			$fields['content_types'] = is_array( $content_types ) ? $content_types : array();
		}

		$rule = $this->service->update( $request->get_param( 'id' ), $fields );
		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $rule, 200 );
	}

	/**
	 * Delete a rate limit rule by its id.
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
	 * Enable or disable a rate limit rule.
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
			'name'               => array(
				'type'              => 'string',
				'maxLength'         => 255,
				'required'          => $create,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'scope_type'         => array(
				'type' => 'string',
				'enum' => self::SCOPE_TYPES,
			),
			'threshold'          => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => $create,
			),
			'threshold_interval' => array(
				'type' => 'string',
				'enum' => self::INTERVAL_VALUES,
			),
			'threshold_action'   => array(
				'type'     => 'string',
				'enum'     => self::ACTIONS,
				'required' => $create,
			),
			'action_duration'    => array(
				'type' => 'string',
				'enum' => self::DURATION_VALUES,
			),
			'content_types'      => array(
				'type'  => 'array',
				'items' => array(
					'type' => 'string',
					'enum' => self::CONTENT_TYPES,
				),
			),
			'expression'         => array(
				'type' => 'string',
			),
			'enabled'            => array(
				'type' => 'boolean',
			),
		);

		// Only creation takes defaults. On the EDITABLE route a default is applied
		// before dispatch (`WP_REST_Request::set_default_params()`) and `update_item()`
		// copies every non-null parameter, so an update that leaves a field out would
		// write its default: `enabled` would silently re-enable a rule the admin turned
		// off, and `scope_type` would turn an expression limit into a whole-site one.
		// Same shape as `CustomRulesController::item_schema()`.
		if ( $create ) {
			$schema['scope_type']['default']         = 'domain';
			$schema['threshold_interval']['default'] = '10s';
			$schema['action_duration']['default']    = '10m';
			$schema['content_types']['default']      = array();
			$schema['enabled']['default']            = true;
		}

		return $schema;
	}
}
