<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Client\CacheConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Caching Overview + Configuration + Cache Rules proxy — thin wrapper around
 * {@see CacheConnection}. No local persistence; the platform owns all
 * cache analytics, the four per-zone cache settings (development mode, sort
 * query row, caching level, browser TTL), and the cache-rules catalogue.
 *
 * Zone resolution + remote-error envelope mirror {@see AICrawlersService}:
 * {@see RemoteZoneService::zone_id()} gates registration, and `fetch_remote()`
 * logs every upstream failure: an unreachable panel (transport, 5xx) becomes
 * null, the panel's own 4xx refusal a `WP_Error` from
 * {@see \Durabl\Plugin\Api\ApiError::from_upstream()}. Every public method
 * returns `array|\WP_Error|null`; the controller maps null → 409 (not registered)
 * or 502 (upstream failed) and returns the refusal as is
 * ({@see \Durabl\Plugin\Api\MapsRemoteResult}).
 *
 * Caching is a subscription feature (the panel serves its routes under
 * premium + zone + `requireFeature(caching)`; the controller enforces the
 * feature key), so the shared tier-gated {@see RemoteZoneService::zone_id()}
 * is exactly right here — it resolves the zone only on a bound, premium
 * install. There is no Free-tier caching path.
 */
class CachingService {

	public const LEVEL_BASIC      = 'basic';
	public const LEVEL_SIMPLIFIED = 'simplified';
	public const LEVEL_AGGRESSIVE = 'aggressive';

	public const LEVELS = array(
		self::LEVEL_BASIC,
		self::LEVEL_SIMPLIFIED,
		self::LEVEL_AGGRESSIVE,
	);

	/**
	 * Lower bound: `0` means "respect existing headers".
	 * Upper bound: 1 year — matches the longest preset on the frontend.
	 */
	public const TTL_MIN = 0;
	public const TTL_MAX = 31536000;

	public const PURGE_TYPE_ALL    = 'all';
	public const PURGE_TYPE_CUSTOM = 'custom';

	public const PURGE_TYPES = array(
		self::PURGE_TYPE_ALL,
		self::PURGE_TYPE_CUSTOM,
	);

	public const PURGE_CONTENT_TYPES = array( 'url', 'hostname', 'prefix' );

	/**
	 * `edge_state` of an Overview statistics answer while the zone is bound and the
	 * edge serves none of the network's sites: the edge has measured nothing, so the
	 * screen keeps its cards in their "Data unavailable" state under a domain setup
	 * notice (as AI Bot Detection does).
	 */
	public const EDGE_NOT_PROXIED = 'not_proxied';

	/** @var CacheConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;
	/** @var LocalPipelineSites */
	private $pipeline_sites;

	public function __construct(
		CacheConnection $platform,
		RemoteZoneService $remote,
		LocalPipelineSites $pipeline_sites
	) {
		$this->platform       = $platform;
		$this->remote         = $remote;
		$this->pipeline_sites = $pipeline_sites;
	}

	/**
	 * Dynamic (uncached) request series for `$period`. A panel that predates the
	 * parameter ignores it and answers its 7-day window.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function dynamic_statistics( string $period ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		if ( $this->edge_serves_none() ) {
			return self::not_proxied();
		}

		return $this->fetch_remote(
			function () use ( $zone_id, $period ): array {
				return $this->platform->get_cache_dynamic_statistics( $zone_id, $period );
			},
			'dynamic-statistics',
			$zone_id,
			$period
		);
	}

	/**
	 * Content-type breakdown for `$period`.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function content_type_statistics( string $period ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		if ( $this->edge_serves_none() ) {
			return self::not_proxied();
		}

		return $this->fetch_remote(
			function () use ( $zone_id, $period ): array {
				return $this->platform->get_cache_content_type_statistics( $zone_id, $period );
			},
			'content-type-statistics',
			$zone_id,
			$period
		);
	}

	/**
	 * Cache performance bundle (totals + per-dimension breakdowns) for
	 * `$period`.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function performance_statistics( string $period ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		if ( $this->edge_serves_none() ) {
			return self::not_proxied();
		}

		return $this->fetch_remote(
			function () use ( $zone_id, $period ): array {
				return $this->platform->get_cache_performance_statistics( $zone_id, $period );
			},
			'performance_statistics',
			$zone_id,
			$period
		);
	}

	/**
	 * Paginated cache-rules list for the bound zone. Returns the standard
	 * `{data, totalCount}` envelope the frontend's AdvanceTable consumes.
	 * An empty `$search` is forwarded as "" and dropped downstream.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}|\WP_Error|null
	 */
	public function list_rules( int $start, int $end, string $search = '' ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		$search = trim( $search );
		return $this->fetch_remote(
			function () use ( $zone_id, $start, $end, $search ): array {
				return $this->platform->list_cache_rules( $zone_id, $start, $end, $search );
			},
			'rules:list',
			$zone_id
		);
	}

