<?php

namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Utility for time-series gap-filling.
 *
 * Defines how each reporting period is split into intervals and provides:
 *   - SQL expressions for period truncation and window start (reusable by any repository).
 *   - Gap-filling helpers to pad missing periods with zeros before returning to the client.
 *
 * Config mirrors the chart.period_intervals pattern used across projects:
 *
 *   period | interval | data points
 *   -------|----------|------------
 *     30m  |    1 min |  30
 *      6h  |   10 min |  36
 *     12h  |   20 min |  36
 *     24h  |   30 min |  48
 *      7d  |    6 h   |  28
 *     30d  |   24 h   |  30
 */
class TimeSeriesHelper {

	/**
	 * Central config. All values that flow into SQL come from here, never from user input.
	 *
	 * Keys: interval_seconds (interval width), period_seconds (total window width),
	 *       use_date_only (group by calendar day).
	 */
	private const CONFIGS = array(
		'30m' => array(
			'interval_seconds' => 60,      // 1 min  → 30 data points
			'period_seconds'   => 1800,    // 30 min
			'use_date_only'    => false,
		),
		'6h'  => array(
			'interval_seconds' => 600,     // 10 min → 36 data points
			'period_seconds'   => 21600,   // 6 h
			'use_date_only'    => false,
		),
		'12h' => array(
			'interval_seconds' => 1200,    // 20 min → 36 data points
			'period_seconds'   => 43200,   // 12 h
			'use_date_only'    => false,
		),
		'24h' => array(
			'interval_seconds' => 1800,    // 30 min → 48 data points
			'period_seconds'   => 86400,   // 24 h
			'use_date_only'    => false,
		),
		'7d'  => array(
			'interval_seconds' => 21600,   // 6 h    → 28 data points
			'period_seconds'   => 604800,  // 7 d
			'use_date_only'    => false,
		),
		'30d' => array(
			'interval_seconds' => 86400,   // 24 h   → 30 data points
			'period_seconds'   => 2592000, // 30 d
			'use_date_only'    => true,
		),
	);

	// ── Config accessors ──────────────────────────────────────────────────────────

	/**
	 * Reporting step of a period in seconds — the width of one chart point. Exposed so
	 * {@see AnalyticsTier} can assert an aggregate bucket divides it exactly; a tier
	 * whose bucket does not would build chart points out of partial buckets.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 */
	public static function interval_seconds( string $period ): int {
		$cfg = self::CONFIGS[ $period ] ?? self::CONFIGS['24h'];
		return $cfg['interval_seconds'];
	}

	/**
	 * Width of a period's whole window in seconds.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 */
	public static function period_seconds( string $period ): int {
		$cfg = self::CONFIGS[ $period ] ?? self::CONFIGS['24h'];
		return $cfg['period_seconds'];
	}

	/**
	 * Unix timestamp of the window start — the boundary {@see self::start_sql()} renders.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 */
	public static function window_start( string $period ): int {
		return self::window_start_ts( self::CONFIGS[ $period ] ?? self::CONFIGS['24h'] );
	}

	// ── SQL helpers ───────────────────────────────────────────────────────────────

	/**
	 * SQL expression returning the Unix timestamp of a UTC-stored datetime column.
	 * Unlike UNIX_TIMESTAMP(), performs no session-timezone conversion.
	 *
	 * @param string $col Column reference as it should appear in SQL, e.g. '`created_at`'.
	 *
	 * @phpstan-param literal-string $col
	 * @phpstan-return literal-string
	 */
	public static function epoch_sql( string $col ): string {
		return "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', {$col})";
	}

	/**
	 * Quoted SQL datetime literal in UTC, for comparison against UTC-stored columns.
	 * Unlike FROM_UNIXTIME(), independent of the session timezone.
	 *
	 * @param int $ts Unix timestamp.
	 *
	 * @phpstan-return literal-string
	 */
	public static function utc_literal( int $ts ): string {
		// @phpstan-ignore return.type (gmdate() formats an int timestamp as digits, dashes, colons and a space.)
		return "'" . gmdate( 'Y-m-d H:i:s', $ts ) . "'";
	}

