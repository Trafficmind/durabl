<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\OwaspConnection;
use Durabl\Plugin\Model\OWASPRule;
use Durabl\Plugin\Repository\OWASPRulesRepository;
use Durabl\Plugin\Service\OWASPSettingsService;
use Durabl\Plugin\Waf\OWASP\OWASPSeverity;
use Durabl\Plugin\Waf\OWASP\RuleCatalogue;

defined( 'ABSPATH' ) || exit;

/**
 * OWASP managed ruleset. Local by default; when the site is connected the
 * per-rule enabled state and 24h activity come from the platform, while the
 * rule metadata (group/severity/paranoia/description) stays sourced from the
 * plugin's bundled CRS catalogue and is merged in here. Rule groups are static
 * catalogue data and always read locally. No local↔remote sync: an upstream
 * failure is a `WP_Error` on reads and writes alike.
 *
 * The tab uses a boolean enable/disable per rule (the panel model); the local
 * store still keeps a nullable `enabled_override`, but a toggle always writes an
 * explicit override (there is no "reset to paranoia default" control).
 */
class OWASPRulesService {

	use ResolvesRemoteOrLocal;

	/** @var OWASPRulesRepository */
	private $repository;
	/** @var OwaspConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;
	/** @var WafLocalMirror */
	private $mirror;

	public function __construct(
		OWASPRulesRepository $repository,
		OwaspConnection $platform,
		RemoteZoneService $remote,
		WafLocalMirror $mirror
	) {
		$this->repository = $repository;
		$this->platform   = $platform;
		$this->remote     = $remote;
		$this->mirror     = $mirror;
	}

	/**
	 * Return the OWASP rules for the current paranoia level from the selected rule set.
	 *
	 * @param array<string, mixed> $filters
	 * @return array<int, OWASPRule>|\WP_Error
	 */
	public function get_rules( array $filters = array() ) {
		$paranoia_level = OWASPSettingsService::paranoia_level();

		$rules = $this->remote_or_local(
			'owasp:rules',
			function ( string $zone ) use ( $filters, $paranoia_level ) {
				return $this->get_rules_remote( $zone, $filters, $paranoia_level );
			},
			function () use ( $filters, $paranoia_level ) {
				return $this->repository->find_all( $filters, $paranoia_level );
			}
		);

		if ( is_array( $rules ) ) {
			foreach ( $rules as $rule ) {
				$status       = RuleCatalogue::local( $rule->id );
				$rule->local  = $status['local'];
				$rule->reason = $status['reason'];
			}
		}

		return $rules;
	}

	/**
	 * The connected site's ruleset comes from the panel (the authoritative,
	 * edge-enforced set — it can differ from the local CRS catalogue), enriched
	 * with the local metadata (group/severity/paranoia/description) by rule id
	 * where present. Rules the local catalogue lacks are still shown (group
	 * derived from the id prefix, severity from the panel score); local-only
	 * rules that the panel doesn't know are omitted (they don't exist at the
	 * edge). Filtering is applied here since the panel returns the full set.
	 *
	 * @param array<string, mixed> $filters
	 * @return array<int, OWASPRule>
	 */
	private function get_rules_remote( string $zone, array $filters, int $paranoia_level ): array {
		$meta = array();
		foreach ( $this->repository->find_all( array(), $paranoia_level ) as $rule ) {
			$meta[ $rule->id ] = $rule;
		}

		$rules = array();
		foreach ( $this->platform->list_rules( $zone ) as $row ) {
			$id    = (int) $row['rule_id'];
			$local = $meta[ $id ] ?? null;

			$rules[] = new OWASPRule(
				$id,
				null !== $local ? $local->category : (int) substr( (string) $id, 0, 3 ),
				null !== $local ? $local->severity : self::severity_from_score( (int) $row['score'] ),
				null !== $local ? $local->paranoia_level : 0,
				null !== $local ? $local->paranoia_enabled : (bool) $row['enabled'],
				null,
				(bool) $row['enabled'],
				null !== $local ? $local->description : (string) $row['description'],
				(int) $row['events_24h']
			);
		}

		usort(
			$rules,
			static function ( OWASPRule $a, OWASPRule $b ): int {
				return $a->id <=> $b->id;
			}
		);

		return $this->apply_filters( $rules, $filters );
	}

	/**
	 * Category / severity filtering for the merged remote set (the local query's
	 * WHERE clause only covers the local branch).
	 *
	 * @param array<int, OWASPRule> $rules
	 * @param array<string, mixed>  $filters
	 * @return array<int, OWASPRule>
	 */
	private function apply_filters( array $rules, array $filters ): array {
		$category = isset( $filters['category'] ) ? (int) $filters['category'] : 0;
		$severity = isset( $filters['severity'] ) ? (string) $filters['severity'] : '';

		if ( 0 === $category && '' === $severity ) {
			return $rules;
		}

		return array_values(
			array_filter(
				$rules,
				static function ( OWASPRule $rule ) use ( $category, $severity ): bool {
					if ( $category > 0 && $rule->category !== $category ) {
						return false;
					}
					if ( '' !== $severity && $rule->severity !== $severity ) {
						return false;
					}
					return true;
				}
			)
		);
	}

	private static function severity_from_score( int $score ): string {
		$severity = array_search( $score, OWASPSeverity::SCORES, true );
		return false !== $severity ? (string) $severity : '';
	}

	/**
	 * Every OWASP rule group in the local catalogue.
	 *
	 * @return array<int, \Durabl\Plugin\Model\OWASPRuleGroup>
	 */
	public function get_groups(): array {
		return $this->repository->find_groups();
	}

	/**
	 * Enable/disable a single rule. Connected → panel; local → override row.
	 */
	public function set_enabled( int $id, bool $enabled ): ?\WP_Error {
		return $this->set_bulk_enabled( array( $id ), $enabled );
	}

	/**
	 * Enable/disable multiple rules.
	 *
	 * @param int[] $ids
	 */
	public function set_bulk_enabled( array $ids, bool $enabled ): ?\WP_Error {
		$ids = array_values(
			array_filter(
				array_map( 'intval', $ids ),
				static function ( int $id ): bool {
					return 0 !== $id;
				}
			)
		);
		if ( array() === $ids ) {
			return ApiError::validation( 'empty_rule_ids', __( 'No rules selected', 'durabl' ) );
		}

		return $this->remote_write_or_local(
			'owasp:set-enabled',
			function ( string $zone ) use ( $ids, $enabled ) {
				if ( $enabled ) {
					$this->platform->enable_rules( $zone, $ids );
				} else {
					$this->platform->disable_rules( $zone, $ids );
				}
				$this->mirror->owasp_rules( $ids, $enabled );
				return null;
			},
			function () use ( $ids, $enabled ) {
				return $this->set_bulk_override_local( $ids, $enabled );
			}
		);
	}

	/**
	 * Write the local enabled override for the given rules.
	 *
	 * @param int[] $ids
	 */
	private function set_bulk_override_local( array $ids, bool $enabled ): ?\WP_Error {
		if ( $this->repository->set_bulk_override( $ids, $enabled ) ) {
			return null;
		}

		// One toggled rule is named as such; a bulk change may miss several.
		if ( 1 === count( $ids ) ) {
			return ApiError::not_found( 'not_found', __( 'The selected OWASP firewall rule could not be found', 'durabl' ) );
		}

		return ApiError::not_found( 'not_found', __( 'Rules not found', 'durabl' ) );
	}
}
