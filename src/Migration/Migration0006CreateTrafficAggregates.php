<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

/**
 * The four pre-aggregated traffic tables behind every analytics report. Why aggregates
 * at all, the tier ladder and the folding invariants are in Tools/Analytics/CLAUDE.md;
 * what matters here is the key layout, which is not free to change.
 *
 * **`blog_id` is part of the primary key, not an extra column.** The rollup writes with
 * upsert semantics and clears whole (resolution, bucket) ranges, so on a shared table a
 * PK without `blog_id` does not interleave two blogs' series — the second blog to fold a
 * window *overwrites* the first one's numbers, and the only symptom is an implausible
 * chart.
 *
 * **Its position is `resolution`/`dimension` → `blog_id` → `bucket_started_at`.** A
 * per-blog report is then one contiguous range (leading equalities, then the bucket
 * range), inserts still append at the right edge of their own region, and the retention
 * purge keeps walking `(resolution, bucket)` across all blogs on the existing
 * `idx_*_purge` keys — which is why those stay two columns wide.
 *
 * **Key widths are deliberate.** `resolution`/`dimension`/`crawler_code` are ASCII
 * because they sit in the clustered PK, where utf8mb4 would triple their width; `label`
 * is utf8mb4 (paths and user agents are not ASCII) but stays out of the key, which
 * carries `label_hash binary(8)` instead.
 *
 * **Metrics are columns, and additive.** Every report is a `SUM()` over a bucket range,
 * which is what makes folding a fine tier into a coarse one valid. `score_*` pre-buckets
 * `anomaly_score` (it can be neither summed nor averaged); `waf_events` and `threats` are
 * separate counters because they count separate populations. `traffic_crawlers` carries
 * both `bytes_out` and `success_bytes_out` for the same reason — the paths table wants all
 * crawler bytes, "allowed traffic over time" only the proxied ones — and its
 * representative field is `request_type` (the enum the UI labels), not `mime_type`.
 */
class Migration0006CreateTrafficAggregates implements MigrationInterface {

	public static function up(): void {
		$c          = Schema::charset();
		$blog       = '`' . BlogScope::COLUMN . '` bigint unsigned NOT NULL';
		$totals     = Tables::name( Tables::TRAFFIC_TOTALS );
		$dimensions = Tables::name( Tables::TRAFFIC_DIMENSIONS );
		$visitors   = Tables::name( Tables::TRAFFIC_VISITORS );
		$crawlers   = Tables::name( Tables::TRAFFIC_CRAWLERS );

		Schema::create(
			"CREATE TABLE `{$totals}` (
			  `resolution` char(2) CHARACTER SET ascii NOT NULL,
			  {$blog},
			  `bucket_started_at` datetime NOT NULL,

			  `requests` int unsigned NOT NULL DEFAULT 0,
			  `bytes_out` bigint unsigned NOT NULL DEFAULT 0,
			  `page_views` int unsigned NOT NULL DEFAULT 0,
			  `visits` int unsigned NOT NULL DEFAULT 0,
			  `api_requests` int unsigned NOT NULL DEFAULT 0,
			  `waf_events` int unsigned NOT NULL DEFAULT 0,
			  `threats` int unsigned NOT NULL DEFAULT 0,
			  `score_1_4` int unsigned NOT NULL DEFAULT 0,
			  `score_5_9` int unsigned NOT NULL DEFAULT 0,
			  `score_10_14` int unsigned NOT NULL DEFAULT 0,
			  `score_15p` int unsigned NOT NULL DEFAULT 0,
			  `unique_ips` int unsigned NOT NULL DEFAULT 0,

			  `updated_at` datetime NOT NULL,
			  PRIMARY KEY  (`resolution`, `blog_id`, `bucket_started_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$dimensions}` (
			  `resolution` char(2) CHARACTER SET ascii NOT NULL,
			  `dimension` varchar(24) CHARACTER SET ascii NOT NULL,
			  {$blog},
			  `bucket_started_at` datetime NOT NULL,
			  `label_hash` binary(8) NOT NULL,
			  `label` varchar(500) NOT NULL DEFAULT '',

			  `requests` int unsigned NOT NULL DEFAULT 0,
			  `bytes_out` bigint unsigned NOT NULL DEFAULT 0,
			  `page_views` int unsigned NOT NULL DEFAULT 0,
			  `visits` int unsigned NOT NULL DEFAULT 0,
			  `api_requests` int unsigned NOT NULL DEFAULT 0,
			  `waf_events` int unsigned NOT NULL DEFAULT 0,
			  `threats` int unsigned NOT NULL DEFAULT 0,
			  `score_1_4` int unsigned NOT NULL DEFAULT 0,
			  `score_5_9` int unsigned NOT NULL DEFAULT 0,
			  `score_10_14` int unsigned NOT NULL DEFAULT 0,
			  `score_15p` int unsigned NOT NULL DEFAULT 0,

			  `updated_at` datetime NOT NULL,
			  PRIMARY KEY  (`resolution`, `dimension`, `blog_id`, `bucket_started_at`, `label_hash`),
			  KEY `idx_tdim_purge` (`resolution`, `bucket_started_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$visitors}` (
			  `resolution` char(2) CHARACTER SET ascii NOT NULL,
			  {$blog},
			  `bucket_started_at` datetime NOT NULL,
			  `ip_hash` binary(8) NOT NULL,
			  `country` char(2) CHARACTER SET ascii NOT NULL DEFAULT '',
			  `requests` int unsigned NOT NULL DEFAULT 0,
			  `waf_events` int unsigned NOT NULL DEFAULT 0,
			  `threats` int unsigned NOT NULL DEFAULT 0,
			  PRIMARY KEY  (`resolution`, `blog_id`, `bucket_started_at`, `ip_hash`),
			  KEY `idx_tvis_country` (`resolution`, `blog_id`, `bucket_started_at`, `country`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$crawlers}` (
			  `resolution` char(2) CHARACTER SET ascii NOT NULL,
			  `dimension` varchar(12) CHARACTER SET ascii NOT NULL,
			  {$blog},
			  `bucket_started_at` datetime NOT NULL,
			  `crawler_code` varchar(64) CHARACTER SET ascii NOT NULL,
			  `status_class` tinyint unsigned NOT NULL DEFAULT 0,
			  `label_hash` binary(8) NOT NULL,
			  `label` varchar(500) NOT NULL DEFAULT '',

			  `requests` int unsigned NOT NULL DEFAULT 0,
			  `bytes_out` bigint unsigned NOT NULL DEFAULT 0,
			  `success_requests` int unsigned NOT NULL DEFAULT 0,
			  `success_bytes_out` bigint unsigned NOT NULL DEFAULT 0,
			  `blocked_requests` int unsigned NOT NULL DEFAULT 0,
			  `host` varchar(255) NOT NULL DEFAULT '',
			  `request_type` varchar(8) NOT NULL DEFAULT '',

			  `updated_at` datetime NOT NULL,
			  PRIMARY KEY  (`resolution`, `dimension`, `blog_id`, `bucket_started_at`, `crawler_code`, `status_class`, `label_hash`),
			  KEY `idx_tcrawl_purge` (`resolution`, `bucket_started_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $totals, $dimensions, $visitors, $crawlers );
	}

	public static function down(): void {
		Schema::drop(
			Tables::name( Tables::TRAFFIC_CRAWLERS ),
			Tables::name( Tables::TRAFFIC_VISITORS ),
			Tables::name( Tables::TRAFFIC_DIMENSIONS ),
			Tables::name( Tables::TRAFFIC_TOTALS )
		);
	}
}
