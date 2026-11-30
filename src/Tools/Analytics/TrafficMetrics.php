<?php

namespace Durabl\Plugin\Tools\Analytics;

use Durabl\Plugin\Repository\Query\RequestLogMetrics;

defined( 'ABSPATH' ) || exit;

/**
 * The counter columns every traffic aggregate row carries, and the SQL that fills
 * them. Fold mechanics live in {@see MetricColumns}.
 *
 * Metrics are columns, not rows, so one aggregate row answers every report and
 * each read collapses to `SUM(<column>)`. All of them are additive; distinct
 * visitors are not, and live in the visitors table instead.
 *
 * `waf_events` and `threats` are different populations, not a redundancy — see
 * Tools/Analytics/CLAUDE.md. Conditions come from {@see RequestLogMetrics} so a
 * rollup counter and the live query it replaces cannot disagree.
 *
 * Every expression is a hardcoded constant routed through `$wpdb->prepare()` by
 * the repository, which is why LIKE wildcards appear as '%%'.
 */
class TrafficMetrics {

	use MetricColumns;

	/**
	 * Metric column names, in schema order. Adding one means a migration plus a
	 * matching entry in {@see self::raw_selects()}.
	 *
	 * @var list<literal-string>
	 */
	public const COLUMNS = array(
		'requests',
		'bytes_out',
		'page_views',
		'visits',
		'api_requests',
		'waf_events',
		'threats',
		'score_1_4',
		'score_5_9',
		'score_10_14',
		'score_15p',
	);

	/**
	 * Anomaly-score counter columns and their inclusive bounds (null = open end) —
	 * the likely_clean / suspicious / likely_attack / confirmed_attack thresholds
	 * of `SecurityAnalyticsRepository::attack_analytics()`. A score cannot be summed
	 * meaningfully, so it is pre-bucketed into counters, which can.
	 *
	 * Single source for both the SQL fold and the PHP fold used by the multi-valued
	 * OWASP-rule dimension ({@see self::score_column()}); if the two drifted, the
	 * same request would land in different buckets depending on the path.
	 *
	 * @var array<string,array{0:int,1:?int}>
	 */
	public const SCORE_BUCKETS = array(
		'score_1_4'   => array( 1, 4 ),
		'score_5_9'   => array( 5, 9 ),
		'score_10_14' => array( 10, 14 ),
		'score_15p'   => array( 15, null ),
	);

	/**
	 * Bytes served per anomaly-score band, one column per {@see self::SCORE_BUCKETS} entry
	 * (`bytes_<score column>`), in band order.
	 *
	 * Totals-only: `traffic_totals` carries them, `traffic_dimensions` does not. Only the
	 * all-up Bandwidth series reads bytes by risk, and the dimensions table is the large
	 * one (hundreds of label rows a bucket), so the four bigint columns would cost it far
	 * more than they cost the one row a bucket in totals. The unscored band is the
	 * remainder, `bytes_out` minus these, as with the request counters. Never add one to
	 * {@see self::COLUMNS}, which both tables share.
	 *
	 * @var list<literal-string>
	 */
	public const TOTALS_ONLY_COLUMNS = array(
		'bytes_score_1_4',
		'bytes_score_5_9',
		'bytes_score_10_14',
		'bytes_score_15p',
	);

	/**
	 * Metric aggregate expressions over raw request logs.
	 *
	 * @return array<string,string>
	 * @phpstan-return array<literal-string, literal-string>
	 */
	public static function raw_selects(): array {
		$selects = array(
			'requests'     => 'COUNT(*)',
			'bytes_out'    => 'COALESCE(SUM(`bytes_out`), 0)',
			'page_views'   => 'COUNT(CASE WHEN ' . RequestLogMetrics::PAGE_VIEWS . ' THEN 1 END)',
			'visits'       => 'COUNT(CASE WHEN ' . RequestLogMetrics::VISITS . ' THEN 1 END)',
			'api_requests' => 'COUNT(CASE WHEN ' . RequestLogMetrics::API_REQUESTS . ' THEN 1 END)',
			'waf_events'   => 'COUNT(CASE WHEN ' . RequestLogMetrics::WAF_EVENTS . ' THEN 1 END)',
			'threats'      => 'COUNT(CASE WHEN ' . RequestLogMetrics::THREATS . ' THEN 1 END)',
		);

		foreach ( self::SCORE_BUCKETS as $column => $bounds ) {
			$selects[ $column ] = 'COUNT(CASE WHEN ' . self::score_condition( $bounds ) . ' THEN 1 END)';
		}

		return $selects;
	}

