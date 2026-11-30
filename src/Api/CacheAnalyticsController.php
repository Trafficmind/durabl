<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Service\CacheAnalyticsService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

class CacheAnalyticsController extends RestController {

	/** @var CacheAnalyticsService */
	private $service;

	public function __construct( CacheAnalyticsService $service ) {
		$this->service = $service;
		parent::__construct();
		$this->rest_base = 'analytics';
	}

	public function register_routes(): void {
		$site = $this->require_all( AccessGate::require_feature_or_local( FeaturesState::CACHING ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/cache/responses-size',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'responses_size' ),
					'permission_callback' => $site,
					'args'                => array(
						'period' => array(
							'type'              => 'string',
							'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
							'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);
	}

	/**
	 * Return the response size statistics for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function responses_size( \WP_REST_Request $request ) {
		return rest_ensure_response(
			$this->service->response_size_statistics(
				(string) $request->get_param( 'period' )
			)
		);
	}
}
