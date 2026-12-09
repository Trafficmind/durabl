<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\AccessRulesService;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Waf\AccessRules\AccessRulesFirewall;

defined( 'ABSPATH' ) || exit;

class AccessRulesController extends RestController {


	private const ACTIONS      = array( 'block', 'challenge', 'allow' );
	private const CONFIG_TYPES = array( 'ips', 'subnets', 'countries' );

	/** Sources of the plugin's own rules. */
	private const LOCAL_SOURCES = array( 'manual', 'auto', 'ip_blacklist' );

	/** Sources the panel reports for a connected site's rules. */
	private const REMOTE_SOURCES = array( 'manual', 'manual_custom', 'script', 'web_server', 'bot_detection', 'manual_bot_detection' );

	/** @var AccessRulesService */
	private $service;

	public function __construct( AccessRulesService $service ) {
		parent::__construct();
		$this->rest_base = 'waf-access-rules';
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
					'args'                => $this->create_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $id_pattern,
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $id_pattern . '/actions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_actions' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/manual-block-ip',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'manual_block_ip' ),
					'permission_callback' => $network,
					'args'                => $this->manual_block_ip_args(),
				),
			)
		);
	}

	/**
	 * Block an IP from the Live Traffic UI. Rejects the request when the
	 * address is one the caller may be seen from — that would lock them out
	 * of the admin once they sign out.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function manual_block_ip( $request ) {
		$ip = trim( (string) $request->get_param( 'ip' ) );

		if ( ! IpUtil::is_valid( $ip ) ) {
			return ApiError::validation(
				'invalid_ip',
				__( 'IP address is not correct', 'durabl' )
			);
		}

		// Ahead of the allow-list answer: an administrator who allow-listed their own
		// address is told the real reason. create() asks again for the other routes.
		$own_access = $this->service->refuse_own_access( 'block', AccessRulesFirewall::CONFIG_IPS, $ip );
		if ( null !== $own_access ) {
			return $own_access;
		}

		if ( $this->service->is_ip_whitelisted( $ip ) ) {
			return ApiError::unprocessable(
				'ip_whitelisted',
				__( 'This IP is already on the allow list', 'durabl' )
			);
		}

		$rule = $this->service->create(
			array(
				'action'      => 'block',
				'config_type' => AccessRulesFirewall::CONFIG_IPS,
				'value'       => $ip,
				'source'      => 'manual',
				'notes'       => (string) ( $request->get_param( 'notes' ) ?? 'Blocked from Live Traffic' ),
			)
		);

		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $rule, 201 );
	}

	/**
	 * List access rules, filtered and paginated, from the set that owns the
	 * configuration (the bound zone or the local tables, `remote_or_local()`).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$filters = array_filter(
			array(
				'search'      => $request->get_param( 'search' ),
				'action'      => $request->get_param( 'action' ),
				'source'      => $request->get_param( 'source' ),
				'config_type' => $request->get_param( 'config_type' ),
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
	 * Create an access rule from the request parameters.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ) {
		$rule = $this->service->create(
			array(
				'action'      => $request->get_param( 'action' ),
				'config_type' => $request->get_param( 'configuration_type' ),
				'value'       => $request->get_param( 'configuration_value' ),
				'source'      => $request->get_param( 'source' ) ?? 'manual',
				'notes'       => $request->get_param( 'notes' ),
				'expires_at'  => $request->get_param( 'expires_at' ),
			)
		);
		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $rule, 201 );
	}

	/**
	 * Delete an access rule by its id.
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
	 * Return the most recent actions taken by an access rule.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_actions( \WP_REST_Request $request ) {
		$result = $this->service->last_actions(
			$request->get_param( 'id' )
		);
		return is_wp_error( $result )
			? $result
			: rest_ensure_response( $result );
	}

	/**
	 * The list route's search, filter and paging arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function list_args(): array {
		$args = array(
			'search'      => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'action'      => array(
				'type' => 'string',
				'enum' => self::ACTIONS,
			),
			// Either set's source is accepted: one of the other set filters to nothing.
			'source'      => array(
				'type' => 'string',
				'enum' => array_values( array_unique( array_merge( self::LOCAL_SOURCES, self::REMOTE_SOURCES ) ) ),
			),
			'config_type' => array(
				'type' => 'string',
				'enum' => self::CONFIG_TYPES,
			),
			'page'        => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page'    => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 10,
			),
		);

		return $args;
	}

	/**
	 * Arguments of the manual IP block route.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function manual_block_ip_args(): array {
		return array(
			'ip' => array(
				'type'              => 'string',
				'required'          => true,
				'maxLength'         => 45,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Arguments of the rule creation route.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function create_args(): array {
		return array(
			'action'              => array(
				'type'     => 'string',
				'enum'     => self::ACTIONS,
				'required' => true,
			),
			'configuration_type'  => array(
				'type'     => 'string',
				'enum'     => self::CONFIG_TYPES,
				'required' => true,
			),
			'configuration_value' => array(
				'type'              => 'string',
				'required'          => true,
				'maxLength'         => 255,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'source'              => array(
				'type'    => 'string',
				'enum'    => self::LOCAL_SOURCES,
				'default' => 'manual',
			),
			'notes'               => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			'expires_at'          => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'validate_callback' => function ( $value ) {
					if ( empty( $value ) ) {
						return true;
					}
					$d = \DateTime::createFromFormat( 'Y-m-d H:i:s', $value );
					return false !== $d && $d->format( 'Y-m-d H:i:s' ) === $value;
				},
			),
		);
	}
}
