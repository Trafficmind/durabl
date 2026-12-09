<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Repository\MetricLogRepository;
use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Service\RemoteZoneService;
use Durabl\Plugin\Service\SecurityAnalyticsService;
use Durabl\Plugin\Service\TrafficAnalyticsService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;
use Durabl\Plugin\Tools\UserAgent\CrawlerSignatures;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;

defined( 'ABSPATH' ) || exit;

/**
 * The figures of the weekly traffic report, from the source the HTTP Traffic page
 * reads: the panel once the edge measures this installation's traffic
 * ({@see RemoteZoneService::reports_from_edge()}), the local aggregates otherwise.
 *
 * Locally the report is read on its exact edges from the `d1` tier, which holds both
 * calendar periods whole, over every blog of the network: the report runs in cron, where the
 * reach of a request would be the one blog the tick runs in. The panel receives the same exact
 * current and previous UTC ranges; the rolling `period` parameter is only API compatibility.
 *
 * The previous figure of a pair is null when there is nothing to compare with: locally when the
 * report period or the previous period starts before the retention of the tier the figure is read
 * from ({@see ReportRetention}), at the edge when the panel answers no previous total.
 *
 * A figure the source cannot answer is null and the report leaves it out; a source
 * that cannot answer the totals answers no data at all.
 *
 * The card series cover the current period only, on {@see ReportSeries}' grid (24 UTC hours of
 * a day, one point per UTC day of a week or month). Locally bandwidth and blocked requests come
 * from the `h1`/`d1` tiers and a day's visitors per hour from the `h1` visitors tier; at the edge
 * bandwidth and the cache share are folded from the over-time points, blocked requests are the
 * security totals' series, and a day's visitors per hour and the weighted mean response time per
 * point are the panel's exact-range reads. A cache share or response time of a point without
 * requests repeats the nearest measured point ({@see ReportSeries::carry_forward()}).
 *
 * @phpstan-type Pair array{0:int,1:int|null}
 * @phpstan-type Data array{
 *     source:string,
 *     requests:Pair,
 *     bytes:Pair,
 *     visitors:Pair|null,
 *     cache_ratio:float|null,
 *     cache_ratio_previous:float|null,
 *     blocked:array{0:int,1:int|null}|null,
 *     response_time:Pair|null,
 *     days:array<int,array{0:int,1:int,2:int|null}>,
 *     hourly:array<int,int>,
 *     hourly_visitors:array<int,int>|null,
 *     bytes_series:array<int,int>|null,
 *     blocked_series:array<int,int>|null,
 *     cache_series:array<int,int>|null,
 *     response_series:array<int,int>|null,
 *     pages:array<int,array{0:string,1:int}>|null,
 *     page_times:array<string,array{0:float,1:int}>,
 *     countries:array<int,array{0:string,1:int}>|null,
 *     referrers:array<int,array{0:string,1:int}>|null,
 *     clients:array<string,int>|null,
 *     statuses:array<string,int>|null
 * }
 */
class WeeklyTrafficData {

	/** Figures read from the local aggregates. */
	public const SOURCE_LOCAL = 'local';

	/** Figures read from the panel, measured at the edge. */
	public const SOURCE_EDGE = 'edge';

	/** Client types of the "Visitors and bots" section, in display order. */
	public const CLIENT_BROWSERS     = 'browsers';
	public const CLIENT_AI           = 'ai_crawlers';
	public const CLIENT_SEARCH       = 'search_crawlers';
	public const CLIENT_OTHER_BOTS   = 'other_bots';
	public const CLIENT_UNKNOWN_BOTS = 'unknown_bots';

	/** Status classes of the "Responses" section, in display order. */
	public const STATUS_CLASSES = array( '2xx', '3xx', '4xx', '5xx' );

	/** Rows read for a ranked list; the report shows fewer. */
	private const TOP_ROWS = 10;

	/** Most measured pages whose load times are read. */
	private const TIMED_PAGES = 25;

	/** Crawler catalogue categories counted as AI crawlers. */
	private const AI_CATEGORIES = array( 'AI Assistant', 'AI Crawler', 'AI Data Scraper', 'AI Search' );

