<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Model\RateLimit;
use Durabl\Plugin\Tools\Expression\ExpressionTranslator;

defined( 'ABSPATH' ) || exit;

/**
 * Rate-limit rules proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/waf/rate-limits*`. Backs the WAF "Rate Limiting" tab
 * for connected sites; the platform is the source of truth (writes fan out
 * to the edge). ApiException propagates so the service can surface an error —
 * on reads and writes alike, never local data.
 *
 * Contract translations vs. the local wire shape:
 *  - durations: the plugin/UI uses discrete string options
 *    (`threshold_interval` e.g. `10s`, `action_duration` e.g. `10m`); the panel
 *    uses integers (`threshold_interval_ms`, `action_duration_seconds`). Values
 *    are parsed on write and **snapped to the nearest UI option** on read so the
 *    edit dropdowns preselect.
 *  - `threshold_action`: UI `block|challenge`; panel `nginx_ban|challenge`
 *    ({@see WafRuleMappingTrait}).
 *  - `expression`: the UI speaks Wireshark-style, the panel expr-lang, so
 *    {@see ExpressionTranslator} converts on write (`to_remote`) / read
 *    (`to_local`) — same as CustomRulesConnection. The panel stores it in
 *    `target_value` and exposes it back as `expression`; null for domain/links.
 *  - id: panel dashed UUID → plugin 32-hex (route regex `[0-9a-f]{32}`).
 */
class RateLimitsConnection extends AbstractConnection {

	use WafRuleMappingTrait;

	/** @var ExpressionTranslator */
	private $translator;

	public function __construct( ApiClient $client, ?ExpressionTranslator $translator = null ) {
		parent::__construct( $client );
		$this->translator = $translator ?? new ExpressionTranslator();
	}

	/** UI `threshold_interval` option → milliseconds. Mirrors `requestsIntervalTimeOptions`. */
	private const INTERVAL_MS = array(
		'100ms' => 100,
		'500ms' => 500,
		'1s'    => 1000,
		'5s'    => 5000,
		'10s'   => 10000,
		'30s'   => 30000,
		'1m'    => 60000,
	);

	/** UI `action_duration` option → seconds. Mirrors `actionTimeOptions`. */
	private const DURATION_SECONDS = array(
		'5m'  => 300,
		'10m' => 600,
		'15m' => 900,
		'30m' => 1800,
		'1h'  => 3600,
		'4h'  => 14400,
		'12h' => 43200,
		'24h' => 86400,
	);

