<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\CacheHeaders\CacheHeaderSettings;
use Durabl\Plugin\CacheHeaders\EdgeRule;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Caching → Configuration → Page caching: the settings as the card reads them, partial
 * updates, and the one edge cache rule the card creates.
 *
 * Reads and settings writes are local only — no panel call — so the card keeps working
 * while the panel is down. Only {@see self::ensure_edge_rule()} reaches the panel.
 */
class CacheHeadersService {

	/** Serialises "find or create our rule", so two clicks never create two rules. */
	private const EDGE_RULE_LOCK = 'cache_headers_edge_rule';

	/**
	 * How many rules named like ours are read to find it. The panel filters by name,
	 * so this bounds only rules a user created with the same name.
	 */
	private const EDGE_RULE_LIST_LIMIT = 100;

	/**
	 * How many of the zone's rules are read when ours was renamed out of the name
	 * search — the Rules tab's own bound (`CACHE_RULES_FETCH_LIMIT`, pinned equal by
	 * `CacheHeadersEdgeRuleTest`), past the edge's cap of rules per zone.
	 */
	public const ZONE_RULES_LIMIT = 500;

	/** @var CachingService */
	private $caching;

	/** @var RemoteZoneService */
	private $remote;

	public function __construct( CachingService $caching, RemoteZoneService $remote ) {
		$this->caching = $caching;
		$this->remote  = $remote;
	}

	/**
	 * The card's payload: the settings, the limit of the lifetime, and the edge rule
	 * recorded for the bound zone.
	 *
	 * @return array<string, mixed>
	 */
	public function get(): array {
		return CacheHeaderSettings::get() + array(
			'limits'             => array(
				'ttl_max' => CacheHeaderSettings::TTL_MAX_SECONDS,
			),
			'edge_rule'          => $this->edge_rule(),
			// How the card recognises our rule before its id is recorded, and what it compares
			// the rule against — so "ours" and "changed by hand" each have one definition.
			'edge_rule_match'    => array(
				'name'       => EdgeRule::NAME,
				'expression' => EdgeRule::expression(),
			),
			'edge_rule_requires' => EdgeRule::REQUIRED_PARAMETERS,
		);
	}

	/**
	 * Make sure the zone holds our rule, switched on: reuse the one recorded for this
	 * zone (renamed or not), or one this class created before its id was recorded;
	 * switch it on when it is off; create it only when none exists. A rule that no
	 * longer carries {@see EdgeRule::REQUIRED_PARAMETERS} or our expression is refused,
	 * never switched on.
	 *
	 * The panel answers a create with a message, not the rule, and a lookup by id of a
	 * deleted rule with a 500 — so both "does ours still exist" and "which one did we
	 * just create" are answered from the zone's rule list, filtered by our name.
	 *
	 * @return array{edge_rule: array{id: string, enabled: bool}, created: bool}|\WP_Error|null
	 *         Null when no zone is bound or the panel could not be reached.
	 */
	public function ensure_edge_rule() {
		$zone = $this->remote->zone_id();
		if ( null === $zone ) {
			return null;
		}

		$outcome = NamedLock::with_network(
			self::EDGE_RULE_LOCK,
			0,
			function () use ( $zone ): array {
				return array( 'result' => $this->ensure_edge_rule_locked( $zone ) );
			}
		);

		if ( null !== $outcome ) {
			return $outcome['result'];
		}

		if ( NamedLock::held_network( self::EDGE_RULE_LOCK ) ) {
			return ApiError::precondition(
				'cache_headers_edge_rule_busy',
				__( 'The edge rule is already being set up. Try again in a moment.', 'durabl' )
			);
		}

		// The database cannot take advisory locks at all: set up unserialised rather than
		// never — the same choice ScanBlockAccessService makes. Two simultaneous clicks
		// can then create two rules; the record names the newer one.
		return $this->ensure_edge_rule_locked( $zone );
	}

	/**
	 * Merge a partial update into the stored settings. Nothing is stored unless every
	 * given field is valid.
	 *
	 * @param array<string, mixed> $changes Field → new value; a field left out keeps its value.
	 * @return array<string, mixed>|\WP_Error The full payload after the write.
	 */
	public function update( array $changes ) {
		if ( array() === $changes ) {
			return ApiError::validation( 'cache_headers_empty', __( 'Nothing to update', 'durabl' ) );
		}

		$errors = CacheHeaderSettings::errors( $changes );
		if ( array() !== $errors ) {
			return ApiError::validation(
				'cache_headers_invalid',
				__( 'Some page caching settings are not valid', 'durabl' ),
				array( 'fields' => $errors )
			);
		}

		$settings = array_merge( CacheHeaderSettings::get(), $changes );

		if ( ! CacheHeaderSettings::put( $settings ) ) {
			Logger::log_error( 'Cache headers: the settings could not be saved.', array( 'code' => 'cache_headers_write_failed' ) );

			return ApiError::internal( 'cache_headers_write_failed' );
		}

		return $this->get();
	}

