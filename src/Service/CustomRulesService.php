<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\CustomRulesConnection;
use Durabl\Plugin\Model\CustomRule;
use Durabl\Plugin\Repository\CustomRulesRepository;
use Durabl\Plugin\Repository\CustomRulesLogsRepository;
use Durabl\Plugin\Tools\Expression\ExpressionValidator;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Custom firewall rules. Local by default; when the site is connected
 * (paid tier + installation token + bound zone) the list is read from the
 * platform and every mutation is written there instead — the panel owns the
 * rules and enforces them at the edge. An upstream failure is a `WP_Error` on
 * reads ({@see ResolvesRemoteOrLocal}) and writes alike, never a local fallback.
 * There is deliberately no by-id read: the SPA edits a rule from the row
 * it already holds in the list ({@see \Durabl\Plugin\Api\CustomRulesController}
 * exposes no GET on the id route), so a single-rule seam would be a second source
 * of truth with no caller. `stats_last_hours()` reads the panel's
 * activity-stats when connected, so the Events
 * column reflects edge-enforced hits rather than the empty local log.
 * Every successful upstream write is also applied to the local copy
 * ({@see WafLocalMirror}), so the rules shown are the rules the local pipeline
 * runs while the edge does not serve the site yet.
 */
class CustomRulesService {

	use ResolvesRemoteOrLocal;

	/** Every field of the panel's rule body, which its `PUT` replaces as a whole. */
	private const RULE_FIELDS = array( 'name', 'action', 'expression' );

	/** @var CustomRulesRepository */
	private $repository;
	/** @var CustomRulesLogsRepository */
	private $logs_repository;
	/** @var ExpressionValidator */
	private $validator;
	/** @var WafLocalMirror */
	private $mirror;
	/** @var CustomRulesConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;

	public function __construct(
		CustomRulesRepository $repository,
		CustomRulesLogsRepository $logs_repository,
		ExpressionValidator $validator,
		WafLocalMirror $mirror,
		CustomRulesConnection $platform,
		RemoteZoneService $remote
	) {
		$this->repository      = $repository;
		$this->logs_repository = $logs_repository;
		$this->validator       = $validator;
		$this->mirror          = $mirror;
		$this->platform        = $platform;
		$this->remote          = $remote;
	}

	/**
	 * Return per-rule activity statistics for the given number of past hours.
	 *
	 * @return array{data: array<int, array{rule_id: string, stats: array<int, array{period: string, value: int}>}>, hours: int}|\WP_Error
	 */
	public function stats_last_hours( int $hours = 24 ) {
		return $this->remote_or_local(
			'custom-rules:stats',
			function ( string $zone ) use ( $hours ) {
				$rules = $this->platform->list_custom_rules( $zone, array(), 1, 1000 )['data'];
				$ids   = array_map(
					static function ( CustomRule $rule ) {
						return $rule->id;
					},
					$rules
				);

				return array(
					'data'  => array() === $ids
						? array()
						: $this->platform->activity_stats( $zone, $ids ),
					'hours' => $hours,
				);
			},
			function () use ( $hours ) {
				return array(
					'data'  => $this->logs_repository->stats_last_hours( $hours, 3600 ),
					'hours' => $hours,
				);
			}
		);
	}

	/**
	 * List one page of custom rules from the panel or the local rule set.
	 *
	 * @param array<string, mixed> $filters
	 * @return array{data: array<int, CustomRule>, total: int, pages: int, page: int, per_page: int}|\WP_Error
	 */
	public function list( array $filters, int $page, int $per_page ) {
		return $this->remote_or_local(
			'custom-rules:list',
			function ( string $zone ) use ( $filters, $page, $per_page ) {
				$result         = $this->platform->list_custom_rules( $zone, $filters, $page, $per_page );
				$result['data'] = $this->mirror->flag_edge_only( $result['data'] );

				return $result;
			},
			function () use ( $filters, $page, $per_page ) {
				return $this->list_local( $filters, $page, $per_page );
			}
		);
	}