	/** Crawler catalogue categories counted as search engine crawlers. */
	private const SEARCH_CATEGORIES = array( 'Search Crawler', 'Search Engine Crawler' );

	/** @var TrafficAnalyticsService */
	private $traffic;

	/** @var SecurityAnalyticsService */
	private $security;

	/** @var MetricLogRepository */
	private $metric_logs;

	public function __construct(
		TrafficAnalyticsService $traffic,
		SecurityAnalyticsService $security,
		MetricLogRepository $metric_logs
	) {
		$this->traffic     = $traffic;
		$this->security    = $security;
		$this->metric_logs = $metric_logs;
	}

	/**
	 * The figures of the period `[$from, $until)` and of the previous calendar period
	 * `[$previous_from, $previous_until)`, or null when the source cannot answer the totals.
	 *
	 * @param int|null $now The time of the read, for the retention check; null is the current time.
	 * @return array<string,mixed>|null
	 * @phpstan-return Data|null
	 * @throws \RuntimeException When a local card series cannot be read.
	 */
	public function collect( int $from, int $until, int $previous_from, int $previous_until, ?int $now = null ): ?array {
		return $this->from_edge()
			? $this->edge( self::edge_period( $until - $from ), $from, $until )
			: $this->local( $from, $until, $previous_from, $previous_until, null === $now ? time() : $now );
	}

	/**
	 * Whether the figures come from the panel: the gate the HTTP Traffic page's reads take.
	 */
	protected function from_edge(): bool {
		return RemoteZoneService::reports_from_edge();
	}

