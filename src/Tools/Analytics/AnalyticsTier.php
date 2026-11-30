<?php

namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Resolution ladder for the pre-aggregated traffic tables: bucket widths, which
 * resolution serves which reporting period, retention, and the top-K cut.
 *
 * A tier can serve a period only when its bucket **divides the reporting step exactly**
 * ({@see self::divides_step()}), or a chart point would be assembled from partial
 * buckets. Every step but the minute one is a multiple of 5 min, which is why `m5`
 * covers five of six periods.
 *
 * Retention deliberately exceeds the longest window read from a tier plus the rollup
 * lag, because a tier folds from the one below: trimming `m1` to exactly 24 h would let
 * a cron outage drop hours `h1` had not absorbed yet.
 *
 * The ladder rationale and crawler deviations live in Tools/Analytics/CLAUDE.md;
 * `AnalyticsTierTest` pins them.
 */
class AnalyticsTier {

	public const RES_M1 = 'm1';
	public const RES_M5 = 'm5';
	public const RES_H1 = 'h1';
	public const RES_D1 = 'd1';

	public const RESOLUTIONS = array( self::RES_M1, self::RES_M5, self::RES_H1, self::RES_D1 );

	/** Aggregate kinds — one per aggregate table. */
	public const KIND_TOTALS     = 'totals';
	public const KIND_DIMENSIONS = 'dimensions';
	public const KIND_VISITORS   = 'visitors';
	public const KIND_CRAWLERS   = 'crawlers';
	public const KIND_REFERRALS  = 'referrals';

	public const KINDS = array( self::KIND_TOTALS, self::KIND_DIMENSIONS, self::KIND_VISITORS, self::KIND_CRAWLERS, self::KIND_REFERRALS );

	/** Bucket width in seconds per resolution. */
	private const BUCKET_SECONDS = array(
		self::RES_M1 => 60,
		self::RES_M5 => 300,
		self::RES_H1 => 3600,
		self::RES_D1 => 86400,
	);

	/**
	 * Kind => period => resolution.
	 *
	 * Totals ride `m1` for every sub-day window (1 440 rows/day is cheap); a
	 * dimension bucket costs ~240 rows, so it drops to `m5` as soon as the step
	 * allows. Visitors on 12h/24h read `h1` rather than `m1` — a minute-grid visitor
	 * table reaching back a day would be ~230 000 rows, and distinct counts cannot be
	 * split, so that series runs on a coarser grid ({@see self::visitors_step_seconds()}).
	 * The crawler ladder has no `d1` because Crawl Control offers no 30-day window;
	 * adding one means a `h1 → d1` fold, not just a map entry.
	 *
	 * @var array<string,array<string,string>>
	 */
	private const TIERS = array(
		self::KIND_TOTALS     => array(
			AnalyticsPeriod::PERIOD_30M => self::RES_M1,
			AnalyticsPeriod::PERIOD_6H  => self::RES_M1,
			AnalyticsPeriod::PERIOD_12H => self::RES_M1,
			AnalyticsPeriod::PERIOD_24H => self::RES_M1,
			AnalyticsPeriod::PERIOD_7D  => self::RES_H1,
			AnalyticsPeriod::PERIOD_30D => self::RES_D1,
		),
		self::KIND_DIMENSIONS => array(
			AnalyticsPeriod::PERIOD_30M => self::RES_M1,
			AnalyticsPeriod::PERIOD_6H  => self::RES_M5,
			AnalyticsPeriod::PERIOD_12H => self::RES_M5,
			AnalyticsPeriod::PERIOD_24H => self::RES_M5,
			AnalyticsPeriod::PERIOD_7D  => self::RES_H1,
			AnalyticsPeriod::PERIOD_30D => self::RES_D1,
		),
		self::KIND_VISITORS   => array(
			AnalyticsPeriod::PERIOD_30M => self::RES_M1,
			AnalyticsPeriod::PERIOD_6H  => self::RES_M1,
			AnalyticsPeriod::PERIOD_12H => self::RES_H1,
			AnalyticsPeriod::PERIOD_24H => self::RES_H1,
			AnalyticsPeriod::PERIOD_7D  => self::RES_H1,
			AnalyticsPeriod::PERIOD_30D => self::RES_D1,
		),
		self::KIND_CRAWLERS   => array(
			AnalyticsPeriod::PERIOD_30M => self::RES_M1,
			AnalyticsPeriod::PERIOD_6H  => self::RES_M5,
			AnalyticsPeriod::PERIOD_12H => self::RES_M5,
			AnalyticsPeriod::PERIOD_24H => self::RES_M5,
			AnalyticsPeriod::PERIOD_7D  => self::RES_H1,
		),
	);

