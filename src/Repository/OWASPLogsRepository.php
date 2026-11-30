<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;
use Durabl\Plugin\Tools\Analytics\TrafficMetrics;

defined( 'ABSPATH' ) || exit;

/**
 * Read model for the OWASP logs screen: the summary charts and the entries table.
 *
 * **The two halves read different sources on purpose.**
 * {@see self::get_summary()} is period-windowed, so like every other report it reads
 * the aggregates — `request_logs` holds minutes of history at real traffic, and a 7d
 * chart drawn from it was a truncated window that looked complete.
 * {@see self::get_entries()} is a listing of individual requests with their matched
 * rules, `uri` and score; no such row survives folding, so it stays on the raw log
 * and shows what the log still holds, the same deal Live Traffic makes.
 *
 * **Scope is `anomaly_score > 0`, expressed as the score buckets.** Every summary
 * counts requests OWASP scored, blocked or merely logged — in the aggregates that is
 * the sum of {@see TrafficMetrics::score_columns()} (bands start at 1), never
 * `requests`, which on the same label row also counts traffic OWASP never scored.
 *
 * The rule/group breakdown is the exception: {@see TrafficDimensions::DIM_RULE_OWASP}
 * is written for scored requests only, so its `requests` counter is already scoped.
 * It is also multi-valued — one request per matched rule, matching the raw tally it
 * replaces — which makes it unusable as a traffic total.
 */
class OWASPLogsRepository {

	/** @var OWASPRulesRepository */
	private $rules;

	public function __construct( OWASPRulesRepository $rules ) {
		$this->rules = $rules;
	}

	/**
	 * Summary breakdowns => how the aggregates answer them.
	 *
	 * `top_n` marks the breakdowns whose label space is unbounded and therefore gets
	 * ranked down to the caller's top-N; `method` is returned whole, the way the raw
	 * query returned every method it saw.
	 */
	private const COLS = array(
		'action' => array( 'type' => 'action' ),
		'method' => array(
			'type'      => 'column',
			'dimension' => TrafficDimensions::DIM_METHOD,
			'top_n'     => false,
		),
		'ip'     => array(
			'type'      => 'column',
			'dimension' => TrafficDimensions::DIM_IP,
			'top_n'     => true,
		),
		'path'   => array(
			'type'      => 'column',
			'dimension' => TrafficDimensions::DIM_PATH,
			'top_n'     => true,
		),
		'rule'   => array( 'type' => 'rules' ),
		'group'  => array( 'type' => 'groups' ),
	);

	/**
	 * Time-series summary grouped by $group_by, from the traffic aggregates.
	 *
	 * @param int $top Series kept for the unbounded breakdowns (ip / path / rule / group).
	 * @return array<int,array{period:string,series:string,count:int}> ISO 8601 UTC period.
	 */
	public function get_summary( string $group_by, string $period, int $top = 5 ): array {
		$def = self::COLS[ $group_by ] ?? null;
		if ( null === $def ) {
			return array();
		}

		if ( 'action' === $def['type'] ) {
			return $this->action_series( $period );
		}

		if ( 'rules' === $def['type'] ) {
			return $this->rule_series( $period, $top );
		}

		if ( 'groups' === $def['type'] ) {
			return $this->group_series( $period, $top );
		}

		return $this->column_series( $def['dimension'], $period, empty( $def['top_n'] ) ? 0 : $top );
	}

