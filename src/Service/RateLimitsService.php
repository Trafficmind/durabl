<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\RateLimitsConnection;
use Durabl\Plugin\Model\RateLimit;
use Durabl\Plugin\Repository\RateLimitsRepository;
use Durabl\Plugin\Tools\Expression\ExpressionValidator;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Rate-limit rules. Local by default; when the site is connected the list is
 * read from the platform and mutations are written there (the panel owns the
 * rules and enforces them at the edge), and each successful write is applied to
 * the local copy too ({@see WafLocalMirror}). An upstream failure is a `WP_Error`
 * on reads and writes alike, never a phantom local rule.
 * `stats_last_24h()` also reads remote when connected (per-rule activity from
 * the panel, the local hit table otherwise), both branches normalised to the
 * one list shape the Events column reads — served bare, with no `data` envelope,
 * unlike {@see CustomRulesService::stats_last_hours()}, which wraps its list to
 * carry `hours` beside it. There is deliberately no by-id read — the SPA edits a
 * rule from the row it already holds in the list — so the seam has nothing to
 * cover there. See {@see CustomRulesService} for the shared rationale.
 */
class RateLimitsService {

	use ResolvesRemoteOrLocal;

	/** Every field of the panel's rule body, which its `PUT` replaces as a whole. */
	private const RULE_FIELDS = array( 'name', 'scope_type', 'threshold', 'threshold_interval', 'threshold_action', 'action_duration', 'content_types', 'expression' );

	/** @var RateLimitsRepository */
	private $repository;
	/** @var ExpressionValidator */
	private $validator;
	/** @var WafLocalMirror */
	private $mirror;
	/** @var RateLimitsConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;

	public function __construct(
		RateLimitsRepository $repository,
		ExpressionValidator $validator,
		WafLocalMirror $mirror,
		RateLimitsConnection $platform,
		RemoteZoneService $remote
	) {
		$this->repository = $repository;
		$this->validator  = $validator;
		$this->mirror     = $mirror;
		$this->platform   = $platform;
		$this->remote     = $remote;
	}

	/**
	 * Return per-rule activity statistics for the last 24 hours.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function stats_last_24h() {
		return $this->remote_or_local(
			'rate-limits:stats',
			function ( string $zone ) {
				return $this->stats_remote( $zone );
			},
			function () {
				return $this->stats_local();
			}
		);
	}

	/**
	 * Local 24h activity in the same wire shape {@see stats_remote()} returns,
	 * reshaped from the repository's `{ rule_id: [{ hour, count }] }` grouping.
	 * Both branches answer the one Events column, so the shape is the service's
	 * to reconcile — handing the repository's map through unchanged left the
	 * column with a list it could not read and every rule showing a flat
	 * sparkline. Hours arrive as naked UTC (`YYYY-MM-DDTHH:00:00`, the column is
	 * stored UTC), so the `Z` is what stops the browser reading them as local
	 * time.
	 *
	 * @return array<int, array{rule_id: string, stats: array<int, array{period: string, value: int}>}>
	 */
	private function stats_local(): array {
		$out = array();
		foreach ( $this->repository->stats_auto_bans_last_24h() as $rule_id => $hourly ) {
			$stats = array();
			foreach ( $hourly as $point ) {
				$stats[] = array(
					'period' => (string) $point['hour'] . 'Z',
					'value'  => (int) $point['count'],
				);
			}

			$out[] = array(
				'rule_id' => (string) $rule_id,
				'stats'   => $stats,
			);
		}

		return $out;
	}

	/**
	 * Remote 24h activity for the zone's rate-limit rules. The panel's
	 * activity-stats endpoint requires explicit rule ids, so the rule set is
	 * fetched first (one page is plenty — a zone has a handful of rate limits)
	 * and its ids drive the stats query. Returns the frontend list shape
	 * ([{ rule_id, stats: [{ period, value }] }]); empty when the zone has no
	 * rules. An upstream failure reaches the caller as a `WP_Error`
	 * ({@see ResolvesRemoteOrLocal}).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function stats_remote( string $zone ): array {
		$rules = $this->platform->list_rate_limits( $zone, array(), 1, 100 )['data'];
		$ids   = array_map(
			static function ( RateLimit $rule ) {
				return $rule->id;
			},
			$rules
		);

		return array() === $ids ? array() : $this->platform->activity_stats( $zone, $ids );
	}

	/**
	 * List one page of rate limit rules from the panel or the local rule set.
	 *
	 * @param array<string, mixed> $filters
	 * @return array{data: array<int, RateLimit>, total: int, pages: int, page: int, per_page: int}|\WP_Error
	 */
	public function list( array $filters, int $page, int $per_page ) {
		return $this->remote_or_local(
			'rate-limits:list',
			function ( string $zone ) use ( $filters, $page, $per_page ) {
				$result         = $this->platform->list_rate_limits( $zone, $filters, $page, $per_page );
				$result['data'] = $this->mirror->flag_edge_only( $result['data'] );

				return $result;
			},
			function () use ( $filters, $page, $per_page ) {
				return $this->list_local( $filters, $page, $per_page );
			}
		);
	}

