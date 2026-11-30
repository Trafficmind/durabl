<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Model\AccessRule;

defined( 'ABSPATH' ) || exit;

/**
 * IP/country access rules proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/waf/access-rules*`. Backs the WAF "Advanced" tab for
 * connected sites; the platform is the source of truth (writes fan out to the
 * edge). ApiException propagates so the service can surface an error — on
 * reads and writes alike, never local data.
 *
 * The client DTO already speaks the plugin's vocabulary — `configuration_type`
 * (`ips`/`countries`) and write `action` (`block`/`challenge`/`allow`) map 1:1.
 * Two translations remain: the panel stores/reads the enforcement action as an
 * internal key (`nginx_ban` → UI `block`), and returns dashed
 * UUIDs (→ plugin 32-hex). Access rules have no update and no remote expiry —
 * `expires_at` is dropped on write (a follow-up).
 */
class AccessRulesConnection extends AbstractConnection {

	use WafRuleMappingTrait;

	/**
	 * List the domain's access rules (the panel scopes to the resolved domain
	 * server-side). Returns the local list wire shape.
	 *
	 * @param array<string, mixed> $filters `search` / `action` / `source` / `config_type`.
	 * @param bool                 $strict  Throw on a malformed listing instead of answering an empty one.
	 * @return array{data: array<int, AccessRule>, total: int, pages: int, page: int, per_page: int}
	 */
	public function list_access_rules( string $zone_id, array $filters, int $page, int $per_page, bool $strict = false ): array {
		$query = array(
			'search' => $filters['search'] ?? null,
			'source' => $filters['source'] ?? null,
			'type'   => $filters['config_type'] ?? null,
			'_start' => ( $page - 1 ) * $per_page,
			'_end'   => $page * $per_page,
		);

		if ( ! empty( $filters['action'] ) ) {
			$query['action'] = $this->map_action_to_remote( $filters['action'] ) ?? $filters['action'];
		}

		$result = $this->get_paginated_list(
			$this->zone_path( $zone_id, 'waf', 'access-rules' ),
			$query,
			$strict
		);

		$this->warn_on_unknown_actions( $result['data'], 'action' );

		$total = $result['totalCount'];

		return array(
			'data'     => array_map(
				function ( array $row ) {
					return AccessRule::from_row( $this->map_in( $row ) );
				},
				$result['data']
			),
			'total'    => $total,
			'pages'    => (int) ceil( $total / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Create an access rule. Fires `POST .../waf/access-rules`.
	 *
	 * @param array<string, mixed> $data Local fields (`config_type`, `value`, `action`, `notes`).
	 * @return array<string, mixed> The created rule as a `from_row`-shaped row.
	 */
	public function create_access_rule( string $zone_id, array $data ): array {
		$body = array(
			'configuration_type'  => (string) ( $data['config_type'] ?? '' ),
			'configuration_value' => (string) ( $data['value'] ?? '' ),
			'action'              => (string) ( $data['action'] ?? '' ),
			'notes'               => (string) ( $data['notes'] ?? '' ),
		);

		// WAF-export idempotency key (local rule UUID); absent for UI-driven creates.
		if ( ! empty( $data['client_ref'] ) ) {
			$body['client_ref'] = (string) $data['client_ref'];
		}

		$response = $this->client->post(
			$this->zone_path( $zone_id, 'waf', 'access-rules' ),
			$body
		);

		return $this->map_in( $this->resource( $response ) );
	}

	/**
	 * Delete (soft) an access rule. Fires `DELETE .../waf/access-rules/{id}`.
	 */
	public function delete_access_rule( string $zone_id, string $id ): void {
		$this->client->delete( $this->zone_path( $zone_id, 'waf', 'access-rules', $id ) );
	}

	/**
	 * Recent enforcement history for a given access rule.
	 * Fires `GET .../waf/access-rules/{id}/last-actions`; the panel wraps the
	 * list in the v2 `payload.resource` envelope. Returns the same per-row shape
	 * the local `last_actions()` produces so the "Last actions" table renders
	 * identically for connected and unbound sites — the panel already sends
	 * `action_details` as a JSON string (what the table's `JSON.parse` expects).
	 * `rule_action` is the panel's internal enforcement key, translated the same
	 * way as `map_in()`'s `action`.
	 *
	 * @param string $zone_id The resolved zone id.
	 * @param string $id      32-hex access rule id.
	 * @return array<int, array<string, string>>
	 */
	public function get_last_rule_actions( string $zone_id, string $id ): array {
		$rows = $this->resource(
			$this->client->get( $this->zone_path( $zone_id, 'waf', 'access-rules', $id, 'last-actions' ) )
		);
		$this->warn_on_unknown_actions( $rows, 'rule_action' );

		return array_map(
			function ( array $row ) {
				$rule_action = (string) ( $row['rule_action'] ?? '' );

				return array(
					'event_action'   => (string) ( $row['event_action'] ?? '' ),
					'rule_action'    => $this->map_ban_action_from_remote( $rule_action ) ?? $rule_action,
					'action_time'    => (string) ( $row['action_time'] ?? '' ),
					'source_value'   => (string) ( $row['source_value'] ?? '' ),
					'action_details' => (string) ( $row['action_details'] ?? '' ),
				);
			},
			array_values( array_filter( $rows, 'is_array' ) )
		);
	}

	/**
	 * Panel rule → local wire row ({@see \Durabl\Plugin\Model\AccessRule::from_row()} shape;
	 * `trigger_details` is a JSON string there).
	 *
	 * @param array<string, mixed> $rule
	 * @return array<string, mixed>
	 */
	private function map_in( array $rule ): array {
		$created = (string) ( $rule['created_at'] ?? '' );
		$action  = (string) ( $rule['action'] ?? '' );
		$trigger = is_array( $rule['trigger_details'] ?? null ) ? $rule['trigger_details'] : array();

		return array(
			'id'              => $this->normalize_id( (string) ( $rule['id'] ?? '' ) ),
			'action'          => $this->map_ban_action_from_remote( $action ) ?? $action,
			'config_type'     => (string) ( $rule['configuration_type'] ?? '' ),
			'value'           => (string) ( $rule['configuration_value'] ?? '' ),
			'source'          => (string) ( $rule['source'] ?? 'manual' ),
			'trigger_details' => array() === $trigger ? null : wp_json_encode( $trigger ),
			'notes'           => isset( $rule['notes'] ) ? (string) $rule['notes'] : null,
			'expires_at'      => null,
			'created_at'      => $created,
			'updated_at'      => $created,
			'country_code'    => isset( $rule['country_code'] ) && '' !== $rule['country_code'] ? (string) $rule['country_code'] : null,
			'allowed_systems' => is_array( $rule['allowed_systems'] ?? null ) ? $rule['allowed_systems'] : array(),
		);
	}
}
