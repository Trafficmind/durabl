<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\CachingService;
use Durabl\Plugin\Service\RemoteZoneService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller for the Caching screens: Overview statistics, Configuration
 * toggles, and Cache Rules. Each route is a thin pass-through to
 * {@see CachingService} which calls the platform via
 * {@see \Durabl\Plugin\Client\CacheConnection} — no local
 * persistence.
 *
 * Routes registered (statistics under `durabl/v1/cache/*`, toggles under
 * `durabl/v1/cache-configuration/*`, rules under `durabl/v1/caching/*`):
 *   GET /cache/dynamic-statistics              → platform GET zones/:zoneId/cache/dynamic-statistics
 *   GET /cache/content-type-statistics?period= → platform GET zones/:zoneId/cache/content-type-statistics
 *   GET /cache/performance-statistics?period=  → platform GET zones/:zoneId/cache/performance_statistics
 *   GET    /cache-configuration/dev-mode       → platform GET  /cache/development_mode
 *   PUT    /cache-configuration/dev-mode       → platform PUT  /cache/development_mode
 *   GET    /cache-configuration/sort-query-row → platform GET  /cache/sort_query_row
 *   PUT    /cache-configuration/sort-query-row → platform PUT  /cache/sort_query_row
 *   GET    /cache-configuration/level          → platform GET  /cache/level
 *   PUT    /cache-configuration/level          → platform PUT  /cache/level
 *   GET    /cache-configuration/browser-ttl    → platform GET  /cache/browser_ttl
 *   PUT    /cache-configuration/browser-ttl    → platform PUT  /cache/browser_ttl
 *   POST   /cache-configuration/purge          → platform POST /cache/purge
 *   GET    /caching/rules                       → platform GET    /cache/cache_rules?_start&_end&search
 *   POST   /caching/rules                       → platform POST   /cache/cache_rules
 *   GET    /caching/rules/{id}                  → platform GET    /cache/cache_rules/{id}
 *   PUT    /caching/rules/{id}                  → platform PUT    /cache/cache_rules/{id}
 *   DELETE /caching/rules/{id}                  → platform DELETE /cache/cache_rules/{id}
 *   PATCH  /caching/rules/{id}/toggle-enabled   → platform PATCH  /cache/cache_rules/{id}/toggle-enabled
 *
 * The service's answer maps via {@see MapsRemoteResult::response_or_error()}:
 * - null, site is not bound to the platform   → 409
 * - null, panel unreachable or answered 5xx   → 502
 * - `WP_Error`, the panel's own 4xx refusal  → returned as is (its status)
 */
class CachingController extends RestController {

	use MapsRemoteResult;

	private const RULE_ID_PATTERN = '(?P<id>[^/]+)';

	/**
	 * Overview statistics routes live under `cache/*`; the configuration
	 * toggles under `cache-configuration/*` (held in `rest_base`); the cache
	 * rules under `caching/*`.
	 */
	private const STATS_BASE = 'cache';
	private const RULES_BASE = 'caching';

	/** @var CachingService */
	private $service;

	public function __construct( CachingService $service, RemoteZoneService $remote ) {
		parent::__construct();
		$this->rest_base = 'cache-configuration';
		$this->service   = $service;
		$this->remote    = $remote;
	}