	/**
	 * Validate the expression and create a rate limit rule upstream or locally.
	 *
	 * @param array<string, mixed> $data
	 * @return RateLimit|\WP_Error
	 */
	public function create( array $data ) {
		$error = $this->validate_expression( $data );
		if ( null !== $error ) {
			return $error;
		}

		return $this->remote_write_or_local(
			'rate-limits:create',
			function ( string $zone ) use ( $data ) {
				$rule = RateLimit::from_row( $this->platform->create_rate_limit( $zone, $data ) );

				// The panel always creates zone rate limits disabled; the plugin
				// UI creates them enabled (schema default). Honor the caller's
				// intended state so remote matches local behaviour.
				if ( ! empty( $data['enabled'] ) && ! $rule->enabled ) {
					$rule = RateLimit::from_row( $this->platform->toggle_rate_limit( $zone, $rule->id, true ) );
				}

				$this->mirror->rate_limit( $rule );

				return $rule;
			},
			function () use ( $data ) {
				return $this->create_local( $data );
			}
		);
	}

	/**
	 * Validate the changes and update a rate limit rule upstream or locally.
	 *
	 * @param array<string, mixed> $fields
	 * @return RateLimit|\WP_Error
	 */
	public function update( string $hex, array $fields ) {
		$error = $this->validate_expression( $fields );
		if ( null !== $error ) {
			return $error;
		}

		return $this->remote_write_or_local(
			'rate-limits:update',
			function ( string $zone ) use ( $hex, $fields ) {
				return $this->update_remote( $zone, $hex, $fields );
			},
			function () use ( $hex, $fields ) {
				// An update that enables the rule and keeps its stored expression is the
				// toggle by another route, and is refused the same way — judged on the
				// scope the update leaves, since naming `expression` again changes nothing.
				$error = ! empty( $fields['enabled'] ) && ! array_key_exists( 'expression', $fields )
					? $this->refuse_enabling( $hex, isset( $fields['scope_type'] ) ? (string) $fields['scope_type'] : null )
					: null;
				if ( null !== $error ) {
					return $error;
				}

				return $this->update_local( $hex, $fields );
			}
		);
	}

	/**
	 * Update a rate limit in the bound zone. The panel's `PUT` replaces the rule and
	 * takes no `enabled`, so a partial update is completed from the zone's current
	 * rule — sent as it is, the fields it left out would reach the panel as their
	 * defaults (a whole-site scope, a zero threshold) — and a change of the switch
	 * goes through the toggle route after it.
	 *
	 * @param array<string, mixed> $fields
	 * @return RateLimit|\WP_Error
	 */
	private function update_remote( string $zone, string $hex, array $fields ) {
		$body = $fields;
		if ( array() !== array_diff( self::RULE_FIELDS, array_keys( $fields ) ) ) {
			$current = $this->zone_rule( $zone, $hex );
			if ( null === $current ) {
				return $this->not_found_error();
			}
			foreach ( self::RULE_FIELDS as $key ) {
				if ( ! array_key_exists( $key, $body ) ) {
					$body[ $key ] = $current->$key;
				}
			}
		}

		$rule = RateLimit::from_row( $this->platform->update_rate_limit( $zone, $hex, $body ) );
		$this->mirror->rate_limit( $rule );

		if ( array_key_exists( 'enabled', $fields ) && (bool) $fields['enabled'] !== (bool) $rule->enabled ) {
			$rule = RateLimit::from_row( $this->platform->toggle_rate_limit( $zone, $hex, (bool) $fields['enabled'] ) );
			$this->mirror->rate_limit( $rule );
		}

		return $rule;
	}

