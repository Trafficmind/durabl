<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Client\BotDetectionConnection;
use Durabl\Plugin\Client\DomainConnection;
use Durabl\Plugin\Tools\Analytics\DateHelper;
use Durabl\Plugin\Tools\Ip\AsnResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Thin proxy over {@see BotDetectionConnection} for the AI Bot Detection screens.
 *
 * Covers three areas, all backed by the platform (no local persistence — the
 * platform is the source of truth):
 *  - Analytics: aggregated bot-detection analytics for the bound zone.
 *  - Logs / Actions: paginated bot-detection actions, manual block/challenge,
 *    unlock and zone-domain lookup. Every remote method goes through the
 *    shared {@see RemoteZoneService} gate and degrades to null on
 *    "not registered" or an unreachable panel, and to a `WP_Error` on the
 *    panel's own 4xx refusal; the controller maps null → 409 (not registered)
 *    or 502 (upstream failed) and returns the refusal as is
 *    ({@see \Durabl\Plugin\Api\MapsRemoteResult}).
 *  - Settings / Categories: per-zone client settings (mode, scoring rule,
 *    module weights) and the blacklist category catalog. Values are shaped into
 *    the JSON contract expected by the platform; its v2 envelope is unwrapped
 *    so controllers see plain dictionaries / lists.
 */
class AiBotDetectionService {

	private const VALID_ACTION_TYPES    = array( 'challenge', 'block', 'allow', 'rate_limit' );
	private const VALID_STATUSES        = array( 'active', 'expired', 'deleted' );
	private const VALID_ACTIONS         = array( 'challenge', 'block' );
	private const VALID_SCORING_ACTIONS = array( 'challenge', 'block', 'rate_limit' );
	private const VALID_MODES           = array( 'disabled', 'default', 'custom' );

	// The two listings of the bot detection log: the access rules the detector (or
	// an operator) created, and the detections that never became one. They
	// live in different stores upstream, so exactly one answers a request.
	private const LIST_MODE_ACTIONS = 'actions';
	private const LIST_MODE_LOGS    = 'logs';
	private const VALID_LIST_MODES  = array( self::LIST_MODE_ACTIONS, self::LIST_MODE_LOGS );

	/**
	 * `edge_state` of the analytics answer while the zone is bound and the edge
	 * serves none of the network's sites: there is nothing for the edge to have
	 * measured, so the screen keeps its chart cards in their "Data unavailable"
	 * state under a domain setup notice ({@see self::analytics()}).
	 */
	public const EDGE_NOT_PROXIED = 'not_proxied';

	// Score is the only column either listing sorts on.
	private const VALID_SORT_FIELDS = array( 'score' );

	/** @var BotDetectionConnection */
	private $connection;
	/** @var DomainConnection */
	private $domain;
	/** @var RemoteZoneService */
	private $remote;
	/** @var LocalPipelineSites */
	private $pipeline_sites;

	public function __construct(
		BotDetectionConnection $connection,
		DomainConnection $domain,
		RemoteZoneService $remote,
		LocalPipelineSites $pipeline_sites
	) {
		$this->connection     = $connection;
		$this->domain         = $domain;
		$this->remote         = $remote;
		$this->pipeline_sites = $pipeline_sites;
	}