	/**
	 * Fetch one cache rule by id.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function get_rule( string $rule_id ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id, $rule_id ): array {
				return $this->platform->get_cache_rule( $zone_id, $rule_id );
			},
			'rules:get',
			$zone_id
		);
	}

	/**
	 * Create a cache rule. Builds the upstream body from controller-validated
	 * `$name`, `$expression`, and `$action_parameters` — `domainId` from the
	 * frontend payload is intentionally dropped (zone is resolved here).
	 *
	 * @param array<string, mixed> $action_parameters
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function create_rule( string $name, string $expression, array $action_parameters ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id, $name, $expression, $action_parameters ): array {
				return $this->platform->create_cache_rule(
					$zone_id,
					$this->build_rule_payload( $name, $expression, $action_parameters )
				);
			},
			'rules:create',
			$zone_id
		);
	}

	/**
	 * Update a cache rule (full replace).
	 *
	 * @param array<string, mixed> $action_parameters
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function update_rule( string $rule_id, string $name, string $expression, array $action_parameters ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id, $rule_id, $name, $expression, $action_parameters ): array {
				return $this->platform->update_cache_rule(
					$zone_id,
					$rule_id,
					$this->build_rule_payload( $name, $expression, $action_parameters )
				);
			},
			'rules:update',
			$zone_id
		);
	}

	/**
	 * Delete a cache rule by id.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function delete_rule( string $rule_id ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id, $rule_id ): array {
				return $this->platform->delete_cache_rule( $zone_id, $rule_id );
			},
			'rules:delete',
			$zone_id
		);
	}

	/**
	 * Toggle a cache rule's enabled flag.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function toggle_rule( string $rule_id, bool $enabled ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id, $rule_id, $enabled ): array {
				return $this->platform->toggle_cache_rule( $zone_id, $rule_id, $enabled );
			},
			'rules:toggle',
			$zone_id
		);
	}

	/**
	 * Shape the rule write-payload sent to the platform. Trims string
	 * fields and forwards `action_parameters` verbatim; we don't enforce
	 * its inner shape here because the panel owns the schema and the
	 * frontend already builds the right shape based on the rule editor.
	 *
	 * @param array<string, mixed> $action_parameters
	 * @return array<string, mixed>
	 */
	private function build_rule_payload( string $name, string $expression, array $action_parameters ): array {
		return array(
			'name'              => trim( $name ),
			'expression'        => trim( $expression ),
			'action_parameters' => $action_parameters,
		);
	}

