<?php

namespace Durabl\Plugin\Tools\Analytics;

use Durabl\Plugin\Repository\Query\RequestLogMetrics;

defined( 'ABSPATH' ) || exit;

/**
 * The counter columns every `traffic_crawlers` row carries — the crawler-side twin
 * of {@see TrafficMetrics}, sharing its fold mechanics via {@see MetricColumns}.
 *
 * A separate vocabulary because the two tables answer different questions: Crawl
 * Control has no page views, visits or score buckets, and needs two figures the
 * traffic aggregates never expose (bytes scoped to allowed traffic, a blocked
 * count).
 *
 * Bytes are stored twice on purpose: `bytes_out` is all crawler traffic (the paths
 * table), `success_bytes_out` only what the proxy allowed. Deriving one from the
 * other would mean intersecting `system_type` with the breakdown label — the very
 * thing this table exists to avoid.
 */
class CrawlerMetrics {

	use MetricColumns;

	/**
	 * Counter column names, in schema order. Adding one means a migration plus a
	 * matching entry in {@see self::raw_selects()}.
	 *
	 * @var list<literal-string>
	 */
	public const COLUMNS = array(
		'requests',
		'bytes_out',
		'success_requests',
		'success_bytes_out',
		'blocked_requests',
	);

	/**
	 * Representative (non-additive) columns carried on `path` rows. `request_type`,
	 * not `mime_type`: the paths table's `content_type` field is the panel's
	 * request-type enum, which is what the UI labels. The legacy `mime_type` column
	 * still exists on the table and is no longer written or read.
	 */
	public const REPRESENTATIVE_COLUMNS = array( 'host', 'request_type' );

	/**
	 * Crawler metric aggregate expressions over raw request logs.
	 *
	 * @return array<string,string>
	 * @phpstan-return array<literal-string, literal-string>
	 */
	public static function raw_selects(): array {
		return array(
			'requests'          => 'COUNT(*)',
			'bytes_out'         => 'COALESCE(SUM(`bytes_out`), 0)',
			'success_requests'  => 'COUNT(CASE WHEN ' . RequestLogMetrics::CRAWL_ALLOWED . ' THEN 1 END)',
			'success_bytes_out' => 'COALESCE(SUM(CASE WHEN ' . RequestLogMetrics::CRAWL_ALLOWED . ' THEN `bytes_out` ELSE 0 END), 0)',
			'blocked_requests'  => 'COUNT(CASE WHEN ' . RequestLogMetrics::crawl_blocked() . ' THEN 1 END)',
		);
	}

	/**
	 * The representative columns are rewritten with the counters.
	 *
	 * @return string[]
	 * @phpstan-return list<literal-string>
	 */
	protected static function assigned_columns(): array {
		return array_merge( self::COLUMNS, self::REPRESENTATIVE_COLUMNS );
	}
}
