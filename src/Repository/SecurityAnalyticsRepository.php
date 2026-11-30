<?php
namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;
use Durabl\Plugin\Tools\Analytics\TrafficMetrics;
use Durabl\Plugin\Tools\Analytics\WindowComparison;
use Durabl\Plugin\Tools\StableSort;

defined( 'ABSPATH' ) || exit;

/**
 * Read model for the Security / Events / Attack-analytics pages.
 *
 * Like the other analytics repositories, every method reads the pre-aggregated
 * tables and only those: `request_logs` holds minutes of history at real traffic,
 * so it cannot answer any window this section offers.
 *
 * **Two counters, deliberately.** An *event* (`waf_events`) is anything the WAF
 * noticed, a *threat* (`threats`) a request some layer blocked or challenged; with
 * OWASP in LOG mode every scored request separates them, so the `events_*` and
 * `threats_*` reports must never share a counter. Both are stored as columns
 * precisely so neither has to intersect `system_type` with another dimension — see
 * Tools/Analytics/CLAUDE.md.
 *
 * {@see self::attack_analytics()} is the one report whose score buckets do not come
 * from `traffic_totals`; its docblock explains why.
 */
class SecurityAnalyticsRepository {

	/**
	 * Maps API source parameter names to physical column names.
	 * User-supplied source values are resolved through this map — never interpolated directly.
	 */
	private const SOURCE_COLS = array(
		'remote_addr'              => 'ip',
		'geoip2_data_country_code' => 'country',
		'uri'                      => 'path',
		'http_referer'             => 'referer',
		'server_protocol'          => 'http_version',
		'status'                   => 'response_status',
		'source_browser'           => 'browser',
		'source_operating_system'  => 'os',
		'source_device_type'       => 'device_type',
		'ssl_protocol'             => 'ssl_protocol',
		'x_requested_with'         => 'x_requested_with',
	);

	/**
	 * Sources where an empty string is a meaningful value and must not be filtered out.
	 * ssl_protocol = '' means plain HTTP (no TLS).
	 * x_requested_with = '' means the header was absent; shown as 'Unknown' (see SOURCES_UNKNOWN_EMPTY).
	 */
	private const SOURCES_ALLOW_EMPTY = array( 'ssl_protocol', 'x_requested_with' );

	/**
	 * Subset of SOURCES_ALLOW_EMPTY where an empty label should be replaced with 'Unknown'
	 * in the result rather than passed through as an empty string.
	 */
	private const SOURCES_UNKNOWN_EMPTY = array( 'x_requested_with' );

	/**
	 * Maps events summary API source names to physical columns. system_type is handled
	 * separately, through {@see self::verdict_series()}.
	 */
	private const EVENTS_SUMMARY_COLS = array(
		'host'                     => 'host',
		'geoip2_data_country_code' => 'country',
		'remote_addr'              => 'ip',
		'uri'                      => 'path',
		'request_method'           => 'method',
		'server_protocol'          => 'http_version',
	);

	/** Maps events source cards to physical columns. rule_action is handled separately. */
	private const EVENTS_SOURCE_COLS = array(
		'user_agent'     => 'user_agent',
		'ip'             => 'ip',
		'referer'        => 'referer',
		'host'           => 'host',
		'uri'            => 'path',
		'country'        => 'country',
		'request_method' => 'method',
	);

	/**
	 * Physical column => rollup dimension key, for every column the three source maps
	 * above resolve to. The rollup names its dimensions after the columns, so this is an
	 * identity map — spelled out because {@see TrafficAggregateQueries} whitelists
	 * against {@see TrafficDimensions::all()}, where an unmapped column returns an empty
	 * report instead of failing.
	 */
	private const COLUMN_DIMENSION = array(
		'ip'               => TrafficDimensions::DIM_IP,
		'country'          => TrafficDimensions::DIM_COUNTRY,
		'path'             => TrafficDimensions::DIM_PATH,
		'referer'          => TrafficDimensions::DIM_REFERER,
		'http_version'     => TrafficDimensions::DIM_HTTP_VERSION,
		'response_status'  => TrafficDimensions::DIM_RESPONSE_STATUS,
		'browser'          => TrafficDimensions::DIM_BROWSER,
		'os'               => TrafficDimensions::DIM_OS,
		'device_type'      => TrafficDimensions::DIM_DEVICE_TYPE,
		'ssl_protocol'     => TrafficDimensions::DIM_SSL_PROTOCOL,
		'x_requested_with' => TrafficDimensions::DIM_X_REQUESTED_WITH,
		'host'             => TrafficDimensions::DIM_HOST,
		'method'           => TrafficDimensions::DIM_METHOD,
		'user_agent'       => TrafficDimensions::DIM_USER_AGENT,
	);

