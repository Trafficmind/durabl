<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * OWASP managed-ruleset endpoints proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/waf/owasp-*`. Backs the WAF "WAF Rules" tab for
 * connected sites. Unlike the other WAF connections this is a **hybrid**: the
 * panel owns the per-domain enabled state (`domain_enabled`) and activity, but
 * carries no rule metadata (severity/group/description) — that stays in the
 * plugin's bundled CRS catalogue and is merged in by the service. So this class
 * only surfaces the per-domain state + activity; enrichment happens upstream.
 *
 * OWASP rule ids are integers (900000–999999), so there is no hex/UUID
 * translation. Enforcement action, mode (`off|log|block`) and paranoia (1–4)
 * values already match the plugin's, so settings pass through unchanged.
 *
 * ApiException propagates so the service can surface an error — on reads and
 * writes alike, never local data.
 */
class OwaspConnection extends AbstractConnection {

	/**
	 * Per-domain rule state + 24h activity, merged from two panel calls
	 * (`owasp-rules` for `domain_enabled`, `owasp-rules/activity-stats` for the
	 * counts). This is the authoritative rule set for a connected site (it
	 * includes edge rules the local catalogue may not have); `description`/`score`
	 * are carried so the service can render rules with no local metadata, and the
	 * service overlays the richer local metadata (group/severity) where it exists.
	 *
	 * @return array<int, array{rule_id: int, enabled: bool, events_24h: int, description: string, score: int}>
	 */
	public function list_rules( string $zone_id ): array {
		$response = $this->client->get( $this->zone_path( $zone_id, 'waf', 'owasp-rules' ) );
		$rules    = $response['payload']['resource'] ?? array();
		if ( ! is_array( $rules ) || array() === $rules ) {
			return array();
		}

		$ids = array();
		foreach ( $rules as $rule ) {
			if ( isset( $rule['rule_id'] ) ) {
				$ids[] = (int) $rule['rule_id'];
			}
		}

		$events = $this->activity_stats( $zone_id, $ids );

		return array_map(
			static function ( array $rule ) use ( $events ): array {
				$id = (int) ( $rule['rule_id'] ?? 0 );
				return array(
					'rule_id'     => $id,
					'enabled'     => ! empty( $rule['domain_enabled'] ),
					'events_24h'  => $events[ $id ] ?? 0,
					'description' => (string) ( $rule['description'] ?? '' ),
					'score'       => (int) ( $rule['score'] ?? 0 ),
				);
			},
			$rules
		);
	}

	/**
	 * Per-rule 24h hit counts keyed by rule id.
	 * Fires `POST .../waf/owasp-rules/activity-stats` with `{ rule_ids }`.
	 *
	 * @param array<int, int> $rule_ids
	 * @return array<int, int>
	 */
	private function activity_stats( string $zone_id, array $rule_ids ): array {
		if ( array() === $rule_ids ) {
			return array();
		}

		$response = $this->client->post(
			$this->zone_path( $zone_id, 'waf', 'owasp-rules', 'activity-stats' ),
			array( 'rule_ids' => array_values( $rule_ids ) )
		);

		$counts = array();
		foreach ( $response['payload']['resource'] ?? array() as $row ) {
			if ( isset( $row['rule_id'] ) ) {
				$counts[ (int) $row['rule_id'] ] = (int) ( $row['count'] ?? 0 );
			}
		}

		return $counts;
	}

	/**
	 * Force-enable the given rules for the zone.
	 * Fires `POST .../waf/owasp-rules/enable` with `{ rule_ids }`.
	 *
	 * @param array<int, int> $rule_ids
	 */
	public function enable_rules( string $zone_id, array $rule_ids ): void {
		$this->client->post(
			$this->zone_path( $zone_id, 'waf', 'owasp-rules', 'enable' ),
			array( 'rule_ids' => array_values( array_map( 'intval', $rule_ids ) ) )
		);
	}

	/**
	 * Force-disable the given rules for the zone.
	 * Fires `POST .../waf/owasp-rules/disable` with `{ rule_ids }`.
	 *
	 * @param array<int, int> $rule_ids
	 */
	public function disable_rules( string $zone_id, array $rule_ids ): void {
		$this->client->post(
			$this->zone_path( $zone_id, 'waf', 'owasp-rules', 'disable' ),
			array( 'rule_ids' => array_values( array_map( 'intval', $rule_ids ) ) )
		);
	}

	/**
	 * The zone's OWASP settings (`{ mode, paranoia_level, anomaly_threshold }`).
	 * Fires `GET .../waf/owasp-settings`.
	 *
	 * @param int|null $timeout Seconds; a caller on an interactive page passes a short one.
	 * @return array<string, mixed>
	 */
	public function get_settings( string $zone_id, ?int $timeout = null ): array {
		$path     = $this->zone_path( $zone_id, 'waf', 'owasp-settings' );
		$response = null === $timeout
			? $this->client->get( $path )
			: $this->client->request( 'GET', $path, null, array(), true, $timeout );

		return $this->resource( $response );
	}

	/**
	 * Update the zone's OWASP settings.
	 * Fires `PUT .../waf/owasp-settings` with `{ mode, paranoia_level, anomaly_threshold }`.
	 *
	 * @param array<string, mixed> $data
	 */
	public function update_settings( string $zone_id, array $data ): void {
		$this->client->put(
			$this->zone_path( $zone_id, 'waf', 'owasp-settings' ),
			array(
				'mode'              => (string) ( $data['mode'] ?? 'off' ),
				'paranoia_level'    => (int) ( $data['paranoia_level'] ?? 1 ),
				'anomaly_threshold' => (int) ( $data['anomaly_threshold'] ?? 5 ),
			)
		);
	}
}
