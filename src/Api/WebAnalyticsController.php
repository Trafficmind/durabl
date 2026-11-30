<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\MetricLogService;
use Durabl\Plugin\Service\WebAnalyticsService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller for the Visitor / Web analytics page.
 *
 * Serves both server-log-backed reports (WebAnalyticsService) and RUM beacon
 * reports (MetricLogService) under the analytics/web route prefix.
 */
class WebAnalyticsController extends RestController {

	/**
	 * Dimension route suffix → dimension key understood by the service.
	 */
	private const DIMENSION_ROUTES = array(
		'statistic-country'          => 'country',
		'statistic-path'             => 'path',
		'statistic-referer'          => 'referer',
		'statistic-host'             => 'host',
		'statistic-browser'          => 'browser',
		'statistic-operating-system' => 'operating_system',
		'statistic-device-type'      => 'device_type',
	);

	/**
	 * Allowed grouping dimensions per Core Web Vitals metric.
	 * Keys are the ?type= parameter values; the service resolves them to columns.
	 */
	private const CWV_DIMENSIONS = array(
		'lcp' => array( 'url', 'browser', 'operating_system', 'country', 'element' ),
		'inp' => array( 'browser', 'operating_system', 'country' ),
		'cls' => array( 'url', 'browser', 'operating_system', 'country' ),
	);

	/** @var WebAnalyticsService */
	private $service;
	/** @var MetricLogService */
	private $rum_service;

	public function __construct( WebAnalyticsService $service, MetricLogService $rum_service ) {
		parent::__construct();
		$this->rest_base   = 'analytics/web';
		$this->service     = $service;
		$this->rum_service = $rum_service;
	}