	/**
	 * Verdict sets => the rule dimension the rollup pre-scoped for them.
	 *
	 * `details.rule_id` only resolves against a rule table together with the
	 * verdict that produced it, so the rollup stores one dimension per scope
	 * ({@see TrafficDimensions::rule_scope()}) rather than a single rule dimension
	 * that would mix custom-rule and rate-limit ids.
	 */
	private const RULE_DIMENSIONS = array(
		TrafficDimensions::DIM_RULE_CUSTOM,
		TrafficDimensions::DIM_RULE_RATE_LIMIT,
	);

	/**
	 * API source parameter names accepted by traffic_by_source().
	 *
	 * @return string[]
	 */
	public static function supported_sources(): array {
		return array_keys( self::SOURCE_COLS );
	}

	/**
	 * API source parameter names accepted by events_summary().
	 *
	 * @return string[]
	 */
	public static function supported_event_summary_sources(): array {
		return array_merge( array_keys( self::EVENTS_SUMMARY_COLS ), array( 'system_type' ) );
	}

	/**
	 * API keys returned by events_by_source().
	 *
	 * @return string[]
	 */
	public static function supported_event_source_keys(): array {
		return array_merge( array_keys( self::EVENTS_SOURCE_COLS ), array( 'rule_action', 'custom_rules', 'rate_limits' ) );
	}

	// ── Security traffic ─────────────────────────────────────────────────────────

	/**
	 * Blocked vs passed request counts per interval. Gap-filling left to the service.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,total_block:int,total_pass:int}>
	 */
	public function traffic_overview( string $period ): array {
		// `threats` already is "system_type != proxy", so the passed count is the
		// remainder — no per-verdict breakdown needed for a two-way split.
		return array_map(
			static function ( array $row ): array {
				return array(
					'period'      => $row['period'],
					'total_block' => (int) $row['threats'],
					'total_pass'  => max( 0, (int) $row['requests'] - (int) $row['threats'] ),
				);
			},
			TrafficAggregateQueries::totals_series( $period, array( 'requests', 'threats' ) )
		);
	}

	/**
	 * Top-N time-series breakdown by a single source column. Gap-filling left to the service.
	 * Empty-string values are excluded unless the source is in SOURCES_ALLOW_EMPTY.
	 *
	 * @param string $source One of the SOURCE_COLS keys.
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @param int    $top    Number of top values to include.
	 * @return array<int,array{period:string,source_action:string,total:int,source:string}>
	 */
	public function traffic_by_source( string $source, string $period, int $top = 5 ): array {
		$col = self::SOURCE_COLS[ $source ] ?? null;
		if ( null === $col ) {
			return array();
		}

		$exclude_empty = ! in_array( $source, self::SOURCES_ALLOW_EMPTY, true );

		$unknown_empty = in_array( $source, self::SOURCES_UNKNOWN_EMPTY, true );

		$rows = $this->top_dimension_series( self::COLUMN_DIMENSION[ $col ], $period, 'requests', max( 1, $top ), ! $exclude_empty );

		return array_map(
			function ( array $row ) use ( $unknown_empty, $source ): array {
				return array(
					'period'        => $row['period'],
					'source_action' => ( $unknown_empty && '' === $row['label'] ) ? 'Unknown' : $row['label'],
					'total'         => $row['value'],
					'source'        => $source,
				);
			},
			$rows
		);
	}

	/**
	 * WAF system-type breakdown per interval. Gap-filling left to the service.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,source_action:string,total:int,source:string}>
	 */
	public function traffic_by_system_type( string $period ): array {
		return array_map(
			static function ( array $row ): array {
				return array(
					'period'        => $row['period'],
					'source_action' => $row['label'],
					'total'         => $row['requests'],
					'source'        => 'system_type',
				);
			},
			$this->verdict_series( $period, 'requests' )
		);
	}

	// ── Threats ──────────────────────────────────────────────────────────────────