	/**
	 * The figures of the exact period and of the previous one, from the local `d1` tier.
	 * A previous figure whose tier no longer holds both periods at `$now` is null.
	 *
	 * @phpstan-return Data|null
	 */
	private function local( int $from, int $until, int $previous_from, int $previous_until, int $now ): ?array {
		if ( ! LiveTrafficSettingsService::logs_all_traffic() ) {
			// Ordinary requests are not logged, so no traffic figure would be complete.
			return null;
		}

		$day        = AnalyticsTier::RES_D1;
		$resolution = ReportSeries::resolution( $from, $until );
		$current    = TrafficAggregateQueries::totals_between( $day, $from, $until, array( 'requests', 'bytes_out' ), true );
		$retained   = static function ( string $kind, string $tier ) use ( $from, $previous_from, $now ): bool {
			return ReportRetention::compares( $from, $previous_from, AnalyticsTier::retention_seconds( $kind, $tier ), $now );
		};
		$before     = $retained( AnalyticsTier::KIND_TOTALS, $day )
			? TrafficAggregateQueries::totals_between( $day, $previous_from, $previous_until, array( 'requests', 'bytes_out' ), true )
			: null;

		$blocked_series  = ReportSeries::blocked_requests( $from, $until );
		$hourly_visitors = ReportSeries::hourly( $from, $until )
			? ReportSeries::from_rows( TrafficAggregateQueries::visitor_series_between( AnalyticsTier::RES_H1, $from, $until, true ), 'visitors', $from, $until )
			: array();
		if ( null === $blocked_series || null === $hourly_visitors ) {
			// "Could not read" is not "nothing happened": the sender retries the period.
			throw new \RuntimeException( 'The traffic report series could not be read.' );
		}

		$days = array();
		for ( $start = $from; $start < $until; $start += DAY_IN_SECONDS ) {
			$totals = TrafficAggregateQueries::totals_between( $day, $start, $start + DAY_IN_SECONDS, array( 'requests' ), true );
			$days[] = array(
				$start,
				(int) ( $totals['requests'] ?? 0 ),
				TrafficAggregateQueries::visitor_count_between( $day, $start, $start + DAY_IN_SECONDS, true ),
			);
		}

		$blocked = array(
			(int) array_sum( TrafficAggregateQueries::dimension_label_sums_between( TrafficDimensions::DIM_SYSTEM_TYPE, RequestLogType::SYSTEM_TYPES_BLOCK, $resolution, $from, $until, 'requests', true ) ),
			$retained( AnalyticsTier::KIND_DIMENSIONS, $resolution )
				? (int) array_sum( TrafficAggregateQueries::dimension_label_sums_between( TrafficDimensions::DIM_SYSTEM_TYPE, RequestLogType::SYSTEM_TYPES_BLOCK, $resolution, $previous_from, $previous_until, 'requests', true ) )
				: null,
		);

		$page_times = array();
		foreach ( $this->metric_logs->page_loads_by_uri_between( $from, $until, self::TIMED_PAGES, true ) as $row ) {
			$page_times = self::add_page_time( $page_times, $row['uri'], $row['load_time'], $row['count'] );
		}

		return array(
			'source'               => self::SOURCE_LOCAL,
			'requests'             => array( (int) ( $current['requests'] ?? 0 ), null === $before ? null : (int) ( $before['requests'] ?? 0 ) ),
			'bytes'                => array( (int) ( $current['bytes_out'] ?? 0 ), null === $before ? null : (int) ( $before['bytes_out'] ?? 0 ) ),
			'visitors'             => array(
				TrafficAggregateQueries::visitor_count_between( $day, $from, $until, true ),
				$retained( AnalyticsTier::KIND_VISITORS, $day ) ? TrafficAggregateQueries::visitor_count_between( $day, $previous_from, $previous_until, true ) : null,
			),
			'cache_ratio'          => null,
			'cache_ratio_previous' => null,
			'blocked'              => $blocked,
			'response_time'        => null,
			'days'                 => $days,
			'hourly'               => self::local_hourly( $from, $until ),
			'hourly_visitors'      => array() === $hourly_visitors ? null : $hourly_visitors,
			'bytes_series'         => ReportSeries::from_rows( TrafficAggregateQueries::totals_series_between( $resolution, $from, $until, array( 'bytes_out' ), true ), 'bytes_out', $from, $until ),
			'blocked_series'       => $blocked_series,
			'cache_series'         => null,
			'response_series'      => null,
			'pages'                => self::label_rows( TrafficAggregateQueries::dimension_totals_between( TrafficDimensions::DIM_PATH, $day, $from, $until, array( 'page_views' ), self::TOP_ROWS, false, true ), 'page_views' ),
			'page_times'           => $page_times,
			'countries'            => self::label_rows( TrafficAggregateQueries::dimension_totals_between( TrafficDimensions::DIM_COUNTRY, $day, $from, $until, array( 'requests' ), self::TOP_ROWS, false, true ), 'requests' ),
			'referrers'            => self::label_rows( TrafficAggregateQueries::dimension_totals_between( TrafficDimensions::DIM_REFERER_HOST, $day, $from, $until, array( 'visits' ), self::TOP_ROWS, false, true ), 'visits' ),
			'clients'              => self::clients( self::label_rows( TrafficAggregateQueries::dimension_totals_between( TrafficDimensions::DIM_CRAWLER_CODE, $day, $from, $until, array( 'requests' ), 0, true, true ), 'requests' ) ),
			'statuses'             => self::statuses( self::label_rows( TrafficAggregateQueries::dimension_totals_between( TrafficDimensions::DIM_RESPONSE_STATUS, $day, $from, $until, array( 'requests' ), 0, false, true ), 'requests' ) ),
		);
	}

	/**
	 * Average requests in each UTC hour of a day across the exact report period.
	 *
	 * @return array<int,int>
	 */
	private static function local_hourly( int $from, int $until ): array {
		$hours = array_fill( 0, 24, 0 );
		foreach ( TrafficAggregateQueries::totals_series_between( AnalyticsTier::RES_H1, $from, $until, array( 'requests' ), true ) as $row ) {
			$timestamp = ReportFacts::timestamp( $row['period'] ?? null );
			if ( $timestamp >= $from && $timestamp < $until ) {
				$hours[ (int) gmdate( 'G', $timestamp ) ] += (int) ( $row['requests'] ?? 0 );
			}
		}
		$days = max( 1, (int) round( ( $until - $from ) / DAY_IN_SECONDS ) );

		return array_map(
			static function ( int $requests ) use ( $days ): int {
				return (int) round( $requests / $days );
			},
			$hours
		);
	}