	/**
	 * Returns paginated request rows with their matched rule details.
	 *
	 * The deliberate raw reader in this class — individual requests survive no
	 * aggregation, so this listing is bounded by whatever `request_logs` still holds
	 * (see the class docblock). Its `date_from`/`date_to` filters are therefore a
	 * filter on the retained log, not a history window.
	 *
	 * @param array<string, mixed> $filters Optional date_from, date_to, ip, action and rule_id.
	 * @return array{data: array<int, array{id: string, ip: string, path: string, uri: string, method: string, user_agent: string, score: int, action: string, created_at: string, rules: array<int, array{rule_id: int, description: string, severity: string, group_name: string}>}>, total: int}
	 */
	public function get_entries( array $filters, int $page, int $per_page ): array {
		[ $where, $params ] = $this->build_entries_where( $filters );

		$count_sql = 'SELECT COUNT(*) FROM %i r ' . $where;
		$total     = (int) $this->db_get_var( $count_sql, $params );

		$offset   = ( $page - 1 ) * $per_page;
		$data_sql = 'SELECT r.`id`, r.`ip`, r.`path`, r.`uri`,'
			. ' r.`method`, r.`user_agent`, r.`anomaly_score` AS score,'
			. ' r.`system_type`, r.`details`, r.`created_at`'
			. ' FROM %i r '
			. $where
			. ' ORDER BY r.`created_at` DESC'
			. ' LIMIT %d OFFSET %d';
		$rows     = $this->db_get_results( $data_sql, array_merge( $params, array( $per_page, $offset ) ) );

		// Decode `details` once per row and keep it: the metadata lookup below needs
		// every rule id of the page up front, and the row loop needs the same payload.
		$decoded  = array();
		$rule_ids = array();

		foreach ( $rows as $index => $row ) {
			$owasp = $this->owasp_details( $row['details'] ?? null );
			$ids   = $this->rule_ids_from_owasp( $owasp );

			$decoded[ $index ] = array( $owasp, $ids );
			$rule_ids          = array_merge( $rule_ids, $ids );
		}

		$rule_map  = $this->rules->metadata_by_ids( $rule_ids );
		$group_map = $this->rules->group_descriptions();
		$data      = array();

		foreach ( $rows as $index => $row ) {
			[ $owasp, $ids ] = $decoded[ $index ];
			$rules           = array();

			foreach ( $ids as $rule_id ) {
				$meta     = $rule_map[ $rule_id ] ?? array();
				$group_id = (int) ( $meta['owasp_group_id'] ?? 0 );
				$rules[]  = array(
					'rule_id'     => $rule_id,
					'description' => (string) ( $meta['description'] ?? '' ),
					'severity'    => (string) ( $meta['severity'] ?? '' ),
					'group_name'  => (string) ( $group_map[ $group_id ] ?? '' ),
				);
			}

			$data[] = array(
				'id'         => (string) $row['id'],
				'ip'         => (string) $row['ip'],
				'path'       => (string) $row['path'],
				'uri'        => (string) $row['uri'],
				'method'     => (string) $row['method'],
				'user_agent' => (string) $row['user_agent'],
				'score'      => (int) $row['score'],
				'action'     => $this->action_from_row( (string) $row['system_type'], $owasp ),
				'created_at' => (string) $row['created_at'],
				'rules'      => $rules,
			);
		}

		return array(
			'data'  => $data,
			'total' => $total,
		);
	}

	/**
	 * Build WHERE SQL for the entries endpoint.
	 *
	 * Owns the table name as well as the predicate, so that neither statement it feeds can
	 * name the shared log without the owner filter — the same reason
	 * {@see RequestLogsRepository::build_where()} does. The owner comes first and is not a
	 * filter: the listing shows individual requests off a table the whole network writes to,
	 * so it is unconditional and everything after it is the caller's. Which rows it admits is
	 * {@see BlogScope::report_where()}'s answer, not this method's — the WAF is one firewall
	 * for the network and its page is the network admin's alone, so their entries list every
	 * blog's scored requests while a subsite's own reads keep to its rows.
	 *
	 * @param array<string, mixed> $filters
	 * @return array{0: string, 1: array<int,mixed>} The `WHERE` and its bound values, the
	 *         table identifier first.
	 *
	 * @phpstan-return array{0: literal-string, 1: array<int,mixed>}
	 */
	private function build_entries_where( array $filters ): array {
		global $wpdb;

		$conditions = array( BlogScope::report_where( 'r' ), 'r.`anomaly_score` > 0' );
		$params     = array( RequestLogsRepository::table() );

		if ( ! empty( $filters['date_from'] ) ) {
			$conditions[] = 'r.`created_at` >= %s';
			$params[]     = $filters['date_from'];
		}

		if ( ! empty( $filters['date_to'] ) ) {
			$conditions[] = 'r.`created_at` <= %s';
			$params[]     = $filters['date_to'];
		}

		if ( ! empty( $filters['ip'] ) ) {
			$conditions[] = 'r.`ip` LIKE %s';
			$params[]     = $wpdb->esc_like( $filters['ip'] ) . '%';
		}

		if ( ! empty( $filters['action'] ) ) {
			if ( 'block' === $filters['action'] ) {
				$conditions[] = 'r.`system_type` = %s';
				$params[]     = RequestLogType::SYSTEM_TYPE_CORAZA_WAF;
			} else {
				$conditions[] = 'r.`system_type` <> %s';
				$params[]     = RequestLogType::SYSTEM_TYPE_CORAZA_WAF;
			}
		}

		if ( ! empty( $filters['rule_id'] ) ) {
			$conditions[] = "JSON_CONTAINS(r.`details`, %s, '$.owasp.rules')";
			$params[]     = wp_json_encode( (int) $filters['rule_id'] );
		}

		return array( 'WHERE ' . implode( ' AND ', $conditions ), $params );
	}