	/**
	 * {@see self::ensure_edge_rule()} under its lock.
	 *
	 * @return array{edge_rule: array{id: string, enabled: bool}, created: bool}|\WP_Error|null
	 */
	private function ensure_edge_rule_locked( string $zone ) {
		$rules = $this->own_rules();
		if ( ! is_array( $rules ) ) {
			return $rules;
		}

		$rule = $this->recorded_rule( $rules, EdgeRule::id_for_zone( $zone ) );
		if ( $rule instanceof \WP_Error ) {
			return $rule;
		}
		if ( null === $rule ) {
			$rule = self::adoptable( $rules );
		}

		if ( null !== $rule ) {
			if ( ! EdgeRule::follows_headers( $rule ) || ! EdgeRule::keeps_expression( $rule ) ) {
				// Changed by hand to store what the site marked personal, or to match a
				// signed-in user's requests: never switch it on or take it over, and never
				// add a second rule beside it.
				return ApiError::precondition(
					'cache_headers_edge_rule_modified',
					__( 'The plugin\'s edge rule was changed by hand. Review it in Rules.', 'durabl' )
				);
			}

			if ( empty( $rule['enabled'] ) ) {
				$toggled = $this->caching->toggle_rule( (string) $rule['id'], true );
				if ( ! is_array( $toggled ) ) {
					return $toggled;
				}
			}

			EdgeRule::remember( $zone, (string) $rule['id'] );

			return self::edge_rule_state( (string) $rule['id'], false );
		}

		$created = $this->caching->create_rule( EdgeRule::NAME, EdgeRule::expression(), EdgeRule::action_parameters() );
		if ( ! is_array( $created ) ) {
			return $created;
		}

		$rules = $this->own_rules();
		$rule  = is_array( $rules ) ? self::adoptable( $rules ) : null;
		if ( null === $rule ) {
			// Created, but not found again: the next click adopts it by name and
			// expression rather than creating a second one. The panel answered, so this
			// is not the "could not reach Trafficmind" error.
			Logger::log_error( 'Cache headers: the created edge rule could not be read back.', array( 'domain_id' => $zone ) );

			return ApiError::precondition(
				'cache_headers_edge_rule_no_id',
				__( 'The edge rule was created. Try again to finish setting it up.', 'durabl' )
			);
		}

		EdgeRule::remember( $zone, (string) $rule['id'] );

		return self::edge_rule_state( (string) $rule['id'], true );
	}

	/**
	 * The zone's rules named like ours, newest first.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error|null
	 */
	private function own_rules() {
		$list = $this->caching->list_rules( 0, self::EDGE_RULE_LIST_LIMIT, EdgeRule::NAME );
		if ( ! is_array( $list ) ) {
			return $list;
		}

		return isset( $list['data'] ) && is_array( $list['data'] ) ? array_values( $list['data'] ) : array();
	}

	/**
	 * The rule recorded as ours, when the zone still holds it: among the rules named
	 * like ours, else among all of the zone's — a rename on the Rules tab takes it out
	 * of the name search, and a second rule must not be created beside it.
	 *
	 * @param array<int, mixed> $own_rules The rules named like ours.
	 * @return array<string, mixed>|\WP_Error|null Null when none is recorded or it is gone.
	 */
	private function recorded_rule( array $own_rules, ?string $id ) {
		if ( null === $id ) {
			return null;
		}

		$rule = self::with_id( $own_rules, $id );
		if ( null !== $rule ) {
			return $rule;
		}

		$list = $this->caching->list_rules( 0, self::ZONE_RULES_LIMIT );
		if ( ! is_array( $list ) ) {
			return $list ?? ApiError::upstream( 'cache_headers_edge_rule_list_failed' );
		}

		return self::with_id( isset( $list['data'] ) && is_array( $list['data'] ) ? $list['data'] : array(), $id );
	}

	/**
	 * The rule with `$id` among `$rules`.
	 *
	 * @param array<int|string, mixed> $rules
	 * @return array<string, mixed>|null
	 */
	private static function with_id( array $rules, string $id ): ?array {
		foreach ( self::addressable( $rules ) as $rule ) {
			if ( $rule['id'] === $id ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * The newest rule with our name and expression — one created before its id was
	 * recorded.
	 *
	 * @param array<int|string, mixed> $rules
	 * @return array<string, mixed>|null
	 */
	private static function adoptable( array $rules ): ?array {
		foreach ( self::addressable( $rules ) as $rule ) {
			if ( EdgeRule::matches( $rule ) ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * The rows of a rule list that carry an id the rule routes can address.
	 *
	 * @param array<int|string, mixed> $rules
	 * @return array<int, array<string, mixed>>
	 */
	private static function addressable( array $rules ): array {
		return array_values(
			array_filter(
				$rules,
				static function ( $rule ): bool {
					return is_array( $rule ) && isset( $rule['id'] ) && is_string( $rule['id'] ) && EdgeRule::valid_id( $rule['id'] );
				}
			)
		);
	}

	/**
	 * The answer of a successful {@see self::ensure_edge_rule()}.
	 *
	 * @return array{edge_rule: array{id: string, enabled: bool}, created: bool}
	 */
	private static function edge_rule_state( string $id, bool $created ): array {
		return array(
			'edge_rule' => array(
				'id'      => $id,
				'enabled' => true,
			),
			'created'   => $created,
		);
	}

	/**
	 * Our rule as recorded for the bound zone, without asking the panel whether it
	 * still exists — the card checks that against the rule list it reads anyway.
	 *
	 * @return array{id: string}|null
	 */
	private function edge_rule(): ?array {
		$zone = $this->remote->zone_id();
		$id   = null === $zone ? null : EdgeRule::id_for_zone( $zone );

		return null === $id ? null : array( 'id' => $id );
	}
}