	/**
	 * Aggregated bot-detection analytics for the bound zone over `$period`.
	 * Returns null when the site is not registered with the platform or the
	 * panel could not be reached, and the panel's 4xx refusal as a `WP_Error`.
	 *
	 * **A bound zone the edge serves for no site answers `edge_state: not_proxied`**,
	 * without asking the panel: the edge only measures requests that reach it, so
	 * its zeros there read as "no traffic" over a site that has traffic (TM-2909).
	 * The question is the network's — the page is the network admin's — so it is
	 * asked of {@see LocalPipelineSites::edge_serves_none()} — the one model the WAF
	 * banner, the dashboard score and the status strip answer from, read so that a
	 * network too large to walk keeps its figures — and never of the serving blog's
	 * {@see AccessGate::domain_proxied()} or of
	 * {@see RemoteZoneService::analytics_zone_id()}, which in the network admin names
	 * the zone from the moment it is bound. An answer, not a null: a null on a bound
	 * zone is what {@see \Durabl\Plugin\Api\MapsRemoteResult::response_or_error()}
	 * reports as an unreachable panel (502).
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function analytics( string $period ) {
		if ( AccessGate::domain_linked() && $this->pipeline_sites->edge_serves_none() ) {
			return array( 'edge_state' => self::EDGE_NOT_PROXIED );
		}

		return $this->remote->fetch(
			'analytics',
			function ( string $zone_id ) use ( $period ) {
				return $this->connection->get_bot_detection_analytics( $zone_id, $period );
			}
		);
	}

	/**
	 * One page of the bot detection log for the bound zone — the access rules
	 * (`mode: actions`) or the detections that never became a rule (`mode: logs`).
	 *
	 * `_start` / `_end` mirror the react-admin pagination convention; the
	 * filters and the optional date range are pass-through after the controller
	 * validated them. Empty filters are dropped before forwarding so the Go-side
	 * `omitempty` validators don't reject the request over literal empty strings.
	 *
	 * @param array<string, mixed> $filters mode, domain, action_type, status, ip,
	 *                                      date_from, date_to, score_from,
	 *                                      score_to, sort, order
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}|\WP_Error|null
	 */
	public function list_actions( int $start, int $end, array $filters ) {
		$query = array(
			'_start' => max( 0, $start ),
			'_end'   => max( $start + 1, $end ),
		);

		$mode = (string) ( $filters['mode'] ?? self::LIST_MODE_ACTIONS );
		if ( ! in_array( $mode, self::VALID_LIST_MODES, true ) ) {
			$mode = self::LIST_MODE_ACTIONS;
		}
		// Absent means actions upstream, so only the other mode is worth sending.
		$is_logs = self::LIST_MODE_LOGS === $mode;
		if ( $is_logs ) {
			$query['mode'] = $mode;
		}

		if ( ! empty( $filters['domain'] ) ) {
			$query['domain'] = (string) $filters['domain'];
		}
		// A log row is a detection, not a rule: it has no applied action and
		// no lifecycle, so upstream ignores both filters in that mode.
		if ( ! $is_logs ) {
			if ( ! empty( $filters['action_type'] ) ) {
				$query['action_type'] = (string) $filters['action_type'];
			}
			if ( ! empty( $filters['status'] ) ) {
				$query['status'] = (string) $filters['status'];
			}
		}
		if ( ! empty( $filters['ip'] ) ) {
			$query['ip'] = (string) $filters['ip'];
		}

		$from = empty( $filters['date_from'] ) ? null : DateHelper::to_rfc3339( (string) $filters['date_from'], false );
		if ( null !== $from ) {
			$query['date_from'] = $from;
		}
		$to = empty( $filters['date_to'] ) ? null : DateHelper::to_rfc3339( (string) $filters['date_to'], true );
		if ( null !== $to ) {
			$query['date_to'] = $to;
		}

		$query += $this->score_bounds( $filters );
		$query += $this->list_order( $filters );

		$response = $this->remote->fetch(
			'actions:list',
			function ( string $zone_id ) use ( $query ) {
				return $this->connection->list_bot_detection_actions( $zone_id, $query );
			}
		);

		return $this->with_asn_organizations( $response );
	}

	/**
	 * Name the provider behind each row's ASN. The panel sends the number only;
	 * the organization comes from the local DB-IP ASN database, when it is
	 * installed and the GeoIP consent is granted — otherwise the row simply has
	 * no `asn_organization`. Set only when the database resolves the *same* ASN
	 * the panel recorded, so a stale database never names another network.
	 *
	 * @param mixed $response What {@see RemoteZoneService::fetch()} returned.
	 * @return mixed The same value, its rows enriched when it is a page.
	 */
	private function with_asn_organizations( $response ) {
		if ( ! is_array( $response ) || ! isset( $response['data'] ) || ! is_array( $response['data'] ) ) {
			return $response;
		}

		foreach ( $response['data'] as $index => $row ) {
			$asn = is_array( $row ) ? (int) ( $row['asn'] ?? 0 ) : 0;
			$ip  = is_array( $row ) ? (string) ( $row['ip_address'] ?? '' ) : '';
			if ( $asn <= 0 || '' === $ip ) {
				continue;
			}

			$found = $this->asn_for( $ip );
			if ( $found['asn'] === $asn && '' !== $found['organization'] ) {
				$response['data'][ $index ]['asn_organization'] = $found['organization'];
			}
		}

		return $response;
	}

	/**
	 * Seam over the static resolver so a test can stand in for the database.
	 *
	 * @return array{asn:int, organization:string}
	 */
	protected function asn_for( string $ip ): array {
		return AsnResolver::asn_for( $ip );
	}