	/**
	 * SQL expression that truncates $col to the period boundary.
	 *
	 * Returns a UTC Unix timestamp integer (non-date) or a DATE string (date-only).
	 * Use as the SELECT alias and GROUP BY key; format with to_iso8601() in PHP.
	 *
	 * @param string $col    Unquoted column reference, e.g. 'created_at' or 'r.created_at'.
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 *
	 * @phpstan-param literal-string $col
	 * @phpstan-return literal-string
	 */
	public static function period_sql( string $col, string $period ): string {
		$cfg = self::CONFIGS[ $period ] ?? self::CONFIGS['24h'];

		if ( $cfg['use_date_only'] ) {
			return "DATE({$col})";
		}

		$s = $cfg['interval_seconds'];
		return 'FLOOR(' . self::epoch_sql( $col ) . " / {$s}) * {$s}";
	}

	/**
	 * SQL literal for the window-start boundary, computed once in PHP.
	 *
	 * Using a PHP-computed literal instead of MySQL date arithmetic guarantees that the
	 * SQL window-start and the PHP-generated period list share the exact same boundary,
	 * and lets the query planner treat it as a constant for index range scans.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 *
	 * @phpstan-return literal-string
	 */
	public static function start_sql( string $period ): string {
		$cfg = self::CONFIGS[ $period ] ?? self::CONFIGS['24h'];
		$ts  = self::window_start_ts( $cfg );

		if ( $cfg['use_date_only'] ) {
			// @phpstan-ignore return.type (gmdate() formats an int timestamp as digits and dashes.)
			return "'" . gmdate( 'Y-m-d', $ts ) . "'";
		}

		return self::utc_literal( $ts );
	}

	/**
	 * SQL literal for the start of the window immediately preceding the current one
	 * (i.e. window-start minus one full period). Used to compute previous-period totals
	 * for trend comparisons. The previous window is [previous_start_sql, start_sql).
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 *
	 * @phpstan-return literal-string
	 */
	public static function previous_start_sql( string $period ): string {
		$cfg = self::CONFIGS[ $period ] ?? self::CONFIGS['24h'];
		$ts  = self::window_start_ts( $cfg ) - $cfg['period_seconds'];

		if ( $cfg['use_date_only'] ) {
			// @phpstan-ignore return.type (gmdate() formats an int timestamp as digits and dashes.)
			return "'" . gmdate( 'Y-m-d', $ts ) . "'";
		}

		return self::utc_literal( $ts );
	}

	// ── Gap-filling ───────────────────────────────────────────────────────────────

	/**
	 * Converts a raw DB period value (Unix timestamp or DATE string) to ISO 8601 UTC.
	 * Call this in repositories before returning rows to any fill_* method.
	 *
	 * @param string $raw    Raw period value from the DB query ('period' alias).
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 */
	public static function format_period( string $raw, string $period ): string {
		$cfg = self::CONFIGS[ $period ] ?? self::CONFIGS['24h'];
		return self::to_iso8601( $raw, $cfg['use_date_only'] );
	}

	/**
	 * Every period key of the window, ascending, as ISO 8601 UTC — the exact grid
	 * {@see self::fill_gaps()} walks.
	 *
	 * Exposed for series a plain `GROUP BY period` cannot produce, so they can emit a
	 * value on every grid point rather than only where their coarser source has a row.
	 * The distinct-visitor series needs it: on 12h/24h it reads hourly buckets against a
	 * 20/30-minute grid, and a row landing only on the hour would gap-fill to zero
	 * everywhere else.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 * @return string[]
	 */
	public static function period_keys( string $period ): array {
		return self::generate_periods( self::CONFIGS[ $period ] ?? self::CONFIGS['24h'] );
	}

	/**
	 * Every period key of the window before the period's, ascending, as ISO 8601 UTC: the
	 * grid `fill_gaps( …, $previous = true )` walks. It ends where {@see self::period_keys()}
	 * starts and holds a whole number of steps.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 * @return string[]
	 */
	public static function previous_period_keys( string $period ): array {
		return self::generate_periods( self::CONFIGS[ $period ] ?? self::CONFIGS['24h'], true );
	}

