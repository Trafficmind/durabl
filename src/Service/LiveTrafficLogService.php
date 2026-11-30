<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\ActionLog\SettingsEvents;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Settings → Live Traffic: how full the shared log is, and emptying it.
 */
class LiveTrafficLogService {

	/** @var RequestLogsService */
	private $logs;

	/** @var ActionLogsService */
	private $audit;

	public function __construct( RequestLogsService $logs, ActionLogsService $audit ) {
		$this->logs  = $logs;
		$this->audit = $audit;
	}

	/**
	 * Entries this network holds against the row limit.
	 *
	 * @return array{used: int, limit: int}|\WP_Error
	 */
	public function usage() {
		$used = $this->logs->count_network_rows();
		if ( null === $used ) {
			return ApiError::internal( 'live_traffic_usage_failed' );
		}

		return array(
			'used'  => $used,
			'limit' => LiveTrafficSettingsService::max_rows(),
		);
	}

	/**
	 * Delete every entry and record it in the audit log.
	 *
	 * @return array{deleted: int, complete: bool, used: int, limit: int}|\WP_Error
	 */
	public function clear() {
		$result = $this->logs->delete_all();
		if ( null === $result ) {
			Logger::log_error( 'The Live Traffic log could not be cleared.' );
			return ApiError::internal( 'live_traffic_clear_failed' );
		}

		$this->audit->add( ActionLogsService::CATEGORY_SETTINGS, SettingsEvents::LIVE_TRAFFIC_CLEARED, 'Live Traffic', array( 'rows' => $result['deleted'] ) );

		return $result + array(
			'used'  => (int) $this->logs->count_network_rows(),
			'limit' => LiveTrafficSettingsService::max_rows(),
		);
	}
}
