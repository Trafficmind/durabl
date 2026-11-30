<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\AICrawlersService;
use Durabl\Plugin\Service\CrawlReportSource;
use Durabl\Plugin\Service\RemoteZoneService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

/**
 * GET /ai-crawlers — the full AI/LLM crawler catalogue (name, company,
 * category) with `success_requests` over `$period`. Narrowing by crawler /
 * category / company happens client-side, so the FilterBar can keep
 * populating its dropdowns from the full response.
 *
 * PUT /ai-crawlers/status/batch mirrors PUT /ai-crawlers/status for multiple
 * crawlers in one call (bulk-select toggle in the UI).
 *
 * The controller is a thin pass-through; the data-source switch (remote
 * platform vs local request-logs aggregation) lives in
 * {@see AICrawlersService}.
 */
class AICrawlersController extends RestController {

	/** @var AICrawlersService */
	private $service;

	use MapsRemoteResult;

	public function __construct( AICrawlersService $service, RemoteZoneService $remote ) {
		$this->service = $service;
		parent::__construct();
		$this->rest_base = 'ai-crawlers';
		$this->service   = $service;
		$this->remote    = $remote;
	}

	public function register_routes(): void {
		// Crawl Control is free on every plan. Reach remains independent of
		// entitlement: zone-wide settings and writes require network access,
		// while Overview / Crawlers / Metrics reporting stays site-scoped.
		$site    = $this->require_all();
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/report-source',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_report_source' ),
					'permission_callback' => $site,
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
					'permission_callback' => $site,
					'args'                => array(
						'report_source' => self::report_source_arg(),
						'period'        => array(
							'type'              => 'string',
							'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
							'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/status',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_status' ),
					'permission_callback' => $network,
					'args'                => array(
						// Bound (remote) sites address a crawler by its integer
						// panel id; unbound (local) sites by its catalogue code.
						// The applicable one is validated per-mode in the handler.
						'crawler_id' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'code'       => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'status'     => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => array( 'allowed', 'blocked' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/status/batch',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_status_batch' ),
					'permission_callback' => $network,
					'args'                => array(
						// Same dual addressing as the single-crawler `/status`
						// route above: bound sites send `crawler_ids`, unbound
						// sites send `codes`. Neither is marked `required` —
						// emptiness for the applicable one is validated
						// per-mode in the handler (a `required` array param
						// would always be present once `default` populates it,
						// making `required` useless here).
						'crawler_ids' => array(
							'type'     => 'array',
							'default'  => array(),
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'maxItems' => 100,
						),
						'codes'       => array(
							'type'     => 'array',
							'default'  => array(),
							'items'    => array(
								'type' => 'string',
							),
							'maxItems' => 100,
						),
						'status'      => array(
							'type'              => 'string',
							'required'          => true,
							'enum'              => array( 'allowed', 'blocked' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => $network,
					'args'                => array(
						'response_code'    => array(
							'type'     => 'integer',
							'required' => true,
							'enum'     => array( 402, 403 ),
						),
						'response_message' => array(
							'type'     => 'string',
							'required' => true,
							// The service validates UTF-8 bytes; rendering escapes plain text.
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/domain',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_domain' ),
					'permission_callback' => $site,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/robots/status',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_robots_status' ),
					'permission_callback' => $site,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/markdown',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'switch_markdown' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/robots',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'switch_robots' ),
					'permission_callback' => $network,
					'args'                => array(
						'status' => array(
							'type'              => 'boolean',
							'required'          => true,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
			)
		);

		// The Robots.txt tab in full: the policy write above plus these two tables.
		// A subfolder network serves exactly one `robots.txt`, at the network root,
		// and the zone-wide reports behind these two routes take no per-site scope,
		// so both answer for the network however they are called — the tab is the
		// network administrator's, and the subsite is not offered it.
		$this->register_robots_table_route( 'availability', 'get_robots_availability', $network );
		$this->register_robots_table_route( 'violations', 'get_robots_violations', $network );

		$this->register_stat_route( 'crawlers-summary', 'get_crawlers_summary', array(), $site );
		$this->register_stat_route( 'total-requests', 'get_total_requests', array(), $site );
		$this->register_stat_route(
			'ai-referral-traffic',
			'get_ai_referral_traffic',
			array(
				'limit'       => array(
					'type'              => 'integer',
					'default'           => 5,
					'sanitize_callback' => 'absint',
				),
				'metric_type' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
			$site
		);
		$this->register_stat_route(
			'allowed-traffic-over-time',
			'get_allowed_traffic_over_time',
			array(
				'limit'       => array(
					'type'              => 'integer',
					'default'           => 5,
					'sanitize_callback' => 'absint',
				),
				'source'      => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'metric_type' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
			$site
		);
		$this->register_stat_route(
			'status-codes-traffic',
			'get_status_codes_traffic',
			array(
				'limit' => array(
					'type'              => 'integer',
					'default'           => 5,
					'sanitize_callback' => 'absint',
				),
			),
			$site
		);
		$this->register_paths_table_route( 'most-crawled-paths', 'get_most_crawled_paths', $site );
		$this->register_paths_table_route( 'most-crawled-path-patterns', 'get_most_crawled_path_patterns', $site );
	}

	/**
	 * Shared shape for the two paginated paths tables (most-crawled-paths /
	 * most-crawled-path-patterns). Accepts `period` + `_start`/`_end` +
	 * `status` (0 = any) + the filter trio.
	 *
	 * @param callable(): (bool|\WP_Error) $permission_callback
	 */
	private function register_paths_table_route( string $suffix, string $callback, callable $permission_callback ): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $suffix,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, $callback ),
					'permission_callback' => $permission_callback,
					'args'                => array(
						'report_source' => self::report_source_arg(),
						'period'        => array(
							'type'              => 'string',
							'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
							'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'_start'        => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'_end'          => array(
							'type'              => 'integer',
							'default'           => 10,
							'sanitize_callback' => 'absint',
						),
						'status'        => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'crawler_name'  => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'company'       => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'category'      => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Shared shape for the two paginated robots-tables (availability /
	 * violations). Both accept `period` + `_start`/`_end` pagination plus
	 * the filter trio (`crawler_name`/`company`/`category`).
	 *
	 * @param callable(): (bool|\WP_Error) $permission_callback
	 */
	private function register_robots_table_route( string $suffix, string $callback, callable $permission_callback ): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/robots/' . $suffix,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, $callback ),
					'permission_callback' => $permission_callback,
					'args'                => array(
						'report_source' => self::report_source_arg(),
						'period'        => array(
							'type'              => 'string',
							'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
							'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'_start'        => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'_end'          => array(
							'type'              => 'integer',
							'default'           => 10,
							'sanitize_callback' => 'absint',
						),
						'crawler_name'  => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'company'       => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'category'      => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Shared shape for the per-zone AI-stats routes: every one accepts
	 * `period` + the optional filter trio (`crawler_name`/`company`/
	 * `category`), plus whatever per-endpoint args the caller adds via
	 * `$extra_args`.
	 *
	 * @param array<string, array<string, mixed>> $extra_args
	 * @param callable(): (bool|\WP_Error)         $permission_callback
	 */
	private function register_stat_route( string $suffix, string $callback, array $extra_args, callable $permission_callback ): void {
		$base_args = array(
			'report_source' => self::report_source_arg(),
			'period'        => array(
				'type'              => 'string',
				'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
				'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'crawler_name'  => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'company'       => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'category'      => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/' . $suffix,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, $callback ),
					'permission_callback' => $permission_callback,
					'args'                => array_merge( $base_args, $extra_args ),
				),
			)
		);
	}

	/**
	 * List the AI crawler catalogue with request counts, from the panel or local logs.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		try {
			return $this->response_or_error(
				$this->service->list_report( (string) $request->get_param( 'period' ), (string) $request->get_param( 'report_source' ) ),
				'list'
			);
		} catch ( \Throwable $e ) {
			Logger::log_error( 'AICrawlers: local fetch failed.', array( 'exception' => get_class( $e ) ) );
			return ApiError::internal( 'ai_crawlers_failed', __( 'Could not load AI crawlers', 'durabl' ) );
		}
	}

	/**
	 * Keep the report selector separate from Metrics grouping.
	 *
	 * @return array<string,mixed>
	 */
	private static function report_source_arg(): array {
		return array(
			'type'    => 'string',
			'enum'    => CrawlReportSource::REQUESTABLE,
			'default' => CrawlReportSource::SOURCE_AUTO,
		);
	}

	/**
	 * Describe the report sources available to the authenticated request scope.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_report_source() {
		return new \WP_REST_Response( $this->service->report_source(), 200 );
	}

	/**
	 * Set one AI crawler's status to allowed or blocked, upstream or locally.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_status( $request ) {
		$status = (string) $request->get_param( 'status' );

		// Registration state — not the payload shape — selects the mode. Bound
		// sites persist upstream by integer crawler_id; unbound sites persist
		// locally by catalogue code (enforced per-request by AiCrawlerFirewall).
		// There is deliberately no cross-mode fallback: a write commits
		// persistent state, so a silent local fallback on a bound site would
		// create a block the panel never sees and the bound UI (addressed by
		// integer id) could never clear.
		if ( ! AccessGate::domain_linked() ) {
			$result = $this->service->set_local_crawler_status(
				(string) $request->get_param( 'code' ),
				$status
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return new \WP_REST_Response( array( 'blocked' => $result ), 200 );
		}

		return $this->response_or_error(
			$this->service->update_crawler_status(
				(int) $request->get_param( 'crawler_id' ),
				$status
			),
			'update_status'
		);
	}

	/**
	 * Batch counterpart to {@see self::update_status()}: apply the same
	 * status to multiple crawlers in one request. Mode selection and the
	 * bound/unbound split mirror the single-crawler route exactly — only the
	 * id/code payload is a list instead of one value.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_status_batch( $request ) {
		$status = (string) $request->get_param( 'status' );

		if ( ! AccessGate::domain_linked() ) {
			$codes = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_key', (array) $request->get_param( 'codes' ) ),
						static function ( string $code ): bool {
							return '' !== $code && '0' !== $code;
						}
					)
				)
			);
			if ( empty( $codes ) ) {
				return ApiError::validation(
					'ai_crawlers_empty_batch',
					__( 'No crawlers selected', 'durabl' )
				);
			}

			$result = $this->service->set_local_crawlers_status_batch( $codes, $status );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			return new \WP_REST_Response( array( 'blocked' => $result ), 200 );
		}

		$crawler_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'absint', (array) $request->get_param( 'crawler_ids' ) ),
					static function ( int $id ): bool {
						return 0 !== $id;
					}
				)
			)
		);
		if ( empty( $crawler_ids ) ) {
			return ApiError::validation(
				'ai_crawlers_empty_batch',
				__( 'No crawlers selected', 'durabl' )
			);
		}

		return $this->response_or_error(
			$this->service->update_crawlers_status_batch( $crawler_ids, $status ),
			'update_status_batch'
		);
	}

	/**
	 * Read the local policy unbound or the authoritative bound-zone settings.
	 * A failed panel read stays an error so the form cannot overwrite unread policy.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_settings( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_error( $this->service->crawl_settings(), 'get_settings' );
	}

	/**
	 * Save locally unbound, or upstream with a local mirror when bound.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_settings( $request ) {
		return $this->response_or_error(
			$this->service->update_crawl_settings(
				(int) $request->get_param( 'response_code' ),
				(string) $request->get_param( 'response_message' )
			),
			'update_settings'
		);
	}

	/**
	 * Read the bound zone's name and AI-friendly markdown flag.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_domain( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_unbound_null( $this->service->crawl_domain(), 'domain' );
	}

	/**
	 * Read the bound zone's robots.txt policy state.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_robots_status( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_unbound_null( $this->service->robots_status(), 'robots_status' );
	}

	/**
	 * Toggle the bound zone's AI-friendly markdown flag upstream.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function switch_markdown( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_error( $this->service->switch_markdown(), 'switch_markdown' );
	}

	/**
	 * Switch robots.txt policy enforcement for the bound zone on or off.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function switch_robots( $request ) {
		return $this->response_or_error(
			$this->service->switch_robots( (bool) $request->get_param( 'status' ) ),
			'switch_robots'
		);
	}

	/**
	 * Read one page of the zone's robots.txt availability table.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_robots_availability( $request ) {
		return $this->response_or_unbound_null(
			$this->service->robots_availability(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( '_start' ),
				(int) $request->get_param( '_end' ),
				(string) $request->get_param( 'crawler_name' ),
				(string) $request->get_param( 'company' ),
				(string) $request->get_param( 'category' ),
				(string) $request->get_param( 'report_source' )
			),
			'robots_availability'
		);
	}

	/**
	 * Read one page of the paths AI crawlers requested most.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_most_crawled_paths( $request ) {
		return rest_ensure_response(
			$this->service->most_crawled_paths(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( '_start' ),
				(int) $request->get_param( '_end' ),
				(int) $request->get_param( 'status' ),
				(string) $request->get_param( 'crawler_name' ),
				(string) $request->get_param( 'company' ),
				(string) $request->get_param( 'category' ),
				(string) $request->get_param( 'report_source' )
			)
		);
	}

	/**
	 * Read one page of the path patterns AI crawlers requested most.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_most_crawled_path_patterns( $request ) {
		return rest_ensure_response(
			$this->service->most_crawled_path_patterns(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( '_start' ),
				(int) $request->get_param( '_end' ),
				(int) $request->get_param( 'status' ),
				(string) $request->get_param( 'crawler_name' ),
				(string) $request->get_param( 'company' ),
				(string) $request->get_param( 'category' ),
				(string) $request->get_param( 'report_source' )
			)
		);
	}

	/**
	 * Read one page of the zone's robots.txt violations table.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_robots_violations( $request ) {
		return $this->response_or_unbound_null(
			$this->service->robots_violations(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( '_start' ),
				(int) $request->get_param( '_end' ),
				(string) $request->get_param( 'crawler_name' ),
				(string) $request->get_param( 'company' ),
				(string) $request->get_param( 'category' ),
				(string) $request->get_param( 'report_source' )
			),
			'robots_violations'
		);
	}

	/**
	 * Report the total number of AI crawler requests over the period.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_total_requests( $request ) {
		return rest_ensure_response(
			$this->service->total_requests(
				(string) $request->get_param( 'period' ),
				(string) $request->get_param( 'crawler_name' ),
				(string) $request->get_param( 'company' ),
				(string) $request->get_param( 'category' ),
				(string) $request->get_param( 'report_source' )
			)
		);
	}

	/**
	 * Report referral traffic from AI platforms over the period.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_ai_referral_traffic( $request ) {
		return rest_ensure_response(
			$this->service->referral_traffic(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'limit' ),
				(string) $request->get_param( 'metric_type' ),
				(string) $request->get_param( 'crawler_name' ),
				(string) $request->get_param( 'company' ),
				(string) $request->get_param( 'category' ),
				(string) $request->get_param( 'report_source' )
			)
		);
	}

	/**
	 * Report allowed AI crawler traffic over time for the period.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_allowed_traffic_over_time( $request ) {
		return rest_ensure_response(
			$this->service->allowed_traffic_over_time(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'limit' ),
				(string) $request->get_param( 'source' ),
				(string) $request->get_param( 'metric_type' ),
				(string) $request->get_param( 'crawler_name' ),
				(string) $request->get_param( 'company' ),
				(string) $request->get_param( 'category' ),
				(string) $request->get_param( 'report_source' )
			)
		);
	}

	/**
	 * Report AI crawler traffic by response status code over the period.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_status_codes_traffic( $request ) {
		return rest_ensure_response(
			$this->service->status_codes_traffic(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'limit' ),
				(string) $request->get_param( 'crawler_name' ),
				(string) $request->get_param( 'company' ),
				(string) $request->get_param( 'category' ),
				(string) $request->get_param( 'report_source' )
			)
		);
	}

	/**
	 * Report the AI crawler activity summary over the period.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_crawlers_summary( $request ) {
		return rest_ensure_response(
			$this->service->crawlers_summary(
				(string) $request->get_param( 'period' ),
				(string) $request->get_param( 'crawler_name' ),
				(string) $request->get_param( 'company' ),
				(string) $request->get_param( 'category' ),
				(string) $request->get_param( 'report_source' )
			)
		);
	}
}