	/**
	 * Block vs log split of the scored traffic.
	 *
	 * Read off the `system_type` breakdown: the raw query's `CASE WHEN system_type =
	 * 'coraza_waf'` becomes "the `coraza_waf` label is block, every other label —
	 * including the empty one — folds into log". Empty labels are kept for exactly
	 * that reason.
	 *
	 * @return array<int,array{period:string,series:string,count:int}>
	 */
	private function action_series( string $period ): array {
		$counts = array();

		foreach (
			TrafficAggregateQueries::dimension_series(
				$period,
				TrafficDimensions::DIM_SYSTEM_TYPE,
				TrafficMetrics::score_columns(),
				null,
				true
			) as $row
		) {
			$series = RequestLogType::SYSTEM_TYPE_CORAZA_WAF === $row['label'] ? 'block' : 'log';

			$counts[ $row['period'] ][ $series ] = ( $counts[ $row['period'] ][ $series ] ?? 0 )
				+ TrafficMetrics::scored_requests( $row );
		}

		return self::flatten_series( $counts );
	}

	/**
	 * Scored-request series for one column-backed dimension.
	 *
	 * With $top > 0 this is the two-step top-N pattern: rank over the whole window, then
	 * fetch the winners' series. Ranking happens in PHP because the scoped figure is a
	 * sum across four score columns and `dimension_totals()` orders by a single one; the
	 * candidate set stays small because its `HAVING` already drops labels with no scored
	 * traffic.
	 *
	 * @return array<int,array{period:string,series:string,count:int}>
	 */
	private function column_series( string $dimension, string $period, int $top ): array {
		$metrics = TrafficMetrics::score_columns();
		$labels  = null;

		if ( $top > 0 ) {
			$labels = self::rank_labels(
				self::scored_totals( TrafficAggregateQueries::dimension_totals( $period, $dimension, $metrics, 0, true ) ),
				$top
			);

			if ( empty( $labels ) ) {
				return array();
			}
		}

		$counts = array();
		foreach ( TrafficAggregateQueries::dimension_series( $period, $dimension, $metrics, $labels, true ) as $row ) {
			$series = (string) $row['label'];

			$counts[ $row['period'] ][ $series ] = ( $counts[ $row['period'] ][ $series ] ?? 0 )
				+ TrafficMetrics::scored_requests( $row );
		}

		return self::flatten_series( $counts );
	}

	/**
	 * Top-N matched-rule series, one series per rule ID.
	 *
	 * @return array<int,array{period:string,series:string,count:int}>
	 */
	private function rule_series( string $period, int $top ): array {
		return $this->rule_dimension_series(
			$period,
			self::rank_labels( $this->rule_totals( $period ), $top ),
			null
		);
	}