	/**
	 * The panel's previous total of an exact-range figure, null when it answers none: the panel
	 * leaves it out when its own logs no longer hold the previous period.
	 *
	 * @param mixed $row
	 */
	private static function edge_previous( $row ): ?int {
		$previous = is_array( $row ) ? ( $row['prev_total'] ?? null ) : null;

		return is_numeric( $previous ) ? max( 0, (int) $previous ) : null;
	}

	/**
	 * The compatibility period sent beside the exact ranges; it does not select the figures.
	 */
	public static function edge_period( int $seconds ): string {
		if ( $seconds <= DAY_IN_SECONDS ) {
			return AnalyticsPeriod::PERIOD_24H;
		}

		return $seconds <= WEEK_IN_SECONDS ? AnalyticsPeriod::PERIOD_7D : AnalyticsPeriod::PERIOD_30D;
	}

	/**
	 * The share of the previous period's requests served from the cache, in percent, or null when
	 * the panel answers no previous total or cache hits, or the previous period had no requests.
	 *
	 * @param mixed $row The panel's requests total.
	 */
	private static function edge_previous_cache_ratio( $row ): ?float {
		$total  = self::edge_previous( $row );
		$cached = is_array( $row ) ? ( $row['prev_cached'] ?? null ) : null;
		if ( null === $total || $total <= 0 || ! is_numeric( $cached ) ) {
			return null;
		}

		return min( (float) $total, max( 0.0, (float) $cached ) ) * 100 / $total;
	}

