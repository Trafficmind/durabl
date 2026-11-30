<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * AI bot-detection endpoints proxied per zone, under
 * `/plugin/v1/zones/{zone_id}/ai/bot-detection/*`: detection settings, blacklist
 * categories (list + bulk status), manual block/challenge actions (list,
 * create, unlock) and the aggregated analytics. ApiException propagates so the
 * controller can map it to a WP_Error / HTTP status.
 */
class BotDetectionConnection extends AbstractConnection {

	/**
	 * Fetch the AI bot-detection settings for the bound zone.
	 * `GET /plugin/v1/zones/{zone}/ai/bot-detection/settings`.
	 *
	 * @return array<string, mixed>
	 */
	public function get_bot_detection_settings( string $zone_id ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'ai', 'bot-detection', 'settings' )
		);
	}

	/**
	 * Replace the AI bot-detection settings for the bound zone.
	 * `PUT /plugin/v1/zones/{zone}/ai/bot-detection/settings`.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	public function update_bot_detection_settings( string $zone_id, array $payload ): array {
		return $this->payload(
			$this->client->put(
				$this->zone_path( $zone_id, 'ai', 'bot-detection', 'settings' ),
				$payload
			)
		);
	}

	/**
	 * List blacklist categories visible for the bound zone. Forwards the
	 * react-admin pagination/filter params (`_start`, `_end`, `type`, `name`)
	 * and unwraps the v2 envelope into `{data, totalCount}` — matches the
	 * contract the paginated tables on the frontend expect.
	 *
	 * @param array<string, scalar> $query
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function list_bot_blacklist_categories( string $zone_id, array $query ): array {
		return $this->get_paginated_list(
			$this->zone_path( $zone_id, 'ai', 'bot-detection', 'blacklist-categories' ),
			$query
		);
	}

	/**
	 * Bulk-toggle the enabled flag for blacklist categories on the bound zone.
	 * `POST /plugin/v1/zones/{zone}/ai/bot-detection/blacklist-categories/status`.
	 *
	 * Platform contract (`AIBotBlacklistCategoryStatusRequest`):
	 *   - `category_ids` — non-empty list of positive integer IDs.
	 *   - `enabled`      — required boolean (pointer on the Go side, so the
	 *                      field must be present in the JSON body).
	 *
	 * @param array<int, int> $category_ids
	 * @return array<string, mixed>
	 */
	public function set_bot_blacklist_categories_status( string $zone_id, array $category_ids, bool $enabled ): array {
		return $this->payload(
			$this->client->post(
				$this->zone_path( $zone_id, 'ai', 'bot-detection', 'blacklist-categories', 'status' ),
				array(
					'category_ids' => array_values( array_map( 'intval', $category_ids ) ),
					'enabled'      => $enabled,
				)
			)
		);
	}

	/**
	 * Paginated list of bot-detection actions for the bound zone.
	 * Fires `GET /plugin/v1/zones/{zone}/ai/bot-detection/actions`.
	 *
	 * Forwards the filter quartet plus the optional date range; pagination
	 * params (`_start` / `_end`) are passed through so the platform can
	 * page when its handler supports it. Returns `{data, totalCount}` via the
	 * shared paginator unwrap.
	 *
	 * @param array<string, scalar> $query
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function list_bot_detection_actions( string $zone_id, array $query ): array {
		return $this->get_paginated_list(
			$this->zone_path( $zone_id, 'ai', 'bot-detection', 'actions' ),
			$query
		);
	}

	/**
	 * Create a manual bot-detection action (block/challenge) on the bound zone.
	 * Fires `POST /plugin/v1/zones/{zone}/ai/bot-detection/actions`.
	 *
	 * Platform contract (`RequestCreateBotDetectionManualAction`):
	 *   - `ip`       — required.
	 *   - `domain`   — required.
	 *   - `action`   — required, one of `challenge|block`.
	 *   - `duration` — required uint, must be > 0 (TTL in seconds).
	 *
	 * @return array<string, mixed>
	 */
	public function create_bot_detection_action( string $zone_id, string $ip, string $domain, string $action, int $duration ): array {
		return $this->payload(
			$this->client->post(
				$this->zone_path( $zone_id, 'ai', 'bot-detection', 'actions' ),
				array(
					'ip'       => $ip,
					'domain'   => $domain,
					'action'   => $action,
					'duration' => $duration,
				)
			)
		);
	}

	/**
	 * Release a previously-applied bot-detection action.
	 * Fires `PUT /plugin/v1/zones/{zone}/ai/bot-detection/actions/{action_id}/unlock`.
	 *
	 * @return array<string, mixed>
	 */
	public function unlock_bot_detection_action( string $zone_id, string $action_id ): array {
		return $this->payload(
			$this->client->put(
				$this->zone_path( $zone_id, 'ai', 'bot-detection', 'actions', rawurlencode( $action_id ), 'unlock' )
			)
		);
	}

	/**
	 * Aggregated bot-detection analytics for the bound zone over `$period`.
	 * Fires `GET /plugin/v1/zones/{zone_id}/ai/bot-detection/analytics?period=…`.
	 *
	 * The platform returns `{ processed_requests, blocked, challenged,
	 * processed_series, blocked_series, challenged_series, score_distribution,
	 * blocked_by_country }` — the controller forwards it verbatim and the
	 * frontend `useBotDetectionAnalytics` projects the fields it needs.
	 * ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function get_bot_detection_analytics( string $zone_id, string $period ): array {
		return $this->zone_get(
			$this->zone_path( $zone_id, 'ai', 'bot-detection', 'analytics' ),
			array( 'period' => $period )
		);
	}
}
