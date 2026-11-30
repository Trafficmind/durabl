<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Service\TrafficAnalyticsService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

class TrafficAnalyticsController extends RestController {

	/** @var TrafficAnalyticsService */
	private $service;

	public function __construct( TrafficAnalyticsService $service ) {
		parent::__construct();
		$this->rest_base = 'analytics';
		$this->service   = $service;
	}

	public function register_routes(): void {
		$site = $this->require_all();

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/traffic/volume-by-country',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'volume_by_country' ),
					'permission_callback' => $site,
					'args'                => array_merge(
						self::period_arg(),
						self::metric_arg(),
						array(
							'limit' => array(
								'type'    => 'integer',
								'minimum' => 0,
								'maximum' => 250,
								'default' => 0,
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/traffic/request',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'requests_over_time' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/traffic/responses-size',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'response_size_over_time' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/traffic/unique-user',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'unique_users_over_time' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/traffic/unique-users-total',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'unique_users_total' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/traffic/over-time',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'traffic_over_time' ),
					'permission_callback' => $site,
					'args'                => array_merge(
						self::period_arg(),
						self::metric_arg(),
						array(
							'source' => array(
								'type'              => 'string',
								'enum'              => TrafficAnalyticsService::OVER_TIME_SOURCES,
								'default'           => 'all',
								'sanitize_callback' => 'sanitize_key',
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/traffic/volume-by-source',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'source_totals' ),
					'permission_callback' => $site,
					'args'                => array_merge(
						self::period_arg(),
						self::metric_arg()
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/traffic/online',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'online' ),
					'permission_callback' => $site,
				),
			)
		);
	}

	/**
	 * Return the request volume grouped by country for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function volume_by_country( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->volume_by_country(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'limit' ),
				(string) $request->get_param( 'metric' )
			)
		);
	}

	/**
	 * Return the request count per interval for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function requests_over_time( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->requests_over_time(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the response bytes per interval for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function response_size_over_time( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->response_size_over_time(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the distinct IP count per interval for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function unique_users_over_time( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->unique_users_over_time(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the distinct visitors of the window and of the window before it.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function unique_users_total( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->unique_users_total(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the over-time traffic series and source breakdown for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function traffic_over_time( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->traffic_over_time(
				(string) $request->get_param( 'period' ),
				(string) $request->get_param( 'metric' ),
				(string) $request->get_param( 'source' )
			)
		);
	}

	/**
	 * Return the top-N totals per traffic source for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function source_totals( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->source_totals(
				(string) $request->get_param( 'period' ),
				(string) $request->get_param( 'metric' )
			)
		);
	}

	/**
	 * Return the real-time snapshot of online visitors and active paths.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function online() {
		return rest_ensure_response( $this->service->online() );
	}

	/**
	 * Period arg for traffic analytics routes (30m – 7d).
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
	 * Metric arg for traffic routes. Accepts all defined metrics so the UI can request
	 * any metric; unsupported metrics resolve to empty data.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function metric_arg(): array {
		return array(
			'metric' => array(
				'type'              => 'string',
				'enum'              => TrafficAnalyticsService::TRAFFIC_METRICS,
				'default'           => 'requests',
				'sanitize_callback' => 'sanitize_key',
			),
		);
	}
}