	/**
	 * The figures of the exact current and previous calendar ranges, from the panel.
	 *
	 * @phpstan-return Data|null
	 */
	private function edge( string $period, int $from, int $until ): ?array {
		$over_time = $this->traffic->traffic_report_over_time( $period, 'requests', 'all', $from, $until );
		if ( ! is_array( $over_time ) ) {
			return null;
		}

		$requests = $over_time['total_data']['requests']['total'] ?? array();
		$bytes    = $over_time['total_data']['data_transfer']['total'] ?? array();
		$points   = is_array( $requests['data'] ?? null ) ? $requests['data'] : array();

		$days          = array();
		$served        = 0;
		$cached        = 0;
		$served_points = array();
		$cached_points = array();
		foreach ( $points as $point ) {
			$timestamp = strtotime( (string) ( $point['period'] ?? '' ) );
			if ( false === $timestamp || $timestamp < $from || $timestamp >= $until ) {
				// The panel's gap-filled grid ends with a zero point at the period's end.
				continue;
			}
			$start          = $timestamp - ( $timestamp % DAY_IN_SECONDS );
			$days[ $start ] = array( $start, ( $days[ $start ][1] ?? 0 ) + (int) ( $point['value'] ?? 0 ), null );
			$served        += (int) ( $point['value'] ?? 0 );
			$cached        += (int) ( $point['cached'] ?? 0 );
			$index          = self::point_index( $timestamp, $from, $until );
			if ( null !== $index ) {
				$served_points[ $index ] = ( $served_points[ $index ] ?? 0 ) + max( 0, (int) ( $point['value'] ?? 0 ) );
				$cached_points[ $index ] = ( $cached_points[ $index ] ?? 0 ) + max( 0, (int) ( $point['cached'] ?? 0 ) );
			}
		}

		foreach ( is_array( $over_time['daily_visitors'] ?? null ) ? $over_time['daily_visitors'] : array() as $point ) {
			$timestamp = strtotime( (string) ( $point['period'] ?? '' ) );
			if ( false === $timestamp ) {
				continue;
			}
			$start = $timestamp - ( $timestamp % DAY_IN_SECONDS );
			if ( isset( $days[ $start ] ) ) {
				$days[ $start ][2] = (int) ( $point['value'] ?? 0 );
			}
		}
		ksort( $days );

		$visitors       = $this->traffic->traffic_report_unique_users_total( $period, $from, $until );
		$events         = $this->security->firewall_report_totals( $period, $from, $until );
		$blocked        = is_array( $events ) ? ( $events['blocked'] ?? null ) : null;
		$blocked_series = is_array( $events ) ? ReportSeries::integers( $events['blocked_requests_series'] ?? null, ReportSeries::size( $from, $until ) ) : array();

		$by_requests   = $this->traffic->traffic_report_source_totals( $period, 'requests', $from, $until );
		$by_page_views = $this->traffic->traffic_report_source_totals( $period, 'page_views', $from, $until );
		$by_visits     = $this->traffic->traffic_report_source_totals( $period, 'visits', $from, $until );

		$statuses = is_array( $by_requests ) && isset( $by_requests['edge_status_code'] )
			? self::statuses( self::total_rows( $by_requests['edge_status_code'] ) )
			: null;
		$hourly   = is_array( $over_time['hourly'] ?? null ) && 24 === count( $over_time['hourly'] )
			? array_map( 'intval', array_values( $over_time['hourly'] ) )
			: array();

		$page_times = array();
		foreach ( is_array( $over_time['page_load_times'] ?? null ) ? $over_time['page_load_times'] : array() as $row ) {
			$page_times = self::add_page_time( $page_times, (string) ( $row['path'] ?? '' ), (float) ( $row['load_ms'] ?? 0 ), (int) ( $row['views'] ?? 0 ) );
		}

		return array(
			'source'               => self::SOURCE_EDGE,
			'requests'             => array( (int) ( $requests['total'] ?? 0 ), self::edge_previous( $requests ) ),
			'bytes'                => array( (int) ( $bytes['total'] ?? 0 ), self::edge_previous( $bytes ) ),
			'visitors'             => is_array( $visitors ) && null !== $visitors['total']
				? array( (int) $visitors['total'], self::edge_previous( $visitors ) )
				: null,
			'cache_ratio'          => $served > 0 ? $cached * 100 / $served : null,
			'cache_ratio_previous' => self::edge_previous_cache_ratio( $requests ),
			'blocked'              => is_array( $blocked ) && null !== $blocked['total']
				? array( (int) $blocked['total'], null === $blocked['prev_total'] ? null : (int) $blocked['prev_total'] )
				: null,
			'response_time'        => is_array( $over_time['response_time'] ?? null )
				? array( (int) ( $over_time['response_time']['total'] ?? 0 ), self::edge_previous( $over_time['response_time'] ) )
				: null,
			'days'                 => array_values( $days ),
			'hourly'               => $hourly,
			'hourly_visitors'      => ReportSeries::hourly( $from, $until ) ? self::edge_hourly_visitors( $over_time['hourly_visitors'] ?? null, $from, $until ) : null,
			'bytes_series'         => self::edge_bytes_series( is_array( $bytes['data'] ?? null ) ? $bytes['data'] : array(), $from, $until ),
			'blocked_series'       => array() === $blocked_series ? null : $blocked_series,
			'cache_series'         => self::edge_cache_series( $served_points, $cached_points, $from, $until ),
			'response_series'      => self::edge_response_series( $over_time['response_time_series'] ?? null, $from, $until ),
			'pages'                => is_array( $by_page_views ) && isset( $by_page_views['path'] ) ? self::total_rows( $by_page_views['path'] ) : null,
			'page_times'           => $page_times,
			'countries'            => is_array( $by_requests ) && isset( $by_requests['country'] ) ? self::total_rows( $by_requests['country'] ) : null,
			'referrers'            => is_array( $by_visits ) && isset( $by_visits['referer_host'] ) ? self::total_rows( $by_visits['referer_host'] ) : null,
			'clients'              => is_array( $over_time['crawler_counts'] ?? null ) ? self::clients( self::total_rows( $over_time['crawler_counts'] ) ) : null,
			'statuses'             => $statuses,
		);
	}

	/**
	 * The index of the current period's point a timestamp falls in, or null outside it.
	 */
	private static function point_index( int $timestamp, int $from, int $until ): ?int {
		if ( $timestamp < $from || $timestamp >= $until || 0 === ReportSeries::size( $from, $until ) ) {
			return null;
		}

		return intdiv( $timestamp - $from, ReportSeries::step( $from, $until ) );
	}

