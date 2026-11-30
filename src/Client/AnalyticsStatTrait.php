<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Shared path helper for the per-group analytics connections (Traffic, Security,
 * Web). Thin sugar over {@see AbstractConnection::zone_get()} that builds the
 * `/zones/{zone_id}/analytics/{group}/{suffix}` path; query keys match the
 * Go-side request structs verbatim.
 */
trait AnalyticsStatTrait {

	/**
	 * GET a zone analytics endpoint under `/analytics/{group}/{suffix}`.
	 *
	 * @param array<string, mixed> $query
	 * @return array<mixed> An object or a list, as the endpoint answers.
	 */
	protected function analytics_stat( string $zone_id, string $group, string $suffix, array $query = array() ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'analytics', $group, $suffix ),
			$query
		);
	}
}