	/**
	 * Retention in seconds per kind/resolution.
	 *
	 * `d1` of totals, dimensions and visitors is 64 days: the monthly report compares a
	 * calendar month with the one before, up to 62 days back from the 01:00 UTC send, and
	 * the rest is room for a late cron; a report sent later than that leaves these figures
	 * uncompared ({@see \Durabl\Plugin\Notifications\Report\ReportRetention}). It also holds what the 30-day headlines read:
	 * {@see self::previous_window_resolution()} asks a tier for two windows, the step
	 * between them and one bucket (62 days). Totals is one row per blog per day;
	 * dimensions is capped by the top-K per dimension (at most ~1 100 rows a day however
	 * much traffic there is, ~460 typical); visitors cost one row per distinct visitor a
	 * day, so their storage grows with traffic.
	 * Crawler `h1` is 18 days rather than 10: every Crawl Control headline compares
	 * against the previous window, so the 7-day report reads back 14 days, and a
	 * shorter retention would compute that trend from a partial window.
	 */
	private const RETENTION_SECONDS = array(
		self::KIND_TOTALS     => array(
			self::RES_M1 => 8 * DAY_IN_SECONDS,
			self::RES_H1 => 40 * DAY_IN_SECONDS,
			self::RES_D1 => 64 * DAY_IN_SECONDS,
		),
		self::KIND_DIMENSIONS => array(
			self::RES_M1 => 8 * HOUR_IN_SECONDS,
			self::RES_M5 => 3 * DAY_IN_SECONDS,
			self::RES_H1 => 10 * DAY_IN_SECONDS,
			self::RES_D1 => 64 * DAY_IN_SECONDS,
		),
		self::KIND_VISITORS   => array(
			self::RES_M1 => 8 * HOUR_IN_SECONDS,
			self::RES_H1 => 10 * DAY_IN_SECONDS,
			self::RES_D1 => 64 * DAY_IN_SECONDS,
		),
		self::KIND_CRAWLERS   => array(
			self::RES_M1 => 8 * HOUR_IN_SECONDS,
			self::RES_M5 => 3 * DAY_IN_SECONDS,
			self::RES_H1 => 18 * DAY_IN_SECONDS,
		),
	);

	/**
	 * How long the per-day distinct-visitor sketches are kept: the 30 days of a window, the
	 * 30 before it, and the day and the bucket the retention formula of
	 * {@see self::previous_window_resolution()} adds: 62 days.
	 * A sketch is a few kilobytes whatever the traffic, which is why this is the one place
	 * that can hold the previous window of 30 days of distinct visitors.
	 */
	public const SKETCH_RETENTION_SECONDS = 62 * DAY_IN_SECONDS;

	/**
	 * How long the per-day page-load sums are kept: the same 62 days, for the same reason. The
	 * raw RUM rows keep 31 days, so the 30 days before a 30-day window are read from these.
	 */
	public const PAGE_LOAD_DAY_RETENTION_SECONDS = 62 * DAY_IN_SECONDS;

	/**
	 * Resolutions written straight from `request_logs`, per kind. `m1` and `m5` are
	 * both derived from raw rather than m5-from-m1, so a gap in one never corrupts
	 * the other.
	 *
	 * @var array<string,string[]>
	 */
	private const RAW_RESOLUTIONS = array(
		self::KIND_TOTALS     => array( self::RES_M1 ),
		self::KIND_DIMENSIONS => array( self::RES_M1, self::RES_M5 ),
		self::KIND_VISITORS   => array( self::RES_M1 ),
		self::KIND_CRAWLERS   => array( self::RES_M1, self::RES_M5 ),
	);

	/**
	 * Tier-to-tier folds per kind: [source, target], in application order so h1
	 * exists before d1 is built from it.
	 *
	 * @var array<string,array<int,string[]>>
	 */
	private const FOLDS = array(
		self::KIND_TOTALS     => array(
			array( self::RES_M1, self::RES_H1 ),
			array( self::RES_H1, self::RES_D1 ),
		),
		self::KIND_DIMENSIONS => array(
			array( self::RES_M5, self::RES_H1 ),
			array( self::RES_H1, self::RES_D1 ),
		),
		self::KIND_VISITORS   => array(
			array( self::RES_M1, self::RES_H1 ),
			array( self::RES_H1, self::RES_D1 ),
		),
		self::KIND_CRAWLERS   => array(
			array( self::RES_M5, self::RES_H1 ),
		),
	);