	/**
	 * Panel `{period, value}` rows summed into the current period's points, or null when
	 * the rows are missing or name no point of the period.
	 *
	 * @param mixed $rows
	 * @return array<int,int>|null Point index => sum.
	 */
	private static function edge_points( $rows, int $from, int $until ): ?array {
		if ( ! is_array( $rows ) ) {
			return null;
		}

		$points = array();
		foreach ( $rows as $row ) {
			$timestamp = is_array( $row ) ? strtotime( (string) ( $row['period'] ?? '' ) ) : false;
			$index     = false === $timestamp ? null : self::point_index( $timestamp, $from, $until );
			if ( null !== $index ) {
				$points[ $index ] = ( $points[ $index ] ?? 0 ) + max( 0, (int) ( $row['value'] ?? 0 ) );
			}
		}

		return array() === $points ? null : $points;
	}

	/**
	 * Bandwidth per point, from the over-time `data_transfer` points; a point the panel did
	 * not list carried no bytes.
	 *
	 * @param array<int,mixed> $rows
	 * @return array<int,int>|null
	 */
	private static function edge_bytes_series( array $rows, int $from, int $until ): ?array {
		$points = self::edge_points( $rows, $from, $until );
		if ( null === $points ) {
			return null;
		}

		$series = array();
		for ( $index = 0, $size = ReportSeries::size( $from, $until ); $index < $size; $index++ ) {
			$series[] = $points[ $index ] ?? 0;
		}

		return $series;
	}

	/**
	 * Distinct visitors of each UTC hour of a daily report: all 24 hours, or none. The hours
	 * are never summed into the day's visitors.
	 *
	 * @param mixed $rows
	 * @return array<int,int>|null
	 */
	private static function edge_hourly_visitors( $rows, int $from, int $until ): ?array {
		$points = self::edge_points( $rows, $from, $until );
		if ( null === $points || 24 !== count( $points ) || ! is_array( $rows ) || 24 !== count( $rows ) ) {
			return null;
		}
		ksort( $points );

		return array_values( $points );
	}

	/**
	 * The cache share of each point, per mille of the requests it served. A point that
	 * served nothing has no share and repeats its nearest measured neighbour.
	 *
	 * @param array<int,int> $served Point index => requests.
	 * @param array<int,int> $cached Point index => requests served from the cache.
	 * @return array<int,int>|null
	 */
	private static function edge_cache_series( array $served, array $cached, int $from, int $until ): ?array {
		$shares = array();
		for ( $index = 0, $size = ReportSeries::size( $from, $until ); $index < $size; $index++ ) {
			$requests = $served[ $index ] ?? 0;
			$shares[] = $requests > 0 ? (int) min( 1000, round( ( $cached[ $index ] ?? 0 ) * 1000 / $requests ) ) : null;
		}

		return ReportSeries::carry_forward( $shares );
	}

	/**
	 * The mean edge response time of each point, weighted by its requests: each panel row
	 * is one point's mean and the number of requests it was measured over, so two rows of
	 * one point are combined by their counts, never averaged. A point without requests
	 * repeats its nearest measured neighbour.
	 *
	 * @param mixed $rows Panel rows `{period, value, count}`.
	 * @return array<int,int>|null
	 */
	private static function edge_response_series( $rows, int $from, int $until ): ?array {
		if ( ! is_array( $rows ) ) {
			return null;
		}

		$sums   = array();
		$counts = array();
		foreach ( $rows as $row ) {
			$timestamp = is_array( $row ) ? strtotime( (string) ( $row['period'] ?? '' ) ) : false;
			$index     = false === $timestamp ? null : self::point_index( $timestamp, $from, $until );
			$count     = is_array( $row ) ? max( 0, (int) ( $row['count'] ?? 0 ) ) : 0;
			if ( null !== $index && $count > 0 ) {
				$sums[ $index ]   = ( $sums[ $index ] ?? 0 ) + max( 0, (int) ( $row['value'] ?? 0 ) ) * $count;
				$counts[ $index ] = ( $counts[ $index ] ?? 0 ) + $count;
			}
		}

		$means = array();
		for ( $index = 0, $size = ReportSeries::size( $from, $until ); $index < $size; $index++ ) {
			$means[] = isset( $counts[ $index ] ) ? (int) round( $sums[ $index ] / $counts[ $index ] ) : null;
		}

		return ReportSeries::carry_forward( $means );
	}