	/**
	 * Shape-agnostic gap-filler. Walks every period in the window; for any period
	 * absent from $rows, calls $zero_factory to produce a zero row.
	 *
	 * Expects rows already shaped by the repository: 'period' as ISO 8601 UTC string.
	 *
	 * @template TRow of array<string, mixed>
	 * With `$previous` the grid is the window right before the period's: the same step, ending
	 * where the period's own grid starts, so a series read through `previous_start_sql()` fills
	 * the same way the current one does.
	 *
	 * @param array<int, TRow>      $rows         Shaped rows from the repository (period must be ISO 8601).
	 * @param string                $period       One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 * @param callable(string):TRow $zero_factory fn(string $iso_period): array — zero row for missing periods.
	 * @param bool                  $previous     Fill the window before the period's instead.
	 * @return list<TRow>
	 */
	public static function fill_gaps( array $rows, string $period, callable $zero_factory, bool $previous = false ): array {
		$cfg   = self::CONFIGS[ $period ] ?? self::CONFIGS['24h'];
		$index = array_column( $rows, null, 'period' );

		$result = array();
		foreach ( self::generate_periods( $cfg, $previous ) as $iso ) {
			$result[] = $index[ $iso ] ?? $zero_factory( $iso );
		}

		return $result;
	}

	/**
	 * Gap-filler for {period, value} series. Convenience wrapper over fill_gaps.
	 *
	 * Expects rows already shaped by the repository: period as ISO 8601 UTC, value as int.
	 *
	 * @param array<int,array{period:string,value:int}> $rows   Shaped rows from the repository.
	 * @param string                                    $period One of '30m', '6h', '12h', '24h', '7d', '30d'.
	 * @return array<int,array{period:string,value:int}>
	 */
	public static function fill_value_gaps( array $rows, string $period ): array {
		return self::fill_gaps(
			$rows,
			$period,
			static function ( string $iso ): array {
				return array(
					'period' => $iso,
					'value'  => 0,
				);
			}
		);
	}

	// ── Private ───────────────────────────────────────────────────────────────────

	/**
	 * Format a period key as an ISO 8601 UTC timestamp.
	 *
	 * @param string|int $period
	 */
	private static function to_iso8601( $period, bool $date_only ): string {
		if ( $date_only ) {
			return (string) $period . 'T00:00:00Z';
		}
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) $period );
	}

	/**
	 * Computes the window-start UNIX timestamp snapped to the period grid.
	 *
	 * Shared by start_sql() and generate_periods() so both always use the same boundary,
	 * eliminating any chance of a PHP/SQL mismatch at a period boundary crossing.
	 *
	 * @param array{interval_seconds:int,period_seconds:int,use_date_only:bool} $cfg
	 */
	private static function window_start_ts( array $cfg ): int {
		if ( $cfg['use_date_only'] ) {
			$days               = (int) round( $cfg['period_seconds'] / 86400 );
			$today_utc_midnight = (int) ( floor( time() / 86400 ) * 86400 );
			return $today_utc_midnight - $days * 86400;
		}

		$s  = (int) $cfg['interval_seconds'];
		$ps = (int) $cfg['period_seconds'];
		return (int) ( floor( time() / $s ) * $s ) - $ps;
	}

	/**
	 * Generates all period keys from window-start to now (inclusive), ascending, or with
	 * `$previous` the keys of the window before it: from one period earlier up to, and
	 * excluding, the window start. Calls window_start_ts() to stay in sync with start_sql()
	 * and previous_start_sql().
	 *
	 * @param array{interval_seconds:int,period_seconds:int,use_date_only:bool} $cfg
	 * @return list<string>
	 */
	private static function generate_periods( array $cfg, bool $previous = false ): array {
		$periods  = array();
		$start_ts = self::window_start_ts( $cfg );

		if ( $cfg['use_date_only'] ) {
			$days = (int) round( $cfg['period_seconds'] / 86400 );
			if ( $previous ) {
				$start_ts -= $days * 86400;
			}
			$count = $previous ? $days - 1 : $days;
			for ( $i = 0; $i <= $count; $i++ ) {
				$periods[] = self::to_iso8601( gmdate( 'Y-m-d', $start_ts + $i * 86400 ), true );
			}
			return $periods;
		}

		$s = (int) $cfg['interval_seconds'];

		if ( $previous ) {
			// [window start - period, window start): a whole number of steps, none partial.
			for ( $ts = $start_ts - (int) $cfg['period_seconds']; $ts < $start_ts; $ts += $s ) {
				$periods[] = self::to_iso8601( $ts, false );
			}
			return $periods;
		}

		$now_bkt = (int) ( floor( time() / $s ) * $s );

		for ( $ts = $start_ts; $ts <= $now_bkt; $ts += $s ) {
			$periods[] = self::to_iso8601( $ts, false );
		}

		return $periods;
	}
}