	/**
	 * Top-N rule-group series: rule counts folded onto their group description.
	 *
	 * The fold is a PHP one because the group lives in the rules table, not the aggregate
	 * — the rollup stores rule IDs, which keeps the dimension stable when a rule is
	 * re-categorised. Rules with no group (id <= 0) are dropped, as on the raw path.
	 *
	 * Groups rank by window total, then the series is fetched for *every* rule in a
	 * winning group, so a group's series sums its rules rather than taking its biggest.
	 *
	 * @return array<int,array{period:string,series:string,count:int}>
	 */
	private function group_series( string $period, int $top ): array {
		$rule_totals = $this->rule_totals( $period );
		$group_names = $this->rule_group_names( array_map( 'intval', array_keys( $rule_totals ) ) );

		$group_totals   = array();
		$rules_by_group = array();

		foreach ( $rule_totals as $rule_id => $count ) {
			$group = $group_names[ (int) $rule_id ] ?? null;
			if ( null === $group ) {
				continue;
			}

			$group_totals[ $group ]     = ( $group_totals[ $group ] ?? 0 ) + $count;
			$rules_by_group[ $group ][] = (string) $rule_id;
		}

		$labels    = array();
		$label_map = array();

		foreach ( self::rank_labels( $group_totals, $top ) as $group ) {
			foreach ( $rules_by_group[ $group ] ?? array() as $rule_id ) {
				$labels[]              = $rule_id;
				$label_map[ $rule_id ] = $group;
			}
		}

		return $this->rule_dimension_series( $period, $labels, $label_map );
	}

	/**
	 * Series over the OWASP-rule dimension for a label set, optionally relabelled.
	 *
	 * @param string[]                  $labels    Rule IDs as stored in the dimension.
	 * @param array<int|string,string>|null $label_map Rule ID => series name; null = the rule ID itself.
	 * @return array<int,array{period:string,series:string,count:int}>
	 */
	private function rule_dimension_series( string $period, array $labels, ?array $label_map ): array {
		if ( empty( $labels ) ) {
			return array();
		}

		$counts = array();
		foreach (
			TrafficAggregateQueries::dimension_series(
				$period,
				TrafficDimensions::DIM_RULE_OWASP,
				array( 'requests' ),
				$labels
			) as $row
		) {
			$label  = (string) $row['label'];
			$series = null === $label_map ? $label : ( $label_map[ $label ] ?? null );

			if ( null === $series ) {
				continue;
			}

			$counts[ $row['period'] ][ $series ] = ( $counts[ $row['period'] ][ $series ] ?? 0 ) + (int) $row['requests'];
		}

		return self::flatten_series( $counts );
	}

	/**
	 * Window totals per matched OWASP rule: rule ID => requests that matched it.
	 *
	 * @return array<int,int>
	 */
	private function rule_totals( string $period ): array {
		$totals = array();

		foreach (
			TrafficAggregateQueries::dimension_totals(
				$period,
				TrafficDimensions::DIM_RULE_OWASP,
				array( 'requests' )
			) as $row
		) {
			$rule_id = (int) $row['label'];
			if ( $rule_id > 0 ) {
				$totals[ $rule_id ] = (int) $row['requests'];
			}
		}

		return $totals;
	}

	/**
	 * Group description per rule ID, skipping rules with no group.
	 *
	 * @param int[] $rule_ids
	 * @return array<int,string>
	 */
	private function rule_group_names( array $rule_ids ): array {
		if ( empty( $rule_ids ) ) {
			return array();
		}

		$rule_map  = $this->rules->metadata_by_ids( $rule_ids );
		$group_map = $this->rules->group_descriptions();
		$names     = array();

		foreach ( $rule_ids as $rule_id ) {
			$group_id = (int) ( $rule_map[ $rule_id ]['owasp_group_id'] ?? 0 );
			if ( $group_id <= 0 ) {
				continue;
			}

			$names[ $rule_id ] = (string) ( $group_map[ $group_id ] ?? $group_id );
		}

		return $names;
	}

	/**
	 * Label => scored requests, for rows read with {@see TrafficMetrics::score_columns()}.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<string,int>
	 */
	private static function scored_totals( array $rows ): array {
		$totals = array();
		foreach ( $rows as $row ) {
			$totals[ (string) $row['label'] ] = TrafficMetrics::scored_requests( $row );
		}
		return $totals;
	}