	/**
	 * Inclusive band condition over `anomaly_score`; shared by the request counters and the
	 * byte counters so the two fill the same bands.
	 *
	 * @param array{0:int,1:?int} $bounds
	 * @phpstan-return literal-string
	 */
	private static function score_condition( array $bounds ): string {
		// @phpstan-ignore return.type (The bounds are the ints of the SCORE_BUCKETS constant, never input.)
		return null === $bounds[1]
			? '`anomaly_score` >= ' . $bounds[0]
			: '`anomaly_score` BETWEEN ' . $bounds[0] . ' AND ' . $bounds[1];
	}

	/**
	 * The byte column of a score band: `score_5_9` → `bytes_score_5_9`.
	 *
	 * @phpstan-return literal-string
	 */
	public static function bytes_column( string $score_column ): string {
		// @phpstan-ignore return.type (Only ever called with the keys of SCORE_BUCKETS.)
		return 'bytes_' . $score_column;
	}

	/**
	 * Every column `traffic_totals` holds a counter in: the shared ones plus the
	 * totals-only byte bands.
	 *
	 * @return list<literal-string>
	 */
	public static function totals_columns(): array {
		return array_merge( self::COLUMNS, self::TOTALS_ONLY_COLUMNS );
	}

	/** True for a counter column of `traffic_totals` — the read-side whitelist of its reports. */
	public static function is_totals_metric( string $column ): bool {
		return in_array( $column, self::totals_columns(), true );
	}

	/**
	 * {@see self::raw_selects()} plus the byte bands, for a totals bucket folded from the raw log.
	 *
	 * @return array<string,string>
	 * @phpstan-return array<literal-string, literal-string>
	 */
	public static function totals_raw_selects(): array {
		$selects = self::raw_selects();

		foreach ( self::SCORE_BUCKETS as $column => $bounds ) {
			$selects[ self::bytes_column( $column ) ] = 'COALESCE(SUM(CASE WHEN ' . self::score_condition( $bounds ) . ' THEN `bytes_out` ELSE 0 END), 0)';
		}

		return $selects;
	}

	/**
	 * {@see self::sum_selects()} plus the byte bands, for a totals bucket folded from a finer tier.
	 *
	 * @return array<string,string>
	 * @phpstan-return array<literal-string, literal-string>
	 */
	public static function totals_sum_selects(): array {
		$selects = self::sum_selects();

		foreach ( self::TOTALS_ONLY_COLUMNS as $column ) {
			$selects[ $column ] = 'COALESCE(SUM(`' . $column . '`), 0)';
		}

		return $selects;
	}

	/**
	 * `col` = VALUES(`col`) assignments of a totals upsert, byte bands included.
	 *
	 * @phpstan-return literal-string
	 */
	public static function totals_upsert_assignments(): string {
		$parts = array( self::upsert_assignments() );
		foreach ( self::TOTALS_ONLY_COLUMNS as $column ) {
			$parts[] = '`' . $column . '` = VALUES(`' . $column . '`)';
		}
		return implode( ', ', $parts );
	}

	/**
	 * The score-bucket columns, in band order. Read together they are the
	 * `anomaly_score > 0` population every OWASP report scopes by (bands start at 1,
	 * the highest is open-ended). There is deliberately no `scored_requests` column:
	 * it would be derivable from these four and could drift from them.
	 *
	 * @return string[]
	 */
	public static function score_columns(): array {
		return array_keys( self::SCORE_BUCKETS );
	}

	/**
	 * Scored requests in an aggregate row — the sum of its score buckets.
	 *
	 * @param array<string,mixed> $row Row from a read that requested {@see self::score_columns()}.
	 */
	public static function scored_requests( array $row ): int {
		$total = 0;
		foreach ( self::score_columns() as $column ) {
			$total += (int) ( $row[ $column ] ?? 0 );
		}
		return $total;
	}

	/** Score-bucket column a score falls into, or null for an unscored request. */
	public static function score_column( int $score ): ?string {
		foreach ( self::SCORE_BUCKETS as $column => $bounds ) {
			if ( $score >= $bounds[0] && ( null === $bounds[1] || $score <= $bounds[1] ) ) {
				return $column;
			}
		}
		return null;
	}
}