	/**
	 * The `score_from` / `score_to` query pair, clamped to 0-100.
	 *
	 * A bound the user left blank is omitted, never sent as 0: upstream parses
	 * `score_to=0` as "at most 0", which hides every detection.
	 *
	 * @param array<string, mixed> $filters
	 * @return array<string, float>
	 */
	private function score_bounds( array $filters ): array {
		$bounds = array();

		foreach ( array( 'score_from', 'score_to' ) as $bound ) {
			$value = $filters[ $bound ] ?? null;
			if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
				continue;
			}

			$bounds[ $bound ] = max( 0.0, min( 100.0, (float) $value ) );
		}

		return $bounds;
	}

	/**
	 * The `_sort` / `_order` query pair. An unsortable (or absent) field leaves
	 * both out so the listing keeps its newest-first default upstream.
	 *
	 * @param array<string, mixed> $filters
	 * @return array<string, string>
	 */
	private function list_order( array $filters ): array {
		$sort = (string) ( $filters['sort'] ?? '' );
		if ( ! in_array( $sort, self::VALID_SORT_FIELDS, true ) ) {
			return array();
		}

		$order = strtolower( (string) ( $filters['order'] ?? '' ) );

		return array(
			'_sort'  => $sort,
			'_order' => 'asc' === $order ? 'asc' : 'desc',
		);
	}

	/**
	 * Create a manual block/challenge action for `$ip` on `$domain`.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function create_action( string $ip, string $domain, string $action, int $duration ) {
		if ( ! in_array( $action, self::VALID_ACTIONS, true ) ) {
			$action = 'block';
		}

		return $this->remote->fetch(
			'actions:create',
			function ( string $zone_id ) use ( $ip, $domain, $action, $duration ) {
				return $this->connection->create_bot_detection_action(
					$zone_id,
					trim( $ip ),
					trim( $domain ),
					$action,
					max( 1, $duration )
				);
			}
		);
	}

	/**
	 * Zone-level domain info used by the Logs page to populate (and lock) the
	 * `Domain` filter. Returns null when the site is not bound to the admin
	 * panel or the panel could not be reached, and the panel's 4xx refusal as
	 * a `WP_Error` — same contract as the action methods so the controller can
	 * disambiguate.
	 *
	 * Shape: `{ name: string }` — the page only displays the name; other
	 * zone fields are intentionally dropped so the wire stays minimal.
	 *
	 * @return array{name: string}|\WP_Error|null
	 */
	public function get_domain() {
		$zone = $this->remote->fetch(
			'zone:get',
			function ( string $zone_id ) {
				return $this->domain->get_zone( $zone_id );
			}
		);
		if ( ! is_array( $zone ) ) {
			return $zone;
		}

		return array(
			'name' => (string) ( $zone['name'] ?? '' ),
		);
	}

	/**
	 * Release a previously-applied action by id. `$action_id` is passed
	 * through as a string so we don't lose precision / shape on UUID / ULID
	 * style IDs — the platform parses the path segment itself.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function unlock_action( string $action_id ) {
		return $this->remote->fetch(
			'actions:unlock',
			function ( string $zone_id ) use ( $action_id ) {
				return $this->connection->unlock_bot_detection_action( $zone_id, $action_id );
			}
		);
	}

	/**
	 * Per-zone client settings: mode, scoring rule, module weights. Returns
	 * null when the site is not registered with the platform or the panel
	 * could not be reached, and the panel's 4xx refusal as a `WP_Error`.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function get_settings() {
		return $this->remote->fetch(
			'settings:get',
			function ( string $zone_id ) {
				return $this->connection->get_bot_detection_settings( $zone_id );
			}
		);
	}

	/**
	 * Replace the per-zone client settings. The payload is built from REST
	 * params after validation/sanitization in the controller — this layer
	 * just normalizes types for the platform contract.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function update_settings( array $input ) {
		$mode = (string) ( $input['mode'] ?? 'default' );
		if ( ! in_array( $mode, self::VALID_MODES, true ) ) {
			$mode = 'default';
		}

		$rule_input = is_array( $input['scoring_rule'] ?? null ) ? $input['scoring_rule'] : array();
		$action     = (string) ( $rule_input['action'] ?? 'challenge' );
		if ( ! in_array( $action, self::VALID_SCORING_ACTIONS, true ) ) {
			$action = 'challenge';
		}

		$payload = array(
			'mode'         => $mode,
			'scoring_rule' => array(
				'threshold'              => (int) ( $rule_input['threshold'] ?? 60 ),
				'action'                 => $action,
				'duration'               => (int) ( $rule_input['duration'] ?? 1800 ),
				'enabled'                => (bool) ( $rule_input['enabled'] ?? false ),
				// 0 means the platform's default limit.
				'rate_limit_threshold'   => (int) ( $rule_input['rate_limit_threshold'] ?? 0 ),
				'rate_limit_interval_ms' => (int) ( $rule_input['rate_limit_interval_ms'] ?? 0 ),
			),
			'modules'      => $this->normalize_modules( $input['modules'] ?? array() ),
		);

		return $this->remote->fetch(
			'settings:put',
			function ( string $zone_id ) use ( $payload ) {
				return $this->connection->update_bot_detection_settings( $zone_id, $payload );
			}
		);
	}

	/**
	 * Blacklist categories for the Categories tab. `_start` / `_end` mirror the
	 * react-admin pagination convention used by the platform paginator;
	 * `type` and `name` are pass-through filters.
	 *
	 * Returns `{data, totalCount}` — same shape the frontend paginated tables
	 * already consume for crawler endpoints — null when the site is not
	 * registered with the platform or the panel could not be reached, or the
	 * panel's 4xx refusal as a `WP_Error`.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}|\WP_Error|null
	 */
	public function list_blacklist_categories( int $start, int $end, ?string $type, ?string $name ) {
		$query = array(
			'_start' => max( 0, $start ),
			'_end'   => max( $start + 1, $end ),
		);

		if ( null !== $type && '' !== $type ) {
			$query['type'] = $type;
		}
		if ( null !== $name && '' !== $name ) {
			$query['name'] = $name;
		}

		return $this->remote->fetch(
			'blacklist-categories:list',
			function ( string $zone_id ) use ( $query ) {
				return $this->connection->list_bot_blacklist_categories( $zone_id, $query );
			}
		);
	}

	/**
	 * Bulk-toggle the enabled flag for blacklist categories on the bound zone.
	 * Drops non-positive IDs before forwarding so the platform
	 * (`validate:"dive,gt=0"`) doesn't 422 the whole batch over one bad value.
	 *
	 * @param array<int, mixed> $category_ids
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function set_blacklist_categories_status( array $category_ids, bool $enabled ) {
		$ids = array_values(
			array_filter(
				array_map( 'intval', $category_ids ),
				static function ( int $id ): bool {
					return $id > 0;
				}
			)
		);

		return $this->remote->fetch(
			'blacklist-categories:status',
			function ( string $zone_id ) use ( $ids, $enabled ) {
				return $this->connection->set_bot_blacklist_categories_status( $zone_id, $ids, $enabled );
			}
		);
	}

	/**
	 * Action-type enum for the controller schema.
	 *
	 * @return array<int, string>
	 */
	public static function action_type_options(): array {
		return self::VALID_ACTION_TYPES;
	}

	/**
	 * Status enum for the controller schema.
	 *
	 * @return array<int, string>
	 */
	public static function status_options(): array {
		return self::VALID_STATUSES;
	}

	/**
	 * Listing-mode enum for the controller schema.
	 *
	 * @return array<int, string>
	 */
	public static function list_mode_options(): array {
		return self::VALID_LIST_MODES;
	}

	/**
	 * Sortable-column enum for the controller schema.
	 *
	 * @return array<int, string>
	 */
	public static function sort_field_options(): array {
		return self::VALID_SORT_FIELDS;
	}

	/**
	 * Manual-action enum for the controller schema.
	 *
	 * @return array<int, string>
	 */
	public static function manual_action_options(): array {
		return self::VALID_ACTIONS;
	}

	/**
	 * Coerce each module entry into the shape the platform validator
	 * expects: `code` (string), `enabled` (bool), `weight` (int 1-10) and an
	 * optional `use_custom_rules` boolean only for the coraza module.
	 *
	 * @param mixed $modules
	 * @return array<int, array<string, mixed>>
	 */
	private function normalize_modules( $modules ): array {
		if ( ! is_array( $modules ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $modules as $module ) {
			if ( ! is_array( $module ) || empty( $module['code'] ) ) {
				continue;
			}

			$entry = array(
				'code'    => (string) $module['code'],
				'enabled' => (bool) ( $module['enabled'] ?? false ),
				'weight'  => max( 1, min( 10, (int) ( $module['weight'] ?? 1 ) ) ),
			);

			if ( 'coraza' === $entry['code'] && array_key_exists( 'use_custom_rules', $module ) ) {
				$entry['use_custom_rules'] = (bool) $module['use_custom_rules'];
			}

			$normalized[] = $entry;
		}

		return $normalized;
	}
}
