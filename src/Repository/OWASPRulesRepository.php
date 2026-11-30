<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\OWASPRule;
use Durabl\Plugin\Model\OWASPRuleGroup;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;

defined( 'ABSPATH' ) || exit;

class OWASPRulesRepository {

	/**
	 * Every OWASP rule group, ordered by id.
	 *
	 * @return OWASPRuleGroup[]
	 */
	public function find_groups(): array {
		global $wpdb;

		$table = OWASPRuleGroup::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- admin-only; groups table is small; table name is a hardcoded constant.
		$rows = $wpdb->get_results( "SELECT `id`, `description` FROM `{$table}` ORDER BY `id` ASC", ARRAY_A );

		return array_map(
			static function ( array $row ): OWASPRuleGroup {
				return OWASPRuleGroup::from_row( $row );
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * The OWASP rules with their effective state at the given paranoia level.
	 *
	 * @param array<string, mixed> $filters Optional category and severity.
	 * @return OWASPRule[]
	 */
	public function find_all( array $filters = array(), int $paranoia_level = 1 ): array {
		global $wpdb;

		$table  = OWASPRule::table();
		$query  = '
			SELECT
				r.`id`,
				r.`owasp_group_id` AS category,
				r.`severity`,
				r.`paranoia_level`,
				r.`enabled_override`,
				IF(r.`paranoia_level` <= %d, 1, 0) AS paranoia_enabled,
				COALESCE(r.`enabled_override`, IF(r.`paranoia_level` <= %d, 1, 0)) AS enabled,
				r.`description`
			FROM %i r';
		$params = array( $paranoia_level, $paranoia_level, $table );
		$where  = array();

		if ( ! empty( $filters['category'] ) ) {
			$where[]  = 'r.`owasp_group_id` = %d';
			$params[] = (int) $filters['category'];
		}

		if ( ! empty( $filters['severity'] ) ) {
			$where[]  = 'r.`severity` = %s';
			$params[] = $filters['severity'];
		}

		if ( ! empty( $where ) ) {
			$query .= ' WHERE ' . implode( ' AND ', $where );
		}

		$query .= ' ORDER BY r.`id` ASC';

		$prepared = Sql::prepare( $query, ...$params ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare(); the table name is bound with %i.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- admin-only; rules table is small; $prepared comes from Sql::prepare() above.
		$rows = $wpdb->get_results( $prepared, ARRAY_A );

		// events_24h is counted in one pass instead of a per-rule JSON_CONTAINS join
		// (which is unindexable and degrades to ~rules × 24h-rows under attack load).
		$events = $this->events_24h_by_rule();

		return array_map(
			static function ( array $row ) use ( $events ): OWASPRule {
				$row['events_24h'] = $events[ (int) $row['id'] ] ?? 0;
				return OWASPRule::from_row( $row );
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Rules carrying an explicit manual override (`enabled_override IS NOT NULL`),
	 * as `{id, enabled}` pairs ordered by id. Used by the move into the zone to
	 * reproduce only the rules the operator deliberately flipped — rules left at
	 * the paranoia default are omitted, since exporting the OWASP settings already
	 * aligns the panel's paranoia-derived defaults.
	 *
	 * @return array<int, array{id: int, enabled: bool}>
	 */
	public function overrides(): array {
		global $wpdb;

		$table = OWASPRule::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is a hardcoded constant; query takes no user input.
		$sql = "SELECT `id`, `enabled_override` FROM `{$table}` WHERE `enabled_override` IS NOT NULL ORDER BY `id` ASC";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- admin-only; small rules table; static query with no parameters.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return array_map(
			static function ( array $row ): array {
				return array(
					'id'      => (int) $row['id'],
					'enabled' => (bool) $row['enabled_override'],
				);
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Return rule metadata keyed by rule ID.
	 *
	 * @param int[] $ids OWASP rule IDs.
	 * @return array<int,array{description:string,severity:string,owasp_group_id:int}>
	 */
	public function metadata_by_ids( array $ids ): array {
		global $wpdb;

		$ids = array_values(
			array_filter(
				array_unique(
					array_map(
						static function ( $id ): int {
							return absint( $id );
						},
						$ids
					)
				),
				static function ( int $id ): bool {
					return 0 !== $id;
				}
			)
		);

		if ( empty( $ids ) ) {
			return array();
		}

		$table        = OWASPRule::table();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- prepared by Sql::prepare(); the table name is bound with %i and rule IDs use placeholders.
		$sql = Sql::prepare( "SELECT `id`, `description`, `severity`, `owasp_group_id` FROM %i WHERE `id` IN ({$placeholders})", $table, ...$ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- admin-only metadata lookup; $sql comes from Sql::prepare() above.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$map  = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$map[ (int) $row['id'] ] = array(
				'description'    => (string) $row['description'],
				'severity'       => (string) $row['severity'],
				'owasp_group_id' => (int) $row['owasp_group_id'],
			);
		}

		return $map;
	}

	/**
	 * Return OWASP group descriptions keyed by group ID.
	 *
	 * @return array<int,string>
	 */
	public function group_descriptions(): array {
		global $wpdb;

		$cache_key = 'owasp_rule_group_descriptions';
		$cached    = wp_cache_get( $cache_key, DURABL_PREFIX . 'repository' );
		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		$table = OWASPRuleGroup::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- admin-only; groups table is small; table name is a hardcoded constant.
		$rows = $wpdb->get_results( "SELECT `id`, `description` FROM `{$table}`", ARRAY_A );
		$map  = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$map[ (int) $row['id'] ] = (string) $row['description'];
		}

		wp_cache_set( $cache_key, $map, DURABL_PREFIX . 'repository', 300 );

		return $map;
	}

	/**
	 * Count, per OWASP rule ID, how many requests in the last 24h matched it — read
	 * from the `rule_owasp` dimension of the traffic aggregates.
	 *
	 * The rollup already did the JSON unnesting this used to do with a raw window scan
	 * plus a PHP tally: it writes one row per (bucket, rule id) for scored requests
	 * only, counting a request once per rule it matched. So `requests` on those rows is
	 * exactly the figure this column shows, and the 24h window is no longer bounded by
	 * how much raw log survived the trim.
	 *
	 * Two consequences of reading the aggregate instead:
	 * - the window is the reporting 24h window (snapped to the aggregate's bucket grid,
	 *   like every other 24h report), not a rolling `UTC_TIMESTAMP() - 24h`;
	 * - a rule that only matched inside the newest, not-yet-rolled-up minutes reads 0
	 *   until the next rollup tick.
	 *
	 * @return array<int,int> rule_id => request count
	 */
	private function events_24h_by_rule(): array {
		$counts = array();

		foreach (
			TrafficAggregateQueries::dimension_totals(
				AnalyticsPeriod::PERIOD_24H,
				TrafficDimensions::DIM_RULE_OWASP,
				array( 'requests' )
			) as $row
		) {
			$rule_id = (int) $row['label'];

			if ( $rule_id > 0 ) {
				$counts[ $rule_id ] = (int) $row['requests'];
			}
		}

		return $counts;
	}

	/**
	 * Persist the manual override state for a rule.
	 *
	 * @param bool|null $override  true = force-enable, false = force-disable, null = reset to paranoia default.
	 */
	public function set_override( int $id, ?bool $override ): bool {
		global $wpdb;

		$table = OWASPRule::table();

		if ( null === $override ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare(); the table name is bound with %i.
			$sql = Sql::prepare( 'UPDATE %i SET `enabled_override` = NULL WHERE `id` = %d', $table, $id );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare(); the table name is bound with %i.
			$sql = Sql::prepare( 'UPDATE %i SET `enabled_override` = %d WHERE `id` = %d', $table, $override ? 1 : 0, $id );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- write operation; $sql comes from Sql::prepare() above.
		$affected = $wpdb->query( $sql );

		if ( false === $affected ) {
			return false;
		}

		if ( 0 === $affected ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare(); the table name is bound with %i.
			$count_sql = Sql::prepare( 'SELECT COUNT(*) FROM %i WHERE `id` = %d', $table, $id );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- read-after-write existence check; $count_sql comes from Sql::prepare() above.
			$exists = (bool) $wpdb->get_var( $count_sql );

			if ( $exists ) {
				$this->bust_waf_cache();
			}

			return $exists;
		}

		$this->bust_waf_cache();

		return true;
	}

	/**
	 * Persist the manual override state for multiple rules.
	 *
	 * @param int[]     $ids       Rule IDs.
	 * @param bool|null $override  true = force-enable, false = force-disable, null = reset to paranoia default.
	 */
	public function set_bulk_override( array $ids, ?bool $override ): bool {
		global $wpdb;

		$ids = array_values(
			array_filter(
				array_unique(
					array_map(
						static function ( $id ): int {
							return absint( $id );
						},
						$ids
					)
				),
				static function ( int $id ): bool {
					return 0 !== $id;
				}
			)
		);

		if ( empty( $ids ) ) {
			return false;
		}

		$table        = OWASPRule::table();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		if ( null === $override ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- prepared by Sql::prepare(); the table name is bound with %i and IDs use placeholders.
			$sql = Sql::prepare( "UPDATE %i SET `enabled_override` = NULL WHERE `id` IN ({$placeholders})", $table, ...$ids );
		} else {
			$params = array_merge( array( $table, $override ? 1 : 0 ), $ids );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- prepared by Sql::prepare(); the table name is bound with %i and values use placeholders.
			$sql = Sql::prepare( "UPDATE %i SET `enabled_override` = %d WHERE `id` IN ({$placeholders})", ...$params );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- write operation; $sql comes from Sql::prepare() above.
		$affected = $wpdb->query( $sql );

		if ( false === $affected ) {
			return false;
		}

		$this->bust_waf_cache();

		return true;
	}

	private function bust_waf_cache(): void {
		for ( $pl = 1; $pl <= 4; $pl++ ) {
			wp_cache_delete( 'active_rules_pl' . $pl, DURABL_PREFIX . 'waf' );
		}
	}
}
