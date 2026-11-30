<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Service\SecurityAnalyticsService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

class SecurityAnalyticsController extends RestController {

	/** @var SecurityAnalyticsService */
	private $service;

	public function __construct( SecurityAnalyticsService $service ) {
		parent::__construct();
		$this->rest_base = 'analytics';
		$this->service   = $service;
	}

	public function register_routes(): void {
		$site = $this->require_all();
		// The event list carries each request's URI, query and match evidence; its
		// screens (WAF → Events, the Dashboard) are the network administrator's.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/traffic',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'traffic' ),
					'permission_callback' => $site,
					'args'                => array_merge(
						self::period_arg(),
						array(
							'source' => array(
								'type'              => 'string',
								'enum'              => SecurityAnalyticsService::valid_sources(),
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
			'/' . $this->rest_base . '/security/threats-types',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'threats_by_type' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/threats-by-country',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'threats_by_country' ),
					'permission_callback' => $site,
					'args'                => array_merge( self::period_arg(), self::limit_arg() ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/threats-by-browser',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'threats_by_browser' ),
					'permission_callback' => $site,
					'args'                => array_merge( self::period_arg(), self::limit_arg() ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/threats-top',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'top_threats' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/attack-analytics',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'attack_analytics' ),
					'permission_callback' => $site,
					'args'                => self::period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/events/events-statistics-by-action',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'events_by_action' ),
					'permission_callback' => $site,
					'args'                => self::event_period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/events/events-statistics-totals',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'events_totals' ),
					'permission_callback' => $site,
					'args'                => self::event_period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/events/events-statistics-by-service',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'events_by_service' ),
					'permission_callback' => $site,
					'args'                => self::event_period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/events/events-statistics-summary',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'events_summary' ),
					'permission_callback' => $site,
					'args'                => array_merge(
						self::event_period_arg(),
						array(
							'source' => array(
								'type'              => 'string',
								'enum'              => SecurityAnalyticsService::valid_event_summary_sources(),
								'default'           => 'geoip2_data_country_code',
								'sanitize_callback' => 'sanitize_key',
							),
						)
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/events/events-statistics-source',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'events_by_source' ),
					'permission_callback' => $site,
					'args'                => self::event_period_arg(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/security/events/events-statistics',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'events' ),
					'permission_callback' => $network,
					'args'                => $this->events_args(),
				),
			)
		);
	}

	/**
	 * Return the security traffic overview or source breakdown for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function traffic( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->traffic(
				(string) $request->get_param( 'period' ),
				(string) $request->get_param( 'source' )
			)
		);
	}

	/**
	 * Return the threats per WAF source type and time bucket for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function threats_by_type( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->threats_by_type(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the threats grouped by country for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function threats_by_country( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->threats_by_country(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'limit' )
			)
		);
	}

	/**
	 * Return the threats grouped by browser for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function threats_by_browser( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->threats_by_browser(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'limit' )
			)
		);
	}

	/**
	 * Return the top threat statistics for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function top_threats( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->top_threats(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the OWASP anomaly-score distribution per interval for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function attack_analytics( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->attack_analytics(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the block and challenge counts per interval for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function events_by_action( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->events_by_action(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the blocked, challenged and allowed requests of the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function events_totals( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->events_totals(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the WAF event totals by verdict for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function events_by_service( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->events_by_service(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * Return the top events summary by the selected dimension for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function events_summary( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->events_summary(
				(string) $request->get_param( 'period' ),
				(string) $request->get_param( 'source' )
			)
		);
	}

	/**
	 * Return the top WAF event sources across dimensions for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function events_by_source( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->events_by_source(
				(string) $request->get_param( 'period' )
			)
		);
	}

	/**
	 * List the sampled WAF event logs, filtered and paginated.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function events( \WP_REST_Request $request ) {
		$filters = array_filter(
			array(
				'ip'            => $request->get_param( 'ip' ),
				'country'       => $request->get_param( 'country' ),
				'system_type'   => $request->get_param( 'service' ),
				'action'        => $request->get_param( 'action' ),
				'owasp_rule_id' => $request->get_param( 'owasp_rule_id' ),
				'since'         => $request->get_param( 'date_from' ),
				'until'         => $request->get_param( 'date_to' ),
			),
			static function ( $value ): bool {
				return null !== $value && '' !== $value;
			}
		);

		return rest_ensure_response(
			$this->service->events(
				$filters,
				max( 1, (int) $request->get_param( 'page' ) ),
				(int) $request->get_param( 'per_page' )
			)
		);
	}

	/**
	 * Period arg for security analytics routes (30m – 7d).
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
	 * Optional row-cap arg for security/threats-by-country. Omitted (or 0)
	 * means unlimited — the historic, unbounded behavior.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function limit_arg(): array {
		return array(
			'limit' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 250,
			),
		);
	}

	/**
	 * Period arg for Security Events routes, including the 30-day UI option.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function event_period_arg(): array {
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
	 * Args for the sampled security events list.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function events_args(): array {
		return array(
			'page'          => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page'      => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 25,
			),
			'ip'            => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'country'       => array(
				'type'              => 'string',
				'maxLength'         => 2,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'service'       => array(
				'type' => 'string',
				'enum' => RequestLogType::SYSTEM_TYPES,
			),
			'action'        => array(
				'type' => 'string',
				'enum' => array( 'block', 'challenge', 'log' ),
			),
			'owasp_rule_id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'date_from'     => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'date_to'       => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}
}
