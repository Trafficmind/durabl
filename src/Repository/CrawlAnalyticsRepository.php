<?php
namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Repository\Query\TrafficCrawlerQueries;
use Durabl\Plugin\Repository\Query\TrafficReferralQueries;

defined( 'ABSPATH' ) || exit;

/**
 * Front door for every Crawl Control report computed locally. A pass-through over
 * {@see TrafficCrawlerQueries}: it exists so `AICrawlersService` keeps talking to
 * repositories only, and so the page's source is named in exactly one place.
 *
 * Crawler methods read `traffic_crawlers`, referral methods `traffic_referrals`;
 * `request_logs` is never a report source, holding
 * minutes of history at real traffic against windows measured in days. A tier that
 * has not caught up reports the history it holds.
 *
 * Throughout: `$period` is an analytics period, `$codes` the selected crawler codes
 * (a *filter*, not a breakdown — see Tools/Analytics/CLAUDE.md).
 */
class CrawlAnalyticsRepository {

	/**
	 * Allowed requests per crawler code — the Crawlers tab's request column.
	 *
	 * @param string[] $codes
	 * @return array<string,int>
	 */
	public function success_by_code( string $period, array $codes ): array {
		return TrafficCrawlerQueries::totals_by_code( $period, $codes, 'success_requests' );
	}

	/**
	 * Blocked requests per crawler code — the Crawlers table's "Blocked" figure beside
	 * the allowed one.
	 *
	 * @param string[] $codes
	 * @return array<string,int>
	 */
	public function blocked_by_code( string $period, array $codes ): array {
		return TrafficCrawlerQueries::totals_by_code( $period, $codes, 'blocked_requests' );
	}

	/**
	 * Allowed bytes per crawler code — `success_bytes_out`, not `bytes_out`: the two
	 * populations differ on any site whose WAF blocks crawler traffic.
	 *
	 * @param string[] $codes
	 * @return array<string,int>
	 */
	public function bytes_by_code( string $period, array $codes ): array {
		return TrafficCrawlerQueries::totals_by_code( $period, $codes, 'success_bytes_out' );
	}

	/**
	 * Request history (allowed plus blocked) per crawler code.
	 *
	 * @param string[] $codes
	 * @return array<string,array<int,array{period:string,value:int}>>
	 */
	public function history_by_code( string $period, array $codes ): array {
		return TrafficCrawlerQueries::series_by_code( $period, $codes );
	}

	/**
	 * Window and previous-window request totals for the selected crawlers.
	 *
	 * @param string[] $codes
	 * @return array{total:int,success:int,blocked:int,prev_total:int,prev_success:int,prev_blocked:int}
	 */
	public function request_totals( string $period, array $codes ): array {
		return TrafficCrawlerQueries::request_totals( $period, $codes );
	}

	/**
	 * Request series for the selected crawlers, split allowed vs blocked.
	 *
	 * @param string[] $codes
	 * @return array<int,array{period:string,total_request:int,success_requests:int,blocked_requests:int}>
	 */
	public function requests_series( string $period, array $codes ): array {
		return TrafficCrawlerQueries::requests_series( $period, $codes );
	}

	/**
	 * Per-crawler company rows, with the previous window for the trend.
	 *
	 * @param string[] $codes
	 * @return array<int,array{code:string,total_requests:int,success:int,prev_success:int}>
	 */
	public function company_rows( string $period, array $codes ): array {
		return TrafficCrawlerQueries::company_rows( $period, $codes );
	}

	/**
	 * Most common crawler response status across allowed and blocked traffic.
	 *
	 * @param string[] $codes
	 * @return array{code:int,requests:int}|null
	 */
	public function top_status( string $period, array $codes ): ?array {
		return TrafficCrawlerQueries::top_status( $period, $codes );
	}

	/**
	 * Response-status-class breakdown series for the selected crawlers.
	 *
	 * @param string[] $codes
	 * @return array<int,array{label:string,total:int,stats:array<int,array{period:string,value:int}>}>
	 */
	public function status_series( string $period, array $codes, int $limit ): array {
		return TrafficCrawlerQueries::status_series( $period, $codes, $limit );
	}

	/**
	 * Allowed crawler traffic over time, faceted by source and metric type.
	 *
	 * @param string[] $codes
	 * @return array<int,array{label:string,total:int,stats:array<int,array{period:string,value:int}>}>
	 */
	public function traffic_over_time( string $period, array $codes, string $source, string $metric_type, int $limit ): array {
		return TrafficCrawlerQueries::traffic_over_time( $period, $codes, $source, $metric_type, $limit );
	}

	/**
	 * Paginated crawled-path aggregates — a top-N view, since path labels are truncated
	 * per bucket, so `totalCount` counts named paths rather than every distinct path
	 * requested. Window totals come from the `__all__` rows and are exact.
	 *
	 * @param string[] $codes
	 * @return array{data:array<int,array<string,mixed>>,totalCount:int}
	 */
	public function paths( string $period, array $codes, int $status, int $start, int $end ): array {
		return TrafficCrawlerQueries::paths( $period, $codes, $status, $start, $end );
	}

	/**
	 * Every crawled-path aggregate in the window, for PHP pattern normalisation.
	 *
	 * @param string[] $codes
	 * @return array<int,array<string,mixed>>
	 */
	public function path_rows( string $period, array $codes, int $status ): array {
		return TrafficCrawlerQueries::path_rows( $period, $codes, $status );
	}
	/**
	 * Referral rows are ordinary visitor requests attributed to one primary AI vendor.
	 *
	 * @param string[] $codes
	 * @return array<int, array<string, mixed>> Each row: code, total, previous.
	 */
	public function referral_totals_by_code( string $period, array $codes ): array {
		return TrafficReferralQueries::totals_by_code( $period, $codes );
	}

	/**
	 * Current-window referral series for a set of vendor codes.
	 *
	 * @param string[] $codes
	 * @return array<int, array{period: string, value: int}>
	 */
	public function referral_series( string $period, array $codes ): array {
		return TrafficReferralQueries::series( $period, $codes );
	}

	/**
	 * Referral traffic per vendor, broken down by source host or destination path.
	 *
	 * @param array<string, string> $companies Crawler code => company name.
	 * @return array<int, array{label: string, total: int, series: array<int, array{label: string, total: int, stats: array<int, array{period: string, value: int}>}>}>
	 */
	public function referral_traffic( string $period, array $companies, int $limit, string $metric_type ): array {
		return TrafficReferralQueries::traffic( $period, $companies, $limit, $metric_type );
	}
}