	public function register_routes(): void {
		// Edge cache configuration, rules, dev mode and purge all act on the network's
		// single zone, and the whole screen lives in the network admin
		// ({@see \Durabl\Plugin\Admin\Admin::pages()} declares Caching `NETWORK`),
		// so every route carries both conditions — reads included. `$site` is gone on
		// purpose: nothing on this surface describes one blog, so there is no per-blog
		// half of it left to serve. The static-asset switch is not here either — it lives
		// on `PUT /domain-settings/cache`, which carries the reach condition without the
		// entitlement so a lapsed subscription can still switch rewriting off.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ), AccessGate::require_feature( FeaturesState::CACHING ) );

		// ── Overview statistics ───────────────────────────────────────────
		register_rest_route(
			$this->namespace,
			'/' . self::STATS_BASE . '/dynamic-statistics',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_dynamic_statistics' ),
					'permission_callback' => $network,
					'args'                => $this->period_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . self::STATS_BASE . '/content-type-statistics',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_content_type_statistics' ),
					'permission_callback' => $network,
					'args'                => $this->period_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . self::STATS_BASE . '/performance-statistics',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_performance_statistics' ),
					'permission_callback' => $network,
					'args'                => $this->period_args(),
				),
			)
		);

		// ── Configuration toggles ──────────────────────────────────────────
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/dev-mode',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_dev_mode' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_dev_mode' ),
					'permission_callback' => $network,
					'args'                => $this->status_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sort-query-row',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sort_query_row' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_sort_query_row' ),
					'permission_callback' => $network,
					'args'                => $this->status_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/level',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_level' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_level' ),
					'permission_callback' => $network,
					'args'                => array(
						'type' => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => CachingService::LEVELS,
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/browser-ttl',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_browser_ttl' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_browser_ttl' ),
					'permission_callback' => $network,
					'args'                => array(
						'value' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => CachingService::TTL_MIN,
							'maximum'  => CachingService::TTL_MAX,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/purge',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'purge' ),
					'permission_callback' => $network,
					'args'                => array(
						'type'         => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => CachingService::PURGE_TYPES,
							'sanitize_callback' => 'sanitize_key',
						),
						'content_type' => array(
							'type'              => 'string',
							'default'           => '',
							'enum'              => array_merge( array( '' ), CachingService::PURGE_CONTENT_TYPES ),
							'sanitize_callback' => 'sanitize_key',
						),
						'content'      => array(
							'type'    => 'array',
							'default' => array(),
							'items'   => array( 'type' => 'string' ),
						),
					),
				),
			)
		);

		// ── Cache Rules ─────────────────────────────────────────────────────
		register_rest_route(
			$this->namespace,
			'/' . self::RULES_BASE . '/rules',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_rules' ),
					'permission_callback' => $network,
					'args'                => $this->list_args(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_rule' ),
					'permission_callback' => $network,
					'args'                => $this->write_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . self::RULES_BASE . '/rules/' . self::RULE_ID_PATTERN,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_rule' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_rule' ),
					'permission_callback' => $network,
					'args'                => $this->write_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_rule' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . self::RULES_BASE . '/rules/' . self::RULE_ID_PATTERN . '/toggle-enabled',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'toggle_rule' ),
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

	// ── Overview statistics handlers ────────────────────────────────────────

	/**
	 * Read the zone's dynamic cache statistics for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_dynamic_statistics( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->dynamic_statistics( (string) $request->get_param( 'period' ) ),
			'dynamic-statistics'
		);
	}

	/**
	 * Read the zone's cache breakdown by content type for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_content_type_statistics( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->content_type_statistics( (string) $request->get_param( 'period' ) ),
			'content-type-statistics'
		);
	}

	/**
	 * Read the zone's cache performance totals and breakdowns for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_performance_statistics( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->performance_statistics( (string) $request->get_param( 'period' ) ),
			'performance-statistics'
		);
	}

	// ── Configuration handlers ──────────────────────────────────────────────

	/**
	 * Read the zone's Development Mode toggle.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_dev_mode( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_error( $this->service->get_development_mode(), 'development_mode:get' );
	}

	/**
	 * Switch the zone's Development Mode on or off.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_dev_mode( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->set_development_mode( (bool) $request->get_param( 'status' ) ),
			'development_mode:put'
		);
	}

	/**
	 * Read the zone's query-string sorting toggle.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_sort_query_row( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_error( $this->service->get_sort_query_row(), 'sort_query_row:get' );
	}

	/**
	 * Switch the zone's query-string sorting on or off.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_sort_query_row( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->set_sort_query_row( (bool) $request->get_param( 'status' ) ),
			'sort_query_row:put'
		);
	}

	/**
	 * Read the zone's caching level.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_level( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_error( $this->service->get_level(), 'level:get' );
	}

	/**
	 * Set the zone's caching level.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_level( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->set_level( (string) $request->get_param( 'type' ) ),
			'level:put'
		);
	}

	/**
	 * Read the zone's browser cache TTL.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_browser_ttl( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_error( $this->service->get_browser_ttl(), 'browser_ttl:get' );
	}

	/**
	 * Set the zone's browser cache TTL in seconds.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_browser_ttl( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->set_browser_ttl( (int) $request->get_param( 'value' ) ),
			'browser_ttl:put'
		);
	}

	/**
	 * Purge the zone's edge cache in full or for the given URLs, hostnames or prefixes.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function purge( \WP_REST_Request $request ) {
		$result = $this->service->purge(
			(string) $request->get_param( 'type' ),
			(string) $request->get_param( 'content_type' ),
			(array) $request->get_param( 'content' )
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->response_or_error( $result, 'purge' );
	}

	// ── Cache Rules handlers ────────────────────────────────────────────────

	/**
	 * List one page of the zone's cache rules, optionally filtered by search.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_rules( \WP_REST_Request $request ) {
		$start = (int) $request->get_param( '_start' );
		$end   = (int) $request->get_param( '_end' );
		return $this->response_or_error(
			$this->service->list_rules(
				max( 0, $start ),
				max( $start + 1, $end ),
				(string) $request->get_param( 'search' )
			),
			'rules:list'
		);
	}

	/**
	 * Read one cache rule of the zone by its ID.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_rule( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->get_rule( (string) $request->get_param( 'id' ) ),
			'rules:get'
		);
	}

	/**
	 * Create a cache rule for the zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_rule( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->create_rule(
				(string) $request->get_param( 'name' ),
				(string) $request->get_param( 'expression' ),
				(array) $request->get_param( 'action_parameters' )
			),
			'rules:create',
			201
		);
	}

	/**
	 * Update the name, expression and action parameters of a cache rule.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_rule( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->update_rule(
				(string) $request->get_param( 'id' ),
				(string) $request->get_param( 'name' ),
				(string) $request->get_param( 'expression' ),
				(array) $request->get_param( 'action_parameters' )
			),
			'rules:update'
		);
	}

	/**
	 * Delete a cache rule from the zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_rule( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->delete_rule( (string) $request->get_param( 'id' ) ),
			'rules:delete'
		);
	}

	/**
	 * Enable or disable a cache rule of the zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function toggle_rule( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->toggle_rule(
				(string) $request->get_param( 'id' ),
				(bool) $request->get_param( 'enabled' )
			),
			'rules:toggle'
		);
	}

	/**
	 * Shared `period` arg schema for the three Overview statistics routes.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function period_args(): array {
		return array(
			'period' => array(
				'type'              => 'string',
				'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
				'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Shared `status` arg for the two boolean toggles (dev mode + sort
	 * query row).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function status_args(): array {
		return array(
			'status' => array(
				'type'     => 'boolean',
				'required' => true,
			),
		);
	}

	/**
	 * REST argument schema for GET /caching/rules. `_start` / `_end` mirror
	 * the react-admin pagination convention.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function list_args(): array {
		return array(
			'_start' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
			'_end'   => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 10,
			),
			'search' => array(
				'type'    => 'string',
				'default' => '',
			),
		);
	}

	/**
	 * Shared write-payload schema for POST /rules and PUT /rules/{id}.
	 * `action_parameters` is left as a freeform object — the platform
	 * owns its schema and the frontend builds it from the rule editor.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function write_args(): array {
		return array(
			'name'              => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'expression'        => array(
				'type'     => 'string',
				'required' => true,
			),
			'action_parameters' => array(
				'type'     => 'object',
				'default'  => array(),
				'required' => false,
			),
		);
	}
}