	public function register_routes(): void {
		$site = $this->require_all();

		// The data-collection consent is the network's: one answer for the installation,
		// read on every blog's request path, and both its controls are the network
		// administrator's — the checkbox on Settings → General → Privacy and data (a
		// page registered in the network admin alone) and the toggle in Visitor Analytics'
		// Visitor Sessions header, which sits on a page a blog administrator does have and
		// is therefore mounted under `canManageNetwork()` alone. Reads carry the reach too;
		// neither control is offered on a subsite screen, so an open read would only be a
		// way back to a switch nobody there can throw.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/metric-status',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'metric_status' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_metric_status' ),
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

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/total-visits-views',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'total_page_statistic' ),
					'permission_callback' => $site,
					'args'                => array_merge( self::period_arg(), self::visit_arg() ),
				),
			)
		);

		foreach ( self::DIMENSION_ROUTES as $suffix => $dimension ) {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . '/' . $suffix,
				array(
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => function ( \WP_REST_Request $request ) use ( $dimension ) {
							return $this->dimension_statistic( $dimension, $request );
						},
						'permission_callback' => $site,
						'args'                => array_merge( self::period_arg(), self::visit_arg(), self::items_arg( 5 ) ),
					),
				)
			);
		}

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/map-country',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'map_country' ),
					'permission_callback' => $site,
					'args'                => array_merge( self::period_arg(), self::visit_arg(), self::items_arg( 1000 ) ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/total-country-ips',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'unique_countries_and_ips' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/list-request',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'dimension_totals' ),
					'permission_callback' => $site,
					'args'                => array_merge( self::period_arg(), self::visit_arg(), self::items_arg( 10 ) ),
				),
			)
		);

		// ── RUM beacon reports ────────────────────────────────────────────────────

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/page-load-summary',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'page_load_summary' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/page-load-country-summary',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'page_load_country_summary' ),
					'permission_callback' => $site,
					'args'                => array_merge( self::period_arg(), self::items_arg( 10 ) ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/page-load-statistic-summary',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'page_load_statistic_summary' ),
					'permission_callback' => $site,
					'args'                => array_merge( self::period_arg(), self::items_arg( 10 ) ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/core-web-vitals-all',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'core_web_vitals_all' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		foreach ( self::CWV_DIMENSIONS as $metric => $allowed_dims ) {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . '/core-web-vitals-' . $metric,
				array(
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => function ( \WP_REST_Request $request ) use ( $metric ) {
							return $this->core_web_vitals_by_dim( $metric, $request );
						},
						'permission_callback' => $site,
						'args'                => array_merge(
							self::period_arg(),
							self::items_arg( 10 ),
							self::type_arg( $allowed_dims, $allowed_dims[0] )
						),
					),
				)
			);
		}

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/core-web-vitals-percentiles',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'core_web_vitals_percentiles' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/core-web-vitals-lcp-element',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'core_web_vitals_lcp_element' ),
					'permission_callback' => $site,
					'args'                => array_merge( self::period_arg(), self::items_arg( 10 ) ),
				),
			)
		);
	}

	/**
	 * Read the visitor data-collection consent, from the panel once a zone is bound.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function metric_status( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return rest_ensure_response( $this->service->metric_status() );
	}

	/**
	 * The consent is written upstream once a zone is bound, so the write can fail on
	 * something other than this installation — the error is passed through rather than
	 * answered `200`, or the toggle would keep an optimistic state the panel never stored.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_metric_status( \WP_REST_Request $request ) {
		$result = $this->service->update_metric_status( (bool) $request->get_param( 'status' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Report total visits or page views over the period as a time series.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function total_page_statistic( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->total_page_statistic(
				(string) $request->get_param( 'period' ),
				(bool) $request->get_param( 'isVisitStatistic' )
			)
		);
	}

	/**
	 * Report top-N visits or page views over time for one dimension.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dimension_statistic( string $dimension, \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->dimension_statistic(
				$dimension,
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'items' ),
				(bool) $request->get_param( 'isVisitStatistic' )
			)
		);
	}

	/**
	 * Report per-country visit or page view totals for the map widget.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function map_country( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->map_country(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'items' ),
				(bool) $request->get_param( 'isVisitStatistic' )
			)
		);
	}

	/**
	 * Report the distinct country and IP address counts for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function unique_countries_and_ips( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->unique_countries_and_ips(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Report the combined top-N visit or page view totals per dimension.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dimension_totals( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->dimension_totals(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'items' ),
				(bool) $request->get_param( 'isVisitStatistic' )
			)
		);
	}

	/**
	 * Period arg for the web-analytics routes (30m – 7d).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function period_arg(): array {
		return array(
			'period' => array(
				'type'              => 'string',
				'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
				'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
				'sanitize_callback' => 'sanitize_key',
			),
		);
	}

	/**
	 * `isVisitStatistic` toggle: true → visits (distinct IPs), false → page views.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function visit_arg(): array {
		return array(
			'isVisitStatistic' => array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
		);
	}

	/**
	 * Top-N limit arg.
	 *
	 * @param int $default_items Default number of items.
	 * @return array<string,array<string,mixed>>
	 */
	public static function items_arg( int $default_items ): array {
		return array(
			'items' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 1000,
				'default' => $default_items,
			),
		);
	}

	/**
	 * Grouping-dimension arg for Core Web Vitals breakdown routes.
	 *
	 * @param string[] $allowed             Allowed dimension values.
	 * @param string   $default_dimension   Default dimension.
	 * @return array<string,array<string,mixed>>
	 */
	public static function type_arg( array $allowed, string $default_dimension ): array {
		return array(
			'type' => array(
				'type'              => 'string',
				'enum'              => $allowed,
				'default'           => $default_dimension,
				'sanitize_callback' => 'sanitize_key',
			),
		);
	}

	// ── RUM handler methods ───────────────────────────────────────────────────────

	/**
	 * Report the four page-load timing metrics over the period as a time series.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function page_load_summary( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->rum_service->load_summary( (string) $request->get_param( 'period' ) )
		);
	}

	/**
	 * Report the top-N countries ranked by average page-load time.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function page_load_country_summary( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->rum_service->country_with_avg_load(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'items' )
			)
		);
	}

	/**
	 * Report the top-N dimension values ranked by average page-load time.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function page_load_statistic_summary( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->rum_service->stats_with_avg_load(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'items' )
			)
		);
	}

	/**
	 * Report Core Web Vitals counts bucketed into good, needs improvement and poor.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function core_web_vitals_all( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->rum_service->vitals_aggregate( (string) $request->get_param( 'period' ) )
		);
	}

	/**
	 * Report top-N values of one Core Web Vitals metric broken down by a dimension.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function core_web_vitals_by_dim( string $metric, \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->rum_service->metric_values_by_dim(
				$metric,
				(string) $request->get_param( 'type' ),
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'items' )
			)
		);
	}

	/**
	 * Report the LCP percentile time series for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function core_web_vitals_percentiles( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->rum_service->lcp_percentiles( (string) $request->get_param( 'period' ) )
		);
	}

	/**
	 * Report the top-N LCP element selectors ranked by average LCP value.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function core_web_vitals_lcp_element( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->rum_service->lcp_by_elements(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'items' )
			)
		);
	}
}
