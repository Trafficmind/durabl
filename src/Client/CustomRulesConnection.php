<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Model\CustomRule;
use Durabl\Plugin\Tools\Expression\ExpressionTranslator;

defined( 'ABSPATH' ) || exit;

/**
 * Custom firewall rules proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/waf/custom-rules*`. Backs the WAF "Custom Rules" tab
 * for connected sites; the platform is the source of truth (writes fan out
 * to the edge). ApiException propagates so the service can surface an error —
 * on reads and writes alike, never local data.
 *
 * Three contract translations vs. the local wire shape:
 *  - `action`: the panel uses `challenge|nginx_ban|allow`; the plugin/UI uses
 *    `challenge|block|allow`. `block` maps to `nginx_ban` (web-server ban) in
 *    both directions.
 *  - id: the panel returns dashed UUIDs; the plugin/UI (and its REST route
 *    regex `[0-9a-f]{32}`) use 32-hex. Dashes are stripped on read; on write
 *    the plugin's 32-hex id is accepted by the panel's uuid.Parse as-is.
 *  - `expression`: the UI speaks Wireshark-style; the panel speaks expr-lang.
 *    {@see ExpressionTranslator} converts on write (to_remote) and read
 *    (to_local) so each side gets a grammar it can parse.
 */
class CustomRulesConnection extends AbstractConnection {

	use WafRuleMappingTrait;

	/** @var ExpressionTranslator */
	private $translator;

	public function __construct( ApiClient $client, ?ExpressionTranslator $translator = null ) {
		parent::__construct( $client );
		$this->translator = $translator ?? new ExpressionTranslator();
	}