	/**
	 * Threats (blocked + challenged) grouped by WAF source type and time bucket.
	 *
	 * Returns a map: system_type => { total, data: [{period, label, value}] }.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<string,array{total:int,data:array<int,array{period:string,label:string,value:int}>}>
	 */
	public function threats_by_type( string $period ): array {
		$grouped = array();

		foreach ( $this->verdict_series( $period, 'requests' ) as $row ) {
			$label = $row['label'];
			if ( ! isset( $grouped[ $label ] ) ) {
				$grouped[ $label ] = array(
					'total' => 0,
					'data'  => array(),
				);
			}
			// A window's request count is far below PHP_INT_MAX, so the sum stays an int.
			$grouped[ $label ]['total']  = (int) ( $grouped[ $label ]['total'] + $row['requests'] );
			$grouped[ $label ]['data'][] = array(
				'period' => $row['period'],
				'label'  => $label,
				'value'  => $row['requests'],
			);
		}

		return $grouped;
	}

	/**
	 * Threats (blocked + challenged) grouped by country for the given period.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @param int    $limit  Max rows to return. 0 means unlimited.
	 * @return array<int,array{label:string,percentage:float,value:int,total_users:int,total_requests:int}>
	 */
	public function threats_by_country( string $period, int $limit = 0 ): array {
		return $this->threats_by_dimension( 'country', $period, true, $limit );
	}

	/**
	 * Threats (blocked + challenged) grouped by browser for the given period.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @param int    $limit  Max rows to return. 0 means unlimited.
	 * @return array<int,array{label:string,percentage:float,value:int}>
	 */
	public function threats_by_browser( string $period, int $limit = 0 ): array {
		return $this->threats_by_dimension( 'browser', $period, false, $limit );
	}