	/**
	 * Fold one page's measured time into the per-path means, the query string
	 * dropped so the path matches the traffic tables' labels.
	 *
	 * @param array<string,array{0:float,1:int}> $times Path => [mean ms, page loads].
	 * @return array<string,array{0:float,1:int}>
	 */
	private static function add_page_time( array $times, string $uri, float $load_time, int $count ): array {
		$path = (string) strtok( $uri, '?' );
		if ( '' === $path || $count <= 0 ) {
			return $times;
		}

		list( $mean, $samples ) = $times[ $path ] ?? array( 0.0, 0 );
		$total                  = $samples + $count;
		$times[ $path ]         = array( ( $mean * $samples + $load_time * $count ) / $total, $total );

		return $times;
	}

	/**
	 * Aggregate rows as `[label, figure]` pairs.
	 *
	 * @param array<int,array<string,mixed>> $rows Aggregate rows: label + metrics.
	 * @return array<int,array{0:string,1:int}>
	 */
	private static function label_rows( array $rows, string $metric ): array {
		return array_map(
			static function ( array $row ) use ( $metric ): array {
				return array( (string) $row['label'], (int) ( $row[ $metric ] ?? 0 ) );
			},
			$rows
		);
	}

	/**
	 * Panel rows as `[label, figure]` pairs, unlabelled rows left out.
	 *
	 * @param mixed $rows Panel rows: `[{label, total}]`.
	 * @return array<int,array{0:string,1:int}>
	 */
	private static function total_rows( $rows ): array {
		$result = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) && '' !== (string) ( $row['label'] ?? '' ) ) {
				$result[] = array( (string) $row['label'], (int) ( $row['total'] ?? 0 ) );
			}
		}

		return $result;
	}

	/**
	 * Requests per status class.
	 *
	 * @param array<int,array{0:string,1:int}> $rows Status code => requests.
	 * @return array<string,int>
	 */
	private static function statuses( array $rows ): array {
		$classes = array_fill_keys( self::STATUS_CLASSES, 0 );
		foreach ( $rows as list( $status, $requests ) ) {
			$class = substr( $status, 0, 1 ) . 'xx';
			if ( 3 === strlen( $status ) && isset( $classes[ $class ] ) ) {
				$classes[ $class ] += $requests;
			}
		}

		return $classes;
	}

	/**
	 * Requests per client type, from the crawler code each request was recorded with:
	 * no code for a client that did not identify as a bot, the catalogue category for
	 * a named crawler.
	 *
	 * @param array<int,array{0:string,1:int}> $rows Crawler code => requests.
	 * @return array<string,int>
	 */
	private static function clients( array $rows ): array {
		$categories = array();
		foreach ( CrawlerSignatures::ALL as $signature ) {
			$categories[ $signature['code'] ] = $signature['category'];
		}

		$clients = array_fill_keys(
			array( self::CLIENT_BROWSERS, self::CLIENT_AI, self::CLIENT_SEARCH, self::CLIENT_OTHER_BOTS, self::CLIENT_UNKNOWN_BOTS ),
			0
		);
		foreach ( $rows as list( $code, $requests ) ) {
			$code     = CrawlerSignatures::LEGACY_CODES[ $code ] ?? $code;
			$category = $categories[ $code ] ?? '';
			if ( '' === $code ) {
				$type = self::CLIENT_BROWSERS;
			} elseif ( UserAgentParser::UNKNOWN_CRAWLER_CODE === $code ) {
				$type = self::CLIENT_UNKNOWN_BOTS;
			} elseif ( in_array( $category, self::AI_CATEGORIES, true ) ) {
				$type = self::CLIENT_AI;
			} elseif ( in_array( $category, self::SEARCH_CATEGORIES, true ) ) {
				$type = self::CLIENT_SEARCH;
			} else {
				$type = self::CLIENT_OTHER_BOTS;
			}
			$clients[ $type ] += $requests;
		}

		return $clients;
	}
}