	/**
	 * List the zone's custom rules. Translates the plugin's page/per_page into
	 * the panel's refine `_start/_end` window and returns the local list wire
	 * shape `{ data, total, pages, page, per_page }`.
	 *
	 * @param array<string, mixed> $filters `search` / `action` (local values).
	 * @param bool                 $strict  Throw on a malformed listing instead of answering an empty one.
	 * @return array{data: array<int, CustomRule>, total: int, pages: int, page: int, per_page: int}
	 */
	public function list_custom_rules( string $zone_id, array $filters, int $page, int $per_page, bool $strict = false ): array {
		$query = array(
			'search' => $filters['search'] ?? null,
			'_start' => ( $page - 1 ) * $per_page,
			'_end'   => $page * $per_page,
		);

		if ( ! empty( $filters['action'] ) ) {
			$query['action'] = $this->map_action_to_remote( $filters['action'] ) ?? $filters['action'];
		}

		$result = $this->get_paginated_list(
			$this->zone_path( $zone_id, 'waf', 'custom-rules' ),
			$query,
			$strict
		);

		$this->warn_on_unknown_actions( $result['data'], 'action' );

		$total = $result['totalCount'];

		return array(
			'data'     => array_map(
				function ( array $row ) {
					return CustomRule::from_row( $this->map_in( $row ) );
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
	 * Create a custom rule. Fires `POST .../waf/custom-rules`.
	 *
	 * @param array<string, mixed> $data Local fields (`name`, `action`, `expression`).
	 * @return array<string, mixed> The created rule as a `from_row`-shaped row.
	 */
	public function create_custom_rule( string $zone_id, array $data ): array {
		$response = $this->client->post(
			$this->zone_path( $zone_id, 'waf', 'custom-rules' ),
			$this->map_out( $data )
		);

		return $this->map_in( $this->resource( $response ) );
	}

	/**
	 * Update a custom rule. Fires `PUT .../waf/custom-rules/{id}`.
	 *
	 * @param array<string, mixed> $data Local fields (`name`, `action`, `expression`).
	 * @return array<string, mixed> The updated rule in the local wire shape.
	 */
	public function update_custom_rule( string $zone_id, string $id, array $data ): array {
		$response = $this->client->put(
			$this->zone_path( $zone_id, 'waf', 'custom-rules', $id ),
			$this->map_out( $data )
		);

		return $this->map_in( $this->resource( $response ) );
	}

	/**
	 * Delete a custom rule. Fires `DELETE .../waf/custom-rules/{id}`.
	 */
	public function delete_custom_rule( string $zone_id, string $id ): void {
		$this->client->delete( $this->zone_path( $zone_id, 'waf', 'custom-rules', $id ) );
	}

	/**
	 * Enable/disable a custom rule. Fires `PATCH .../waf/custom-rules/{id}/toggle`.
	 *
	 * @return array<string, mixed> The updated rule in the local wire shape.
	 */
	public function toggle_custom_rule( string $zone_id, string $id, bool $enabled ): array {
		$response = $this->client->patch(
			$this->zone_path( $zone_id, 'waf', 'custom-rules', $id, 'toggle' ),
			array( 'enabled' => $enabled )
		);

		return $this->map_in( $this->resource( $response ) );
	}

	/**
	 * Per-rule 24h activity buckets for the given rules, in the local
	 * `CustomRulesLogsRepository::stats_last_hours()` wire shape
	 * `[{ rule_id, stats: [{ period, value }] }]`. Fires
	 * `POST .../waf/custom-rules/activity-stats` with `{ ids }`. Rule ids are
	 * normalized to 32-hex so they match the list rows the UI renders against.
	 *
	 * @param array<int, string> $ids 32-hex rule ids.
	 * @return array<int, array{rule_id: string, stats: array<int, array{period: string, value: int}>}>
	 */
	public function activity_stats( string $zone_id, array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		$response = $this->client->post(
			$this->zone_path( $zone_id, 'waf', 'custom-rules', 'activity-stats' ),
			array( 'ids' => array_values( array_map( array( $this, 'to_dashed' ), $ids ) ) )
		);

		$out = array();
		foreach ( $this->resource( $response ) as $row ) {
			$stats = array();
			foreach ( $row['stats'] ?? array() as $point ) {
				$stats[] = array(
					'period' => (string) ( $point['period'] ?? '' ),
					'value'  => (int) ( $point['value'] ?? 0 ),
				);
			}
			$out[] = array(
				'rule_id' => $this->normalize_id( (string) ( $row['rule_id'] ?? '' ) ),
				'stats'   => $stats,
			);
		}

		return $out;
	}

	/**
	 * Panel rule → local wire row (the shape {@see \Durabl\Plugin\Model\CustomRule::from_row()} expects).
	 *
	 * @param array<string, mixed> $rule
	 * @return array<string, mixed>
	 */
	private function map_in( array $rule ): array {
		$created = (string) ( $rule['created_at'] ?? '' );
		$action  = (string) ( $rule['action'] ?? '' );

		return array(
			'id'         => $this->normalize_id( (string) ( $rule['id'] ?? '' ) ),
			'name'       => (string) ( $rule['name'] ?? '' ),
			'action'     => $this->map_ban_action_from_remote( $action ) ?? $action,
			'enabled'    => ! empty( $rule['enabled'] ),
			'expression' => $this->translator->to_local( (string) ( $rule['expression'] ?? '' ) ),
			'created_at' => $created,
			'updated_at' => $created,
		);
	}

	/**
	 * Local create/update payload → panel `RequestCustomRule` body.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function map_out( array $data ): array {
		$body = array(
			'name'       => (string) ( $data['name'] ?? '' ),
			'action'     => $this->map_action_to_remote( (string) ( $data['action'] ?? '' ) ) ?? 'nginx_ban',
			'expression' => $this->translator->to_remote( (string) ( $data['expression'] ?? '' ) ),
		);

		// WAF-export idempotency key (local rule UUID); absent for UI-driven creates.
		if ( ! empty( $data['client_ref'] ) ) {
			$body['client_ref'] = (string) $data['client_ref'];
		}

		return $body;
	}
}