	/**
	 * The $top biggest keys of a label => total map, ties broken on the label so the
	 * chart's series set does not shuffle between two equal-volume labels.
	 *
	 * @param array<int|string,int> $totals
	 * @return string[]
	 */
	private static function rank_labels( array $totals, int $top ): array {
		// Numeric-string keys (rule IDs) come back from array_keys() as ints.
		$labels = array_map( 'strval', array_keys( $totals ) );

		usort(
			$labels,
			static function ( string $a, string $b ) use ( $totals ): int {
				$diff = (int) ( $totals[ $b ] ?? 0 ) <=> (int) ( $totals[ $a ] ?? 0 );
				return 0 !== $diff ? $diff : strcmp( $a, $b );
			}
		);

		return array_slice( $labels, 0, max( 1, $top ) );
	}

	/**
	 * Flatten a period => series => count map onto the wire shape, ordered by period
	 * then series.
	 *
	 * @param array<string,array<string,int>> $counts
	 * @return array<int,array{period:string,series:string,count:int}>
	 */
	private static function flatten_series( array $counts ): array {
		$out = array();

		foreach ( $counts as $period_key => $series_counts ) {
			foreach ( $series_counts as $series => $count ) {
				$out[] = array(
					'period' => (string) $period_key,
					// Cast back to string: numeric-string series (rule IDs, numeric group
					// fallbacks) are coerced to int array keys, but the contract is string.
					'series' => (string) $series,
					'count'  => (int) $count,
				);
			}
		}

		usort(
			$out,
			static function ( array $a, array $b ): int {
				$period_cmp = strcmp( $a['period'], $b['period'] );
				return 0 !== $period_cmp ? $period_cmp : strcmp( $a['series'], $b['series'] );
			}
		);

		return $out;
	}

	/**
	 * The action OWASP took on a request: the mode it recorded, else the one its system type implies.
	 *
	 * @param mixed[] $owasp The OWASP section of the request's details.
	 */
	private function action_from_row( string $system_type, array $owasp ): string {
		if ( ! empty( $owasp['mode'] ) && in_array( $owasp['mode'], array( 'log', 'block' ), true ) ) {
			return $owasp['mode'];
		}

		return RequestLogType::SYSTEM_TYPE_CORAZA_WAF === $system_type ? 'block' : 'log';
	}

	/**
	 * Extract the OWASP section from a log entry's details payload.
	 *
	 * @param mixed $details
	 * @return mixed[]
	 */
	private function owasp_details( $details ): array {
		if ( is_string( $details ) && '' !== $details ) {
			$decoded = json_decode( $details, true );
			$details = is_array( $decoded ) ? $decoded : array();
		}

		if ( ! is_array( $details ) ) {
			return array();
		}

		$owasp = $details['owasp'] ?? array();
		return is_array( $owasp ) ? $owasp : array();
	}

	/**
	 * Return matched OWASP rule IDs from decoded details.
	 *
	 * @param mixed[] $owasp
	 * @return int[]
	 */
	private function rule_ids_from_owasp( array $owasp ): array {
		if ( empty( $owasp['rules'] ) || ! is_array( $owasp['rules'] ) ) {
			return array();
		}

		return array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $rule_id ): int {
							return (int) $rule_id;
						},
						$owasp['rules']
					),
					static function ( int $id ): bool {
						return 0 !== $id;
					}
				)
			)
		);
	}

	/**
	 * Read one value, preparing the statement when it has values to bind.
	 *
	 * @param array<int, mixed> $params
	 * @phpstan-param literal-string $sql
	 */
	private function db_get_var( string $sql, array $params ): ?string {
		global $wpdb;

		if ( empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			return $wpdb->get_var( $sql );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $wpdb->get_var( Sql::prepare( $sql, ...$params ) );
	}

	/**
	 * Read result rows, preparing the statement when it has values to bind.
	 *
	 * @param array<int, mixed> $params
	 * @return array<int, array<string, mixed>>
	 * @phpstan-param literal-string $sql
	 */
	private function db_get_results( string $sql, array $params ): array {
		global $wpdb;

		if ( empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$result = $wpdb->get_results( $sql, ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$result = $wpdb->get_results( Sql::prepare( $sql, ...$params ), ARRAY_A );
		}

		return is_array( $result ) ? $result : array();
	}
}