	/**
	 * The zone's rate limit by id, read from the zone listing (the panel serves no
	 * single rule), or null.
	 */
	private function zone_rule( string $zone, string $hex ): ?RateLimit {
		foreach ( $this->mirror->cloud_rate_limits( $zone ) as $rule ) {
			if ( 0 === strcasecmp( (string) $rule->id, $hex ) ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * One page of rate limit rules from the local table.
	 *
	 * @param array<string, mixed> $filters
	 * @return array{data: array<int, RateLimit>, total: int, pages: int, page: int, per_page: int}
	 */
	private function list_local( array $filters, int $page, int $per_page ): array {
		$result = $this->repository->find_all( $filters, $page, $per_page );
		foreach ( $result['data'] as $rule ) {
			$rule->unsupported = $this->mirror->rate_limit_edge_only( $rule );
		}

		return array(
			'data'     => $result['data'],
			'total'    => $result['total'],
			'pages'    => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Create a rate limit rule in the local table.
	 *
	 * @param array<string, mixed> $data
	 * @return RateLimit|\WP_Error
	 */
	private function create_local( array $data ) {
		$rule = $this->repository->create( $data );
		if ( null === $rule ) {
			Logger::log_error( 'Failed to create rate limit rule.' );
			return $this->db_error();
		}
		Logger::log_info( 'Rate limit rule created', array( 'scope_type' => $data['scope_type'] ?? '' ) );
		return $rule;
	}

	/**
	 * Update an existing rate limit rule in the local table.
	 *
	 * @param array<string, mixed> $fields
	 * @return RateLimit|\WP_Error
	 */
	private function update_local( string $hex, array $fields ) {
		if ( null === $this->repository->find( $hex ) ) {
			return $this->not_found_error();
		}

		$rule = $this->repository->update( $hex, $fields );
		if ( null === $rule ) {
			Logger::log_error( 'Failed to update rate limit rule.', array( 'id' => $hex ) );
			return $this->db_error();
		}
		Logger::log_info( 'Rate limit rule updated.', array( 'id' => $hex ) );
		return $rule;
	}

	/**
	 * Expression is mandatory only when scope_type=expression; on every
	 * other scope we still reject a non-empty value if it can't be compiled,
	 * so a curl request can't poison the row.
	 *
	 * @param array<string, mixed> $data
	 */
	private function validate_expression( array $data ): ?\WP_Error {
		if ( ! array_key_exists( 'expression', $data ) ) {
			return null;
		}
		$expression = (string) $data['expression'];
		$scope      = $data['scope_type'] ?? null;

		if ( '' === trim( $expression ) ) {
			if ( 'expression' === $scope ) {
				return ApiError::validation(
					'invalid_expression',
					__( 'Expression is required when scope_type is "expression"', 'durabl' )
				);
			}
			return null;
		}

		return $this->validator->as_wp_error( $expression );
	}

	public function delete( string $hex ): ?\WP_Error {
		return $this->remote_write_or_local(
			'rate-limits:delete',
			function ( string $zone ) use ( $hex ) {
				$this->platform->delete_rate_limit( $zone, $hex );
				$this->mirror->forget_rate_limit( $hex );
				return null;
			},
			function () use ( $hex ) {
				return $this->delete_local( $hex );
			}
		);
	}

	/**
	 * Enable or disable a rate limit rule upstream or locally.
	 *
	 * @return RateLimit|\WP_Error
	 */
	public function set_enabled( string $hex, bool $enabled ) {
		return $this->remote_write_or_local(
			'rate-limits:toggle',
			function ( string $zone ) use ( $hex, $enabled ) {
				$rule = RateLimit::from_row( $this->platform->toggle_rate_limit( $zone, $hex, $enabled ) );
				$this->mirror->rate_limit( $rule );

				return $rule;
			},
			function () use ( $hex, $enabled ) {
				$error = $enabled ? $this->refuse_enabling( $hex ) : null;
				if ( null !== $error ) {
					return $error;
				}

				return $this->update_local( $hex, array( 'enabled' => $enabled ? 1 : 0 ) );
			}
		);
	}

	/**
	 * Why a stored local rule may not be enabled, or null. A rule the local engine
	 * cannot run stays off until its expression is edited: enabled, it would be listed
	 * and counted as protection it is not.
	 *
	 * @param string|null $scope The scope the rule will have, when the same write changes it.
	 */
	private function refuse_enabling( string $hex, ?string $scope = null ): ?\WP_Error {
		$rule = $this->repository->find( $hex );
		if ( null !== $rule && null !== $scope ) {
			$rule             = clone $rule;
			$rule->scope_type = $scope;
		}

		return null !== $rule && $this->mirror->rate_limit_edge_only( $rule )
			? $this->validator->as_wp_error( (string) $rule->expression )
			: null;
	}

	private function delete_local( string $hex ): ?\WP_Error {
		if ( null === $this->repository->find( $hex ) ) {
			return $this->not_found_error();
		}

		if ( ! $this->repository->delete( $hex ) ) {
			Logger::log_error( 'Failed to delete rate limit rule.', array( 'id' => $hex ) );
			return $this->db_error();
		}
		Logger::log_info( 'Rate limit rule deleted', array( 'id' => $hex ) );
		return null;
	}

	private function not_found_error(): \WP_Error {
		return ApiError::not_found( 'not_found', __( 'The selected firewall rate limit rule could not be found', 'durabl' ) );
	}

	private function db_error(): \WP_Error {
		return ApiError::internal( 'db_error', __( 'The firewall rate limit could not be saved to the database', 'durabl' ) );
	}
}