	/**
	 * Rows kept per (bucket, dimension) for high-cardinality dimensions; the rest is
	 * folded into a single {@see TrafficDimensions::LABEL_OTHER} row so
	 * `SUM(requests)` over a dimension still equals the bucket total.
	 *
	 * Smaller for `m1` (a bucket a minute, read over 30 minutes), larger for the tiers
	 * backing the long windows, where a label is ranked inside a bigger bucket.
	 */
	private const TOP_K = array(
		self::RES_M1 => 20,
		self::RES_M5 => 30,
		self::RES_H1 => 50,
		self::RES_D1 => 50,
	);

	/**
	 * Rows kept per (bucket, crawler_code, status class) for the crawler `path`
	 * dimension — deliberately *wider* than {@see self::TOP_K}, which is the opposite
	 * of what the extra axis suggests. Crawler path distributions are flat (a sweep
	 * hits many URLs a couple of times each), so there is no head for top-K to keep:
	 * on a seeded 200-path sweep a limit of 15 left the paths table showing 15 paths
	 * and 8 % of the requests.
	 */
	private const CRAWLER_TOP_K = array(
		self::RES_M1 => 25,
		self::RES_M5 => 50,
		self::RES_H1 => 100,
	);

	// ── Buckets ───────────────────────────────────────────────────────────────────

	/** Bucket width in seconds, or the m1 width for an unknown resolution. */
	public static function bucket_seconds( string $resolution ): int {
		return self::BUCKET_SECONDS[ $resolution ] ?? self::BUCKET_SECONDS[ self::RES_M1 ];
	}

	/** Snap a Unix timestamp down to its bucket start. */
	public static function floor_bucket( int $timestamp, string $resolution ): int {
		$width = self::bucket_seconds( $resolution );
		return (int) ( floor( $timestamp / $width ) * $width );
	}

	/**
	 * Start of the newest bucket that can no longer receive rows. Only closed buckets
	 * are folded from raw, so a bucket is never written from a partial request set.
	 */
	public static function last_closed_bucket( int $now, string $resolution ): int {
		return self::floor_bucket( $now, $resolution ) - self::bucket_seconds( $resolution );
	}

	// ── Period → tier ─────────────────────────────────────────────────────────────

	/**
	 * Resolution serving a period for the given kind.
	 *
	 * An unserved period falls back to the default period's resolution, except for
	 * crawlers: their period set stops at 7 days, so the only way past it is a longer
	 * window, and answering that from `m5` (retained three days) would be confidently
	 * wrong. `h1` divides every step above it, so the values stay correct for whatever
	 * range it holds.
	 */
	public static function resolution_for( string $kind, string $period ): string {
		$kind = self::KIND_REFERRALS === $kind ? self::KIND_CRAWLERS : $kind;
		$tier = self::TIERS[ $kind ] ?? self::TIERS[ self::KIND_TOTALS ];

		if ( isset( $tier[ $period ] ) ) {
			return $tier[ $period ];
		}

		return self::KIND_CRAWLERS === $kind
			? self::RES_H1
			: $tier[ AnalyticsPeriod::DEFAULT_PERIOD ];
	}

	public static function totals_resolution( string $period ): string {
		return self::resolution_for( self::KIND_TOTALS, $period );
	}

	public static function dimensions_resolution( string $period ): string {
		return self::resolution_for( self::KIND_DIMENSIONS, $period );
	}

	public static function visitors_resolution( string $period ): string {
		return self::resolution_for( self::KIND_VISITORS, $period );
	}

	public static function crawlers_resolution( string $period ): string {
		return self::resolution_for( self::KIND_CRAWLERS, $period );
	}

	/**
	 * Reporting periods a kind serves. Exposed because that set is no longer the same
	 * for every kind — the crawler tier covers only Crawl Control's periods.
	 *
	 * @return string[]
	 */
	public static function periods_for_kind( string $kind ): array {
		$kind = self::KIND_REFERRALS === $kind ? self::KIND_CRAWLERS : $kind;
		return array_keys( self::TIERS[ $kind ] ?? self::TIERS[ self::KIND_TOTALS ] );
	}

