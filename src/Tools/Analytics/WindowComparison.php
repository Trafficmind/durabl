<?php
namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * The comparison of a KPI figure with the window of the same length right before it.
 *
 * One place answers the two questions every `{ total, prev_total }` report asks: whether
 * the period is compared at all, and, locally, on which edges the previous window is read.
 * The panel keeps the same list (`comparedPeriods`, `internal/service/window_comparison.go`);
 * change one side and the other follows.
 */
final class WindowComparison {

	/**
	 * Periods whose figures carry the previous window: every period the screens offer.
	 * 30d reaches 60 days back, which the edge's logs keep and the local totals and
	 * dimensions tiers keep (62 days on `d1`); visitors do not, so a 30d previous window
	 * of distinct visitors comes from {@see AnalyticsTier::previous_window_resolution()}
	 * answering null.
	 */
	public const PERIODS = array(
		AnalyticsPeriod::PERIOD_30M,
		AnalyticsPeriod::PERIOD_6H,
		AnalyticsPeriod::PERIOD_12H,
		AnalyticsPeriod::PERIOD_24H,
		AnalyticsPeriod::PERIOD_7D,
		AnalyticsPeriod::PERIOD_30D,
	);

	/**
	 * Whether the period's figures are compared with the window before. Any other
	 * period answers `prev_total: null`, whatever a source sent.
	 */
	public static function is_compared( string $period ): bool {
		return in_array( $period, self::PERIODS, true );
	}

	/**
	 * The previous window on the edges of the first tier of `$kind` that holds it whole,
	 * or null when the period is not compared or no retained tier does
	 * ({@see AnalyticsTier::previous_window_resolution()}).
	 *
	 * The edges are snapped down to that tier's bucket, so the previous window keeps the
	 * current one's length and ends before it. Figures of one window must all be read on
	 * these edges, or a derived one (allowed = requests - blocked - challenged) mixes windows.
	 *
	 * @param string $kind   One of the AnalyticsTier::KIND_* values.
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array{resolution:string,from:int,until:int}|null `[from, until)` as Unix timestamps.
	 */
	public static function previous_edges( string $kind, string $period ): ?array {
		if ( ! self::is_compared( $period ) ) {
			return null;
		}

		$resolution = AnalyticsTier::previous_window_resolution( $kind, $period );
		if ( null === $resolution ) {
			return null;
		}

		$start = TimeSeriesHelper::window_start( $period );

		return array(
			'resolution' => $resolution,
			'from'       => AnalyticsTier::floor_bucket( $start - TimeSeriesHelper::period_seconds( $period ), $resolution ),
			'until'      => AnalyticsTier::floor_bucket( $start, $resolution ),
		);
	}
}