	/**
	 * Shared read for threats_by_country() and threats_by_browser().
	 *
	 * `value` reads `threats`, not `waf_events`: this card counts requests the WAF acted
	 * on, and a scored request it let through is not one. `total_users` comes from
	 * `traffic_visitors`, the only place the `country x visitor` intersection exists,
	 * scoped by the same counter for the same reason.
	 *
	 * @param key-of<self::COLUMN_DIMENSION> $col        Column to group by ('country' or 'browser').
	 * @param string                         $period     One of the ANALYTICS_PERIODS values.
	 * @param bool                           $with_users When true, the row also carries total_users (distinct
	 *                                                   threatening visitors) and total_requests (all traffic
	 *                                                   for the label, not only the threatening part).
	 * @param int                            $limit      Max rows to return. 0 means unlimited.
	 * @return ($with_users is true ? array<int,array{label:string,percentage:float,value:int,total_users:int,total_requests:int}> : array<int,array{label:string,percentage:float,value:int}>)
	 */
	private function threats_by_dimension( string $col, string $period, bool $with_users, int $limit = 0 ): array {
		$metrics = $with_users ? array( 'threats', 'requests' ) : array( 'threats' );
		$rows    = TrafficAggregateQueries::dimension_totals( $period, self::COLUMN_DIMENSION[ $col ], $metrics );

		// A label with traffic but no threats is not a row on this card.
		$rows = array_values(
			array_filter(
				$rows,
				static function ( array $row ): bool {
					return $row['threats'] > 0;
				}
			)
		);

		$users = $with_users ? TrafficAggregateQueries::threat_visitors_by_country( $period ) : array();
		$total = array_sum( array_column( $rows, 'threats' ) );

		// Cap after the grand total is known, so each percentage stays a share of
		// all threats rather than of the truncated subset.
		if ( $limit > 0 ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		return array_map(
			static function ( array $row ) use ( $total, $with_users, $users ): array {
				$entry = array(
					'label'      => $row['label'],
					'percentage' => $total > 0 ? round( $row['threats'] * 100.0 / $total, 2 ) : 0.0,
					'value'      => $row['threats'],
				);
				if ( $with_users ) {
					$entry['total_users']    = (int) ( $users[ $row['label'] ] ?? 0 );
					$entry['total_requests'] = $row['requests'];
				}
				return $entry;
			},
			$rows
		);
	}

	/**
	 * Top threat statistics for the given period.
	 *
	 * Returns a map with up to six keys:
	 *   count    — total threats in the period vs last calendar month
	 *   blocked  — requests a layer refused outright (challenges are threats, not blocks)
	 *   requests — every request of the window, the denominator of a share of traffic
	 *   country  — top threat-source country with last-month comparison
	 *   type     — top system_type (no last-month breakdown for this dimension)
	 *   browser  — top threat-source browser with last-month comparison
	 *
	 * The window totals, the per-dimension winners and the calendar-month comparison
	 * are each a single grouped read of an aggregate tier.
	 *
	 * `last_month_total` deliberately reads `d1` regardless of the reporting
	 * period: it is a fixed calendar window far beyond what the finer tiers keep.
	 *
	 * `prev_total` is the same count over the window of the same length right before
	 * ({@see WindowComparison}), set on `count`, `blocked`, `country` and `browser`; null on
	 * `requests` and `type`, and on every bucket where the period is not compared or no
	 * retained tier holds that window.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<string,array{label:string,total:int,last_month_total:int,prev_total:int|null,data:array<int,array{period:string,value:int}>}>
	 */
	public function top_threats( string $period ): array {
		$window           = TrafficAggregateQueries::totals_window( $period, array( 'threats', 'requests' ) );
		$total_period     = $window['threats'] ?? 0;
		$total_last_month = TrafficAggregateQueries::last_month_totals( '', '', array( 'threats' ) )['threats'] ?? 0;

		$result = array(
			'count' => array(
				'label'            => 'total_threats',
				'total'            => $total_period,
				'last_month_total' => $total_last_month,
				'prev_total'       => WindowComparison::is_compared( $period )
					? ( TrafficAggregateQueries::totals_window( $period, array( 'threats' ), true )['threats'] ?? 0 )
					: null,
				'data'             => TrafficAggregateQueries::as_value_series(
					// Threat-scoped: an interval with traffic but no threats is
					// absent from this series, not a zero point.
					TrafficAggregateQueries::totals_series( $period, array( 'threats' ), true ),
					'threats'
				),
			),
		);

		$result['blocked']  = $this->blocked_bucket( $period );
		$result['requests'] = array(
			'label'            => 'total_requests',
			'total'            => $window['requests'] ?? 0,
			'last_month_total' => 0,
			'prev_total'       => null,
			'data'             => TrafficAggregateQueries::as_value_series(
				TrafficAggregateQueries::totals_series( $period, array( 'requests' ) ),
				'requests'
			),
		);

		$cards = array(
			'country' => TrafficDimensions::DIM_COUNTRY,
			'type'    => TrafficDimensions::DIM_SYSTEM_TYPE,
			'browser' => TrafficDimensions::DIM_BROWSER,
		);

		foreach ( $cards as $key => $dimension ) {
			$winner = $this->top_threat_label( $period, $dimension );
			if ( null === $winner ) {
				continue;
			}

			// The panel exposes no last-month breakdown for the verdict card, so
			// this reports 0 there — that is the contract, not a missing read.
			$last_month = 'type' === $key
				? 0
				: ( TrafficAggregateQueries::last_month_totals( $dimension, $winner['label'], array( 'threats' ) )['threats'] ?? 0 );

			$result[ $key ] = array(
				'label'            => $winner['label'],
				'total'            => $winner['threats'],
				'last_month_total' => $last_month,
				// The leader's own count a window back, whatever led then; the verdict card has none.
				'prev_total'       => 'type' === $key
					? null
					: $this->previous_label_total( $period, $dimension, array( $winner['label'] ), 'threats' ),
				'data'             => TrafficAggregateQueries::as_value_series(
					TrafficAggregateQueries::dimension_label_series( $period, $dimension, $winner['label'], array( 'threats' ) ),
					'threats'
				),
			);
		}

		return $result;
	}

	/**
	 * Requests by the action applied to them: blocked, challenged, allowed (every
	 * other request) and all requests, each with the window before it when asked.
	 *
	 * Counted off the `system_type` dimension, never `waf_events`: OWASP in LOG mode
	 * records `proxy`, so a log-only match is an allowed request. The block and the
	 * challenge verdicts partition every type but `proxy`, which is what makes
	 * `requests − blocked − challenged` the allowed ones; it is clamped because the
	 * two tables are read on different tiers of one window.
	 *
	 * The previous window is read from the first dimensions tier that retains it
	 * whole ({@see AnalyticsTier::previous_window_resolution()}), on that tier's
	 * snapped edges, and the requests on the same edges — so the four previous
	 * figures describe one window. No such tier, no previous figures.
	 *
	 * @param string $period        One of the ANALYTICS_PERIODS values.
	 * @param bool   $with_previous Read the previous window too.
	 * @return array<string,array{total:int,prev_total:int|null}> Keyed blocked, challenged, allowed, requests.
	 */
	public function events_totals( string $period, bool $with_previous ): array {
		$labels  = array_merge( RequestLogType::SYSTEM_TYPES_BLOCK, RequestLogType::SYSTEM_TYPES_CHALLENGE );
		$current = self::action_counts(
			TrafficAggregateQueries::dimension_label_sums( $period, TrafficDimensions::DIM_SYSTEM_TYPE, $labels, 'requests' ),
			TrafficAggregateQueries::totals_window( $period, array( 'requests' ) )['requests'] ?? 0
		);

		$previous = null;
		$edges    = $with_previous ? WindowComparison::previous_edges( AnalyticsTier::KIND_DIMENSIONS, $period ) : null;
		if ( null !== $edges ) {
			$resolution = $edges['resolution'];
			// Totals keep no `m5` tier; its edges are minute-aligned, so `m1` reads the same window.
			$totals_resolution = AnalyticsTier::RES_M5 === $resolution ? AnalyticsTier::RES_M1 : $resolution;

			$previous = self::action_counts(
				TrafficAggregateQueries::dimension_label_sums_between( TrafficDimensions::DIM_SYSTEM_TYPE, $labels, $resolution, $edges['from'], $edges['until'], 'requests' ),
				TrafficAggregateQueries::totals_between( $totals_resolution, $edges['from'], $edges['until'], array( 'requests' ) )['requests'] ?? 0
			);
		}

		$totals = array();
		foreach ( $current as $key => $total ) {
			$totals[ $key ] = array(
				'total'      => $total,
				'prev_total' => null === $previous ? null : $previous[ $key ],
			);
		}

		return $totals;
	}

	/**
	 * Fold per-verdict sums into the four action counts.
	 *
	 * @param array<string,int> $by_type system_type => requests.
	 * @return array{blocked:int,challenged:int,allowed:int,requests:int}
	 */
	private static function action_counts( array $by_type, int $requests ): array {
		$blocked    = (int) array_sum( array_intersect_key( $by_type, array_flip( RequestLogType::SYSTEM_TYPES_BLOCK ) ) );
		$challenged = (int) array_sum( array_intersect_key( $by_type, array_flip( RequestLogType::SYSTEM_TYPES_CHALLENGE ) ) );

		return array(
			'blocked'    => $blocked,
			'challenged' => $challenged,
			'allowed'    => max( 0, $requests - $blocked - $challenged ),
			'requests'   => $requests,
		);
	}

	/**
	 * Requests a layer refused outright: the `system_type` rows of the block
	 * verdicts. OWASP in LOG mode records a `proxy` verdict, so what is counted
	 * is the action applied, not the rule that matched. The dimension holds every
	 * verdict — fewer labels than top-K ever cuts — so its sum is exact.
	 *
	 * @return array{label:string,total:int,last_month_total:int,prev_total:int|null,data:array<int,array{period:string,value:int}>}
	 */
	private function blocked_bucket( string $period ): array {
		$per_period = array();
		foreach (
			TrafficAggregateQueries::dimension_series(
				$period,
				TrafficDimensions::DIM_SYSTEM_TYPE,
				array( 'requests' ),
				RequestLogType::SYSTEM_TYPES_BLOCK
			) as $row
		) {
			$key                = (string) $row['period'];
			$per_period[ $key ] = ( $per_period[ $key ] ?? 0 ) + (int) $row['requests'];
		}

		$data = array();
		foreach ( $per_period as $key => $value ) {
			$data[] = array(
				'period' => $key,
				'value'  => $value,
			);
		}

		return array(
			'label'            => 'total_blocked',
			'total'            => (int) array_sum( $per_period ),
			'last_month_total' => 0,
			'prev_total'       => $this->previous_label_total( $period, TrafficDimensions::DIM_SYSTEM_TYPE, RequestLogType::SYSTEM_TYPES_BLOCK, 'requests' ),
			'data'             => $data,
		);
	}

	/**
	 * One metric summed over some labels of a dimension in the window before the
	 * current one, on the edges of the tier that holds it whole; null when the period
	 * is not compared or no retained tier does ({@see WindowComparison::previous_edges()}).
	 *
	 * @param string[] $labels
	 */
	private function previous_label_total( string $period, string $dimension, array $labels, string $metric ): ?int {
		$edges = WindowComparison::previous_edges( AnalyticsTier::KIND_DIMENSIONS, $period );
		if ( null === $edges ) {
			return null;
		}

		return (int) array_sum(
			TrafficAggregateQueries::dimension_label_sums_between( $dimension, $labels, $edges['resolution'], $edges['from'], $edges['until'], $metric )
		);
	}

	/**
	 * Highest-threat label of a dimension in the window, or null when nothing was
	 * blocked or challenged.
	 *
	 * The zero check is what keeps the `proxy` row out of the verdict card: its
	 * `threats` counter is 0 by definition, so a window with no threats at all
	 * would otherwise crown it with a total of zero — a card that must not appear
	 * when nothing was blocked.
	 *
	 * @return array{label:string,threats:int}|null
	 */
	private function top_threat_label( string $period, string $dimension ): ?array {
		$rows = TrafficAggregateQueries::dimension_totals( $period, $dimension, array( 'threats' ), 1 );

		if ( empty( $rows ) || $rows[0]['threats'] <= 0 ) {
			return null;
		}

		return array(
			'label'   => $rows[0]['label'],
			'threats' => $rows[0]['threats'],
		);
	}

	// ── Security events ───────────────────────────────────────────────────────────

	/**
	 * Block and challenge counts per interval. Gap-filling left to the service.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,block:int,challenge:int}>
	 */
	public function events_by_action( string $period ): array {
		$by_period = array();

		foreach ( $this->verdict_series( $period, 'requests' ) as $row ) {
			$iso = $row['period'];
			if ( ! isset( $by_period[ $iso ] ) ) {
				$by_period[ $iso ] = array(
					'period'    => $iso,
					'block'     => 0,
					'challenge' => 0,
				);
			}

			$slot = in_array( $row['label'], RequestLogType::SYSTEM_TYPES_CHALLENGE, true ) ? 'challenge' : 'block';
			// A window's request count is far below PHP_INT_MAX, so the sum stays an int.
			$by_period[ $iso ][ $slot ] = (int) ( $by_period[ $iso ][ $slot ] + $row['requests'] );
		}

		return array_values( $by_period );
	}

	/**
	 * Flat totals by normalized WAF verdict in the given period.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{field:string,total:int}>
	 */
	public function events_by_service( string $period ): array {
		$totals = $this->verdict_totals( $period );
		StableSort::arsort( $totals );

		$rows = array();
		foreach ( $totals as $field => $total ) {
			$rows[] = array(
				'field' => (string) $field,
				'total' => $total,
			);
		}

		return $rows;
	}

	/**
	 * Top events summary series by selected dimension.
	 *
	 * @param string $source One of supported_event_summary_sources().
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @param int    $top    Number of top values to include for high-cardinality dimensions.
	 * @return array<int,array{period:string,source_action:string,total:int,source:string}>
	 */
	public function events_summary( string $source, string $period, int $top = 5 ): array {
		if ( 'system_type' === $source ) {
			return $this->events_summary_by_verdict( $period );
		}

		$col = self::EVENTS_SUMMARY_COLS[ $source ] ?? null;
		if ( null === $col ) {
			return array();
		}

		return array_map(
			static function ( array $row ) use ( $source ): array {
				return array(
					'period'        => $row['period'],
					'source_action' => $row['label'],
					'total'         => $row['value'],
					'source'        => $source,
				);
			},
			$this->top_dimension_series( self::COLUMN_DIMENSION[ $col ], $period, 'waf_events', max( 1, $top ), false )
		);
	}

	/**
	 * Top-N flat totals for one simple events source dimension.
	 *
	 * @param string $key    One of EVENTS_SOURCE_COLS keys.
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @param int    $top    Number of top values to include.
	 * @return array<int,array{label:string,total:int}>
	 */
	public function events_source_dimension( string $key, string $period, int $top = 5 ): array {
		$col = self::EVENTS_SOURCE_COLS[ $key ] ?? null;
		if ( null === $col ) {
			return array();
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'label' => $row['label'],
					'total' => $row['waf_events'],
				);
			},
			TrafficAggregateQueries::dimension_totals(
				$period,
				self::COLUMN_DIMENSION[ $col ],
				array( 'waf_events' ),
				max( 1, $top )
			)
		);
	}

	/**
	 * Top-N flat totals by normalized WAF verdict.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @param int    $top    Number of top values to include.
	 * @return array<int,array{label:string,total:int}>
	 */
	public function events_source_rule_action( string $period, int $top = 5 ): array {
		$totals = $this->verdict_totals( $period );
		StableSort::arsort( $totals );

		$rows = array();
		foreach ( array_slice( $totals, 0, max( 1, $top ), true ) as $label => $total ) {
			$rows[] = array(
				'label' => (string) $label,
				'total' => $total,
			);
		}

		return $rows;
	}

	/**
	 * Top-N flat totals by details.rule_id for selected verdicts.
	 *
	 * The rollup materialises one rule dimension per verdict scope, so the verdict set
	 * must match a scope exactly — a set matching none returns nothing rather than an
	 * approximation ({@see self::rule_dimension_for()}).
	 *
	 * @param string[] $system_types RequestLogType system_type values.
	 * @param string   $period       One of the ANALYTICS_PERIODS values.
	 * @param int      $top          Number of top values to include.
	 * @return array<int,array{rule_id:string,total:int}>
	 */
	public function events_source_by_rule( array $system_types, string $period, int $top = 5 ): array {
		$system_types = array_values(
			array_filter(
				$system_types,
				static function ( string $type ): bool {
					return in_array( $type, RequestLogType::SYSTEM_TYPES, true );
				}
			)
		);
		if ( empty( $system_types ) ) {
			return array();
		}

		$dimension = self::rule_dimension_for( $system_types );
		if ( null === $dimension ) {
			return array();
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'rule_id' => $row['label'],
					'total'   => $row['requests'],
				);
			},
			TrafficAggregateQueries::dimension_totals( $period, $dimension, array( 'requests' ), max( 1, $top ) )
		);
	}

	/**
	 * Events summary for the normalized verdict label. No top-N subquery is needed:
	 * the verdict cardinality is fixed and small.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,source_action:string,total:int,source:string}>
	 */
	private function events_summary_by_verdict( string $period ): array {
		$rows = array();

		foreach ( $this->verdict_series( $period, 'waf_events', true ) as $row ) {
			$rows[] = array(
				'period'        => $row['period'],
				'source_action' => $row['label'],
				'total'         => $row['waf_events'],
				'source'        => 'system_type',
			);
		}

		return $rows;
	}

	// ── Attack analytics ─────────────────────────────────────────────────────────

	/**
	 * OWASP anomaly-score distribution per interval. Gap-filling left to the service.
	 *
	 * Scope: only OWASP rows the WAF *blocked* carry a score — OWASPFirewall marks
	 * system_type=coraza_waf with the anomaly score solely in BLOCK mode, and only once
	 * the score crossed anomaly_threshold. So this chart is the score distribution of
	 * WAF-blocked requests, not of all scored traffic (which matches the go-web-server
	 * overview). Two consequences that look like bugs and are not: in LOG mode no row
	 * is coraza_waf, so the window reads as entirely clean; and likely_clean (1–4) stays
	 * empty at the default threshold of 5, filling only if an admin lowers it.
	 *
	 * The score buckets come from the `coraza_waf` row of `traffic_dimensions`, **not**
	 * `traffic_totals.score_*`, which counts every scored row including those OWASP let
	 * through — reaching for the convenient columns is the easiest way to make this page
	 * disagree with the rest of the section. Only the bucket total is a totals read,
	 * since clean = total − the four buckets.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{period:string,clean:int,likely_clean:int,suspicious:int,likely_attack:int,confirmed_attack:int}>
	 */
	public function attack_analytics( string $period ): array {
		$scored = array();
		foreach (
			TrafficAggregateQueries::dimension_label_series(
				$period,
				TrafficDimensions::DIM_SYSTEM_TYPE,
				RequestLogType::SYSTEM_TYPE_CORAZA_WAF,
				TrafficMetrics::score_columns()
			) as $row
		) {
			$scored[ $row['period'] ] = $row;
		}

		$result = array();
		foreach ( TrafficAggregateQueries::totals_series( $period, array( 'requests' ) ) as $row ) {
			$buckets = $scored[ $row['period'] ] ?? array();

			$likely_clean     = (int) ( $buckets['score_1_4'] ?? 0 );
			$suspicious       = (int) ( $buckets['score_5_9'] ?? 0 );
			$likely_attack    = (int) ( $buckets['score_10_14'] ?? 0 );
			$confirmed_attack = (int) ( $buckets['score_15p'] ?? 0 );

			$result[] = array(
				'period'           => $row['period'],
				'clean'            => max( 0, (int) $row['requests'] - $likely_clean - $suspicious - $likely_attack - $confirmed_attack ),
				'likely_clean'     => $likely_clean,
				'suspicious'       => $suspicious,
				'likely_attack'    => $likely_attack,
				'confirmed_attack' => $confirmed_attack,
			);
		}

		return $result;
	}

	/**
	 * Per-interval `system_type` breakdown, normalised the way the security pages
	 * report verdicts: an OWASP log row (proxy + score > 0) is a `coraza_waf` event.
	 *
	 * The `proxy` label is where the two scopes diverge. Its rows are plain
	 * traffic, so for a threat-scoped read ($normalize = false) it is dropped
	 * outright. For an event-scoped read its `waf_events` counter holds exactly
	 * the proxied requests OWASP scored, so it is folded into `coraza_waf` instead.
	 *
	 * @param string $metric    'requests' (threat scope) or 'waf_events' (event scope).
	 * @param bool   $normalize Fold the proxy row into `coraza_waf` rather than drop it.
	 * @return array<int,array<string,mixed>> Each row: period, label, <metric>.
	 */
	private function verdict_series( string $period, string $metric, bool $normalize = false ): array {
		$merged = array();

		foreach (
			TrafficAggregateQueries::dimension_series(
				$period,
				TrafficDimensions::DIM_SYSTEM_TYPE,
				array( $metric ),
				null,
				true
			) as $row
		) {
			$label = (string) $row['label'];
			$value = (int) $row[ $metric ];

			if ( RequestLogType::SYSTEM_TYPE_PROXY === $label ) {
				if ( ! $normalize ) {
					continue;
				}
				$label = RequestLogType::SYSTEM_TYPE_CORAZA_WAF;
			}

			if ( $value <= 0 ) {
				continue;
			}

			$key = $row['period'] . "\0" . $label;

			if ( isset( $merged[ $key ] ) ) {
				$merged[ $key ][ $metric ] += $value;
				continue;
			}

			$merged[ $key ] = array(
				'period' => $row['period'],
				'label'  => $label,
				$metric  => $value,
			);
		}

		return array_values( $merged );
	}

	/**
	 * Window totals per normalised verdict label, event-scoped.
	 *
	 * @return array<string,int>
	 */
	private function verdict_totals( string $period ): array {
		$totals = array();

		foreach (
			TrafficAggregateQueries::dimension_totals(
				$period,
				TrafficDimensions::DIM_SYSTEM_TYPE,
				array( 'waf_events' ),
				0,
				true
			) as $row
		) {
			$value = $row['waf_events'];
			if ( $value <= 0 ) {
				continue;
			}

			$label = RequestLogType::SYSTEM_TYPE_PROXY === $row['label']
				? RequestLogType::SYSTEM_TYPE_CORAZA_WAF
				: $row['label'];

			// A window's event count is far below PHP_INT_MAX, so the sum stays an int.
			$totals[ $label ] = (int) ( ( $totals[ $label ] ?? 0 ) + $value );
		}

		return $totals;
	}

	/**
	 * Two-step top-N series over one dimension: rank the labels across the window,
	 * then fetch the series for the winners only. Ranking per bucket instead would
	 * put a label that appeared in a single interval on the chart.
	 *
	 * @return array<int,array{period:string,label:string,value:int}>
	 */
	private function top_dimension_series( string $dimension, string $period, string $metric, int $top, bool $allow_empty ): array {
		$labels = array_column(
			TrafficAggregateQueries::dimension_totals( $period, $dimension, array( $metric ), $top, $allow_empty ),
			'label'
		);

		if ( empty( $labels ) ) {
			return array();
		}

		return array_map(
			static function ( array $row ) use ( $metric ): array {
				return array(
					'period' => $row['period'],
					'label'  => $row['label'],
					'value'  => $row[ $metric ],
				);
			},
			TrafficAggregateQueries::dimension_series( $period, $dimension, array( $metric ), $labels, $allow_empty )
		);
	}

	/**
	 * The rule dimension the rollup pre-scoped for a verdict set, or null when the
	 * set does not match one exactly.
	 *
	 * A partial match must fail rather than approximate: the aggregate row set is
	 * scoped to the *whole* verdict list, so answering a narrower request from it
	 * would over-count.
	 *
	 * @param string[] $system_types
	 */
	private static function rule_dimension_for( array $system_types ): ?string {
		sort( $system_types );

		foreach ( self::RULE_DIMENSIONS as $dimension ) {
			$scope = TrafficDimensions::rule_scope( $dimension );
			sort( $scope );

			if ( $scope === $system_types ) {
				return $dimension;
			}
		}

		return null;
	}
}