	/**
	 * True when the tier's bucket divides the period's reporting step exactly — the
	 * precondition for grouping tier rows into chart points.
	 */
	public static function divides_step( string $resolution, string $period ): bool {
		return 0 === TimeSeriesHelper::interval_seconds( $period ) % self::bucket_seconds( $resolution );
	}

	/**
	 * Actual step of a distinct-visitor series, which is **not** always the period's
	 * reporting step: on 12h/24h the visitor tier's bucket is wider, and an hourly
	 * distinct count can be neither split nor interpolated. Callers ask for the grid
	 * they will actually get rather than the one they requested.
	 */
	public static function visitors_step_seconds( string $period ): int {
		return max(
			TimeSeriesHelper::interval_seconds( $period ),
			self::bucket_seconds( self::visitors_resolution( $period ) )
		);
	}

	/** True when the unique-visitor series runs on a coarser grid than its siblings. */
	public static function visitors_grid_is_coarser( string $period ): bool {
		return self::visitors_step_seconds( $period ) > TimeSeriesHelper::interval_seconds( $period );
	}

	/**
	 * Resolution that still holds the whole window before the current one, or null
	 * when none does.
	 *
	 * Tried from the period's own tier towards coarser ones, so the previous window
	 * of 6h is read from `h1` and that of 7d from `d1`, its edges snapped to that
	 * bucket. A window no retained tier covers (30d of visitors) has no previous
	 * window at all: a partly purged one would report a change that never happened. A
	 * window the tier holds whole but that was recorded only in part (an install younger
	 * than two windows) is compared with what is there, like every other period.
	 */
	public static function previous_window_resolution( string $kind, string $period ): ?string {
		$window = TimeSeriesHelper::period_seconds( $period );
		$reach  = 2 * $window + TimeSeriesHelper::interval_seconds( $period );
		$own    = self::resolution_for( $kind, $period );

		foreach ( array_slice( self::RESOLUTIONS, (int) array_search( $own, self::RESOLUTIONS, true ) ) as $resolution ) {
			$bucket = self::bucket_seconds( $resolution );
			if ( $bucket > $window ) {
				break;
			}
			if ( self::retention_seconds( $kind, $resolution ) >= $reach + $bucket ) {
				return $resolution;
			}
		}

		return null;
	}

	// ── Rollup chains, retention, top-K ───────────────────────────────────────────

	/**
	 * Resolutions of the given kind written directly from `request_logs`.
	 *
	 * @return string[]
	 */
	public static function raw_resolutions( string $kind ): array {
		$kind = self::KIND_REFERRALS === $kind ? self::KIND_CRAWLERS : $kind;
		return self::RAW_RESOLUTIONS[ $kind ] ?? array();
	}

	/**
	 * Tier-to-tier folds of the given kind, in application order.
	 *
	 * @return array<int,string[]> [source, target] pairs.
	 */
	public static function folds( string $kind ): array {
		$kind = self::KIND_REFERRALS === $kind ? self::KIND_CRAWLERS : $kind;
		return self::FOLDS[ $kind ] ?? array();
	}

	/**
	 * Every resolution the given kind stores.
	 *
	 * @return list<string>
	 */
	public static function resolutions_for_kind( string $kind ): array {
		$resolutions = self::raw_resolutions( $kind );
		foreach ( self::folds( $kind ) as $fold ) {
			$resolutions[] = $fold[1];
		}
		return array_values( array_unique( $resolutions ) );
	}

	/** Retention in seconds, or 0 when the kind does not store the resolution. */
	public static function retention_seconds( string $kind, string $resolution ): int {
		$kind = self::KIND_REFERRALS === $kind ? self::KIND_CRAWLERS : $kind;
		return self::RETENTION_SECONDS[ $kind ][ $resolution ] ?? 0;
	}

	/** Rows kept per (bucket, dimension) for high-cardinality dimensions. */
	public static function top_k( string $resolution ): int {
		return self::TOP_K[ $resolution ] ?? self::TOP_K[ self::RES_M1 ];
	}

	/** Rows kept per (bucket, crawler_code, status class) for crawler `path` rows. */
	public static function crawler_top_k( string $resolution ): int {
		return self::CRAWLER_TOP_K[ $resolution ] ?? self::CRAWLER_TOP_K[ self::RES_M1 ];
	}
}