	/**
	 * Validate the expression and create a custom rule upstream or locally.
	 *
	 * @param array<string, mixed> $data
	 * @return CustomRule|\WP_Error
	 */
	public function create( array $data ) {
		$error = $this->validate_expression( (string) ( $data['expression'] ?? '' ), true );
		if ( null !== $error ) {
			return $error;
		}

		return $this->remote_write_or_local(
			'custom-rules:create',
			function ( string $zone ) use ( $data ) {
				$rule = CustomRule::from_row( $this->platform->create_custom_rule( $zone, $data ) );

				// The panel always creates zone custom rules enabled and its create
				// takes no switch: honour a caller asking for the rule to start off.
				if ( array_key_exists( 'enabled', $data ) && (bool) $data['enabled'] !== (bool) $rule->enabled ) {
					$rule = CustomRule::from_row( $this->platform->toggle_custom_rule( $zone, $rule->id, (bool) $data['enabled'] ) );
				}

				$this->mirror->custom_rule( $rule );

				return $rule;
			},
			function () use ( $data ) {
				$error = $this->refuse_edge_only( (string) ( $data['expression'] ?? '' ) );
				if ( null !== $error ) {
					return $error;
				}

				return $this->create_local( $data );
			}
		);
	}

	/**
	 * Validate any new expression and update a custom rule upstream or locally.
	 *
	 * @param array<string, mixed> $fields
	 * @return CustomRule|\WP_Error
	 */
	public function update( string $hex, array $fields ) {
		if ( array_key_exists( 'expression', $fields ) ) {
			$error = $this->validate_expression( (string) $fields['expression'], true );
			if ( null !== $error ) {
				return $error;
			}
		}

		return $this->remote_write_or_local(
			'custom-rules:update',
			function ( string $zone ) use ( $hex, $fields ) {
				return $this->update_remote( $zone, $hex, $fields );
			},
			function () use ( $hex, $fields ) {
				if ( null === $this->repository->find( $hex ) ) {
					return $this->not_found_error();
				}

				// A new expression only the edge can run is refused here. An update that
				// enables the rule and leaves its expression alone is the toggle by
				// another route, and is refused the same way.
				$error = null;
				if ( array_key_exists( 'expression', $fields ) ) {
					$error = $this->refuse_edge_only( (string) $fields['expression'] );
				} elseif ( ! empty( $fields['enabled'] ) ) {
					$error = $this->refuse_enabling( $hex );
				}
				if ( null !== $error ) {
					return $error;
				}

				return $this->update_local( $hex, $fields );
			}
		);
	}

	public function delete( string $hex ): ?\WP_Error {
		return $this->remote_write_or_local(
			'custom-rules:delete',
			function ( string $zone ) use ( $hex ) {
				$this->platform->delete_custom_rule( $zone, $hex );
				$this->mirror->forget_custom_rule( $hex );
				return null;
			},
			function () use ( $hex ) {
				return $this->delete_local( $hex );
			}
		);
	}