	/**
	 * List the zone's rate-limit rules, translating page/per_page into the
	 * panel's `_start/_end` window. Returns the local list wire shape.
	 *
	 * @param array<string, mixed> $filters `search` / `action` (local values).
	 * @param bool                 $strict  Throw on a malformed listing instead of answering an empty one.
	 * @return array{data: array<int, RateLimit>, total: int, pages: int, page: int, per_page: int}
	 */
	public function list_rate_limits( string $zone_id, array $filters, int $page, int $per_page, bool $strict = false ): array {
		$query = array(
			'search' => $filters['search'] ?? null,
			'_start' => ( $page - 1 ) * $per_page,
			'_end'   => $page * $per_page,
		);

		if ( ! empty( $filters['action'] ) ) {
			$query['action'] = $this->map_action_to_remote( $filters['action'] ) ?? $filters['action'];
		}

		$result = $this->get_paginated_list(
			$this->zone_path( $zone_id, 'waf', 'rate-limits' ),
			$query,
			$strict
		);

		$this->warn_on_unknown_actions( $result['data'], 'threshold_action' );

		$total = $result['totalCount'];

		return array(
			'data'     => array_map(
				function ( array $row ) {
					return RateLimit::from_row( $this->map_in( $row ) );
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
	 * Create a rate-limit rule. Fires `POST .../waf/rate-limits`.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed> The created rule as a `from_row`-shaped row.
	 */
	public function create_rate_limit( string $zone_id, array $data ): array {
		$response = $this->client->post(
			$this->zone_path( $zone_id, 'waf', 'rate-limits' ),
			$this->map_out( $data )
		);

		return $this->map_in( $this->resource( $response ) );
	}

	/**
	 * Update a rate-limit rule. Fires `PUT .../waf/rate-limits/{id}`.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed> The updated rule in the local wire shape.
	 */
	public function update_rate_limit( string $zone_id, string $id, array $data ): array {
		$response = $this->client->put(
			$this->zone_path( $zone_id, 'waf', 'rate-limits', $id ),
			$this->map_out( $data )
		);

		return $this->map_in( $this->resource( $response ) );
	}

	/**
	 * Delete a rate-limit rule. Fires `DELETE .../waf/rate-limits/{id}`.
	 */
	public function delete_rate_limit( string $zone_id, string $id ): void {
		$this->client->delete( $this->zone_path( $zone_id, 'waf', 'rate-limits', $id ) );
	}

	/**
	 * Enable/disable a rate-limit rule. Fires `PATCH .../waf/rate-limits/{id}/toggle`.
	 *
	 * @return array<string, mixed> The updated rule in the local wire shape.
	 */
	public function toggle_rate_limit( string $zone_id, string $id, bool $enabled ): array {
		$response = $this->client->patch(
			$this->zone_path( $zone_id, 'waf', 'rate-limits', $id, 'toggle' ),
			array( 'enabled' => $enabled )
		);

		return $this->map_in( $this->resource( $response ) );
	}

	/**
	 * Per-rule 24h block/challenge activity for the given rules.
	 * Fires `POST .../waf/rate-limits/activity-stats` with `{ ids }`.
	 *
	 * The panel keys activity on the edge's `matched_rules`, which is the
	 * **dashed** rule UUID provisioned over Kafka — so the 32-hex plugin ids are
	 * sent dashed and the echoed `rule_id` is mapped back to 32-hex to match the
	 * ids the list already exposes. Returns the frontend list shape
	 * ([{ rule_id, stats: [{ period, value }] }]).
	 *
	 * @param array<int, string> $hex_ids 32-hex rule ids.
	 * @return array<int, array{rule_id: string, stats: array<int, array{period: string, value: int}>}>
	 */
	public function activity_stats( string $zone_id, array $hex_ids ): array {
		if ( array() === $hex_ids ) {
			return array();
		}

		$response = $this->client->post(
			$this->zone_path( $zone_id, 'waf', 'rate-limits', 'activity-stats' ),
			array( 'ids' => array_values( array_map( array( $this, 'to_dashed' ), $hex_ids ) ) )
		);

		$out = array();
		foreach ( $this->resource( $response ) as $row ) {
			$rule_id = $this->normalize_id( (string) ( $row['rule_id'] ?? '' ) );
			if ( '' === $rule_id ) {
				continue;
			}

			$stats = array();
			foreach ( $row['stats'] ?? array() as $point ) {
				$stats[] = array(
					'period' => (string) ( $point['period'] ?? '' ),
					'value'  => (int) ( $point['value'] ?? 0 ),
				);
			}

			$out[] = array(
				'rule_id' => $rule_id,
				'stats'   => $stats,
			);
		}

		return $out;
	}

	/**
	 * Panel rule → local wire row ({@see \Durabl\Plugin\Model\RateLimit::from_row()} shape;
	 * `content_types` is a JSON string there).
	 *
	 * @param array<string, mixed> $rule
	 * @return array<string, mixed>
	 */
	private function map_in( array $rule ): array {
		$updated          = (string) ( $rule['updated_at'] ?? '' );
		$content_types    = is_array( $rule['content_types'] ?? null ) ? $rule['content_types'] : array();
		$threshold_action = (string) ( $rule['threshold_action'] ?? '' );

		return array(
			'id'                 => $this->normalize_id( (string) ( $rule['id'] ?? '' ) ),
			'name'               => (string) ( $rule['name'] ?? '' ),
			'scope_type'         => (string) ( $rule['scope_type'] ?? '' ),
			'threshold'          => (int) ( $rule['threshold'] ?? 0 ),
			'threshold_interval' => $this->snap( (int) ( $rule['threshold_interval_ms'] ?? 0 ), self::INTERVAL_MS ),
			'threshold_action'   => $this->map_ban_action_from_remote( $threshold_action ) ?? $threshold_action,
			'action_duration'    => $this->snap( (int) ( $rule['action_duration_seconds'] ?? 0 ), self::DURATION_SECONDS ),
			'content_types'      => wp_json_encode( array_values( $content_types ) ),
			'expression'         => isset( $rule['expression'] ) ? $this->translator->to_local( (string) $rule['expression'] ) : null,
			'enabled'            => ! empty( $rule['enabled'] ),
			'created_at'         => $updated,
			'updated_at'         => $updated,
		);
	}

	/**
	 * Local create/update payload → panel `RequestZoneRateLimit` body.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	private function map_out( array $data ): array {
		$scope = (string) ( $data['scope_type'] ?? 'domain' );

		$body = array(
			'name'                    => (string) ( $data['name'] ?? '' ),
			'action'                  => $this->map_action_to_remote( (string) ( $data['threshold_action'] ?? '' ) ) ?? 'nginx_ban',
			'scope_type'              => $scope,
			'threshold'               => (int) ( $data['threshold'] ?? 0 ),
			'threshold_interval_ms'   => self::INTERVAL_MS[ $data['threshold_interval'] ?? '' ] ?? 10000,
			'action_duration_seconds' => self::DURATION_SECONDS[ $data['action_duration'] ?? '' ] ?? 600,
			'content_types'           => array_values( (array) ( $data['content_types'] ?? array() ) ),
		);

		if ( 'expression' === $scope ) {
			$body['expression'] = $this->translator->to_remote( (string) ( $data['expression'] ?? '' ) );
		}

		// WAF-export idempotency key (local rule UUID); absent for UI-driven creates.
		if ( ! empty( $data['client_ref'] ) ) {
			$body['client_ref'] = (string) $data['client_ref'];
		}

		return $body;
	}

	/**
	 * Nearest UI option label for a panel numeric value.
	 *
	 * @param array<string, int> $options
	 */
	private function snap( int $value, array $options ): string {
		$best      = '';
		$best_diff = PHP_INT_MAX;
		foreach ( $options as $label => $num ) {
			$diff = abs( $num - $value );
			if ( $diff < $best_diff ) {
				$best_diff = $diff;
				$best      = $label;
			}
		}

		return $best;
	}
}