	/**
	 * Read the Development Mode toggle (bypass cache for fresh dev iteration).
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function get_development_mode() {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id ): array {
				return $this->platform->get_cache_development_mode( $zone_id );
			},
			'development_mode:get',
			$zone_id
		);
	}

	/**
	 * Write the Development Mode toggle.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function set_development_mode( bool $status ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id, $status ): array {
				return $this->platform->set_cache_development_mode( $zone_id, $status );
			},
			'development_mode:put',
			$zone_id
		);
	}

	/**
	 * Read the Sort-Query-Row toggle (canonicalises query-string order so
	 * `?a=1&b=2` and `?b=2&a=1` share one cache entry).
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function get_sort_query_row() {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id ): array {
				return $this->platform->get_cache_sort_query_row( $zone_id );
			},
			'sort_query_row:get',
			$zone_id
		);
	}

	/**
	 * Write the Sort-Query-Row toggle.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function set_sort_query_row( bool $status ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id, $status ): array {
				return $this->platform->set_cache_sort_query_row( $zone_id, $status );
			},
			'sort_query_row:put',
			$zone_id
		);
	}

	/**
	 * Read the current Caching Level (`basic` / `simplified` / `aggressive`).
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function get_level() {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id ): array {
				return $this->platform->get_cache_level( $zone_id );
			},
			'level:get',
			$zone_id
		);
	}

	/**
	 * Invalid values are clamped to `basic` so the platform doesn't 422
	 * over a stray enum drift.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function set_level( string $type ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		if ( ! in_array( $type, self::LEVELS, true ) ) {
			$type = self::LEVEL_BASIC;
		}
		return $this->fetch_remote(
			function () use ( $zone_id, $type ): array {
				return $this->platform->set_cache_level( $zone_id, $type );
			},
			'level:put',
			$zone_id
		);
	}

	/**
	 * Read the Browser Cache TTL (seconds; `0` = respect origin headers).
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function get_browser_ttl() {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		return $this->fetch_remote(
			function () use ( $zone_id ): array {
				return $this->platform->get_cache_browser_ttl( $zone_id );
			},
			'browser_ttl:get',
			$zone_id
		);
	}

	/**
	 * Out-of-range values are clamped to the [0, 31_536_000] window so the
	 * platform doesn't have to defend against absurd TTLs.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function set_browser_ttl( int $value ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}
		$value = max( self::TTL_MIN, min( self::TTL_MAX, $value ) );
		return $this->fetch_remote(
			function () use ( $zone_id, $value ): array {
				return $this->platform->set_cache_browser_ttl( $zone_id, $value );
			},
			'browser_ttl:put',
			$zone_id
		);
	}

	/**
	 * Purge the zone's edge cache.
	 *
	 * Validation:
	 *  - `type=all` is forwarded with empty `content_type` / `content` (the
	 *    platform ignores them in that mode).
	 *  - `type=custom` requires both a valid `content_type` and a non-empty
	 *    `content` list — otherwise we WP_Error 422 here so the upstream
	 *    isn't asked to invalidate an empty set.
	 *
	 * @param string[] $content
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function purge( string $type, string $content_type, array $content ) {
		$zone_id = $this->remote->zone_id();
		if ( null === $zone_id ) {
			return null;
		}

		if ( ! in_array( $type, self::PURGE_TYPES, true ) ) {
			return ApiError::unprocessable(
				'invalid_purge_type',
				__( 'Purge type must be one of: all, custom.', 'durabl' )
			);
		}

		if ( self::PURGE_TYPE_ALL === $type ) {
			$content_type = '';
			$content      = array();
		} else {
			if ( ! in_array( $content_type, self::PURGE_CONTENT_TYPES, true ) ) {
				return ApiError::unprocessable(
					'invalid_purge_content_type',
					__( 'Purge content_type must be one of: url, hostname, prefix', 'durabl' )
				);
			}
			$content = array_values(
				array_filter(
					array_map(
						static function ( $v ) {
							return trim( (string) $v );
						},
						$content
					),
					static function ( string $v ): bool {
						return '' !== $v;
					}
				)
			);
			if ( array() === $content ) {
				return ApiError::unprocessable(
					'invalid_purge_content',
					__( 'Custom purge requires at least one entry to invalidate', 'durabl' )
				);
			}
		}

		return $this->fetch_remote(
			function () use ( $zone_id, $type, $content_type, $content ): array {
				return $this->platform->purge_cache( $zone_id, $type, $content_type, $content );
			},
			'purge',
			$zone_id
		);
	}

	/**
	 * Whether the bound zone's edge serves none of the network's sites — asked of
	 * {@see LocalPipelineSites::edge_serves_none()}, the one model the WAF banner and
	 * AI Bot Detection answer from, never of the serving blog's own proxy state.
	 */
	private function edge_serves_none(): bool {
		return AccessGate::domain_linked() && $this->pipeline_sites->edge_serves_none();
	}

	/**
	 * The Overview statistics answer for a zone the edge serves for no site.
	 *
	 * @return array{edge_state:string}
	 */
	private static function not_proxied(): array {
		return array( 'edge_state' => self::EDGE_NOT_PROXIED );
	}

	/**
	 * Run a platform call inside the shared error-handling envelope, with
	 * structured logging that names which endpoint failed. The panel's 4xx
	 * refusal keeps its status and sentence (`ApiError::from_upstream()`, the
	 * same split as {@see RemoteZoneService::guard()}); a transport failure, a
	 * panel 5xx or any other `Throwable` is null, which the controller answers
	 * as the 502 "could not reach Trafficmind".
	 *
	 * @template T of array
	 * @param callable():T $call
	 * @return T|\WP_Error|null
	 */
	private function fetch_remote( callable $call, string $endpoint, string $zone_id, ?string $period = null ) {
		$context = array(
			'endpoint'  => $endpoint,
			'domain_id' => $zone_id,
		);
		if ( null !== $period ) {
			$context['period'] = $period;
		}

		try {
			return $call();
		} catch ( ApiException $e ) {
			Logger::log_error(
				'Caching: remote call rejected.',
				$context + array(
					'http'    => $e->status,
					'message' => $e->getMessage(),
				)
			);

			if ( ! $e->is_upstream_unavailable() ) {
				return ApiError::from_upstream( $e, 'upstream_failed', null, array( 'action' => $endpoint ) );
			}
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Caching: remote call failed.',
				$context + array(
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
		}

		return null;
	}
}