	/**
	 * Enable or disable a custom rule upstream or locally.
	 *
	 * @return CustomRule|\WP_Error
	 */
	public function set_enabled( string $hex, bool $enabled ) {
		return $this->remote_write_or_local(
			'custom-rules:toggle',
			function ( string $zone ) use ( $hex, $enabled ) {
				$rule = CustomRule::from_row( $this->platform->toggle_custom_rule( $zone, $hex, $enabled ) );
				$this->mirror->custom_rule( $rule );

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
	 */
	private function refuse_enabling( string $hex ): ?\WP_Error {
		$rule = $this->repository->find( $hex );

		return null !== $rule ? $this->validate_expression( $rule->expression ) : null;
	}

	/**
	 * Why an expression may not be stored in the local table, or null. A field only
	 * the Trafficmind edge can read (the JA4 fingerprint) is accepted for the zone
	 * alone: locally it would protect nothing, and the local tables hold only rules
	 * the local engine runs ({@see WafLocalMirror} does not copy such a rule either).
	 */
	private function refuse_edge_only( string $expression ): ?\WP_Error {
		if ( ! $this->validator->needs_edge( $expression ) ) {
			return null;
		}

		return ApiError::validation(
			'edge_only_expression',
			__( 'This rule uses the JA4 fingerprint, which only the Trafficmind edge can check. It can be saved only while the domain is linked to Trafficmind.', 'durabl' )
		);
	}

	/**
	 * Update a custom rule in the bound zone. The panel's `PUT` replaces the rule and
	 * takes no `enabled`, so a partial update is completed from the zone's current
	 * rule — sent as it is, a field it left out would reach the panel blank — and a
	 * change of the switch goes through the toggle route after it.
	 *
	 * @param array<string, mixed> $fields
	 * @return CustomRule|\WP_Error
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

		$rule = CustomRule::from_row( $this->platform->update_custom_rule( $zone, $hex, $body ) );
		$this->mirror->custom_rule( $rule );

		if ( array_key_exists( 'enabled', $fields ) && (bool) $fields['enabled'] !== (bool) $rule->enabled ) {
			$rule = CustomRule::from_row( $this->platform->toggle_custom_rule( $zone, $hex, (bool) $fields['enabled'] ) );
			$this->mirror->custom_rule( $rule );
		}

		return $rule;
	}

	/**
	 * The zone's custom rule by id, read from the zone listing (the panel serves no
	 * single rule), or null.
	 */
	private function zone_rule( string $zone, string $hex ): ?CustomRule {
		foreach ( $this->mirror->cloud_custom_rules( $zone ) as $rule ) {
			if ( 0 === strcasecmp( (string) $rule->id, $hex ) ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * One page of custom rules from the local table.
	 *
	 * @param array<string, mixed> $filters
	 * @return array{data: array<int, CustomRule>, total: int, pages: int, page: int, per_page: int}
	 */
	private function list_local( array $filters, int $page, int $per_page ): array {
		$result = $this->repository->find_all( $filters, $page, $per_page );
		foreach ( $result['data'] as $rule ) {
			$rule->unsupported = $this->mirror->edge_only( $rule->expression );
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
	 * Create a custom rule in the local table.
	 *
	 * @param array<string, mixed> $data
	 * @return CustomRule|\WP_Error
	 */
	private function create_local( array $data ) {
		$rule = $this->repository->create( $data );
		if ( null === $rule ) {
			Logger::log_error( 'Failed to create custom rule.' );
			return $this->db_error();
		}
		Logger::log_info( 'Custom rule created', array( 'action' => $data['action'] ?? '' ) );
		return $rule;
	}

	/**
	 * Update an existing custom rule in the local table.
	 *
	 * @param array<string, mixed> $fields
	 * @return CustomRule|\WP_Error
	 */
	private function update_local( string $hex, array $fields ) {
		if ( null === $this->repository->find( $hex ) ) {
			return $this->not_found_error();
		}

		$rule = $this->repository->update( $hex, $fields );
		if ( null === $rule ) {
			Logger::log_error( 'Failed to update custom rule.', array( 'id' => $hex ) );
			return $this->db_error();
		}
		Logger::log_info( 'Custom rule updated.', array( 'id' => $hex ) );
		return $rule;
	}

	private function delete_local( string $hex ): ?\WP_Error {
		if ( null === $this->repository->find( $hex ) ) {
			return $this->not_found_error();
		}

		if ( ! $this->repository->delete( $hex ) ) {
			Logger::log_error( 'Failed to delete custom rule.', array( 'id' => $hex ) );
			return $this->db_error();
		}
		Logger::log_info( 'Custom rule deleted', array( 'id' => $hex ) );
		return null;
	}

	/**
	 * The local grammar, which offers nothing the panel's lacks — so a rule that
	 * passes here can be written to either side. With `$edge` a field only the edge
	 * can read passes too, and the local branch then refuses it
	 * ({@see self::refuse_edge_only()}).
	 */
	private function validate_expression( string $expression, bool $edge = false ): ?\WP_Error {
		return $this->validator->as_wp_error( $expression, $edge );
	}

	private function not_found_error(): \WP_Error {
		return ApiError::not_found( 'not_found', __( 'The selected custom firewall rule could not be found', 'durabl' ) );
	}

	private function db_error(): \WP_Error {
		return ApiError::internal( 'db_error', __( 'The custom firewall rule could not be saved to the database', 'durabl' ) );
	}
}
