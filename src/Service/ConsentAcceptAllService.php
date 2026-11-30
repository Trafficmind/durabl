<?php

namespace Durabl\Plugin\Service;

defined( 'ABSPATH' ) || exit;

class ConsentAcceptAllService {

	/** @var ConsentService */
	private $consents;

	/** @var WebAnalyticsService */
	private $analytics;

	public function __construct( ConsentService $consents, WebAnalyticsService $analytics ) {
		$this->consents  = $consents;
		$this->analytics = $analytics;
	}

	/**
	 * Grant every consent through the service that owns its value.
	 *
	 * @return array<string, array{granted: bool, granted_at: string|null, granted_by: int|null, source: string|null}>|\WP_Error
	 */
	public function accept_all() {
		$metric = $this->analytics->update_metric_status( true );
		if ( is_wp_error( $metric ) ) {
			return $metric;
		}

		foreach ( ConsentService::WRITABLE_AGREEMENTS as $agreement ) {
			$this->consents->set( $agreement, true );
		}

		return $this->consents->get();
	}
}
