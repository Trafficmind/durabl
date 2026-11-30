<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

/**
 * The unified WAF/traffic log — the plugin's hottest write path, and the table whose
 * key layout has been measured more than any other. Four rules below are load-bearing;
 * all four were paid for once already.
 *
 * **1. `id` is `bigint unsigned AUTO_INCREMENT`. Never a random clustered key.** It
 * used to be a `binary(16)` UUID, i.e. 16 random bytes in the clustered key, so every
 * insert scattered and every `created_at` range read became one random page fetch per
 * row. On a million rows with a 128 MB pool: rollup dimension phase 66.5 s → 2.3 s
 * (675 000 physical page reads → 1 460), `DELETE … ORDER BY created_at LIMIT`
 * 38.9 s → 3.8 s on the *identical* statement, ~1 physical read per insert → 0, table
 * 784 → 570 MB. Do not reintroduce a random clustered key here, **and do not add a
 * UNIQUE index over a random value** — that is the same pathology on a smaller index,
 * paid on every request. The monotonic `id` is also what `RequestLogsPurger`'s trim
 * relies on to stay a right-edge delete.
 *
 * **2. No dimension-leading index.** Ten of them once existed (`ip`, `country`, `path`,
 * `response_status`, `browser`, `os`, `device_type`, `host`, `http_version`,
 * `ssl_protocol`) and were pure INSERT overhead: analytics filter a
 * `created_at`/`system_type` range and only *group* by the dimension, which a
 * dimension-leading index cannot serve. `crawler_code` deliberately has none either —
 * Crawl Control reads `traffic_crawlers`, and the only writer filtering that column is
 * the rollup, which already scans a bucket range through `idx_created_score`.
 *
 * **3. Two online-window indexes, not one combined.** `(created_at, blog_id, ip)` and
 * `(created_at, blog_id, path)` each *cover* one of the polled live-traffic reads
 * (measured on a 200 000-row window before `blog_id` joined them: 3.5 s → 0.09 s,
 * 3.6 s → 0.19 s, 15.2 s → 0.12 s). A single `(created_at, ip, path)` made the
 * timeline's `COUNT(DISTINCT ip)` 24 s — slower than no index at all. `created_at`
 * stays the leading column of every key here, so all four trees still append at the
 * right edge instead of dirtying random pages.
 *
 * **4. `blog_id` sits *after* `created_at`, never before it.** The network-wide readers
 * — the retention trim, the storage maintenance pass — walk a `created_at` range across
 * all blogs, and a blog-leading key would turn that into one range per blog. Inside the
 * two covering keys it is an equality between the range and the covered column, which
 * is exactly where a per-blog read wants it.
 *
 * `sent_mime_type`, `request_type`, `asn` and `asn_organization` carry no index for
 * reason 2, and store a zero value (`''` / `0`) rather than NULL when unresolved so
 * they aggregate like any other label.
 */
class Migration0003CreateRequestLogs implements MigrationInterface {

	/** Widest key here; see {@see Schema::add_index()} for why it is not in the CREATE. */
	private const PATH_INDEX          = '(`created_at`, `blog_id`, `path`)';
	private const PATH_INDEX_FALLBACK = '(`created_at`, `blog_id`, `path`(191))';

	public static function up(): void {
		$c     = Schema::charset();
		$blog  = '`' . BlogScope::COLUMN . '` bigint unsigned NOT NULL';
		$table = Tables::name( Tables::REQUEST_LOGS );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  {$blog},
			  `ip` varchar(45) NOT NULL DEFAULT '',
			  `country` char(2) NOT NULL DEFAULT '',
			  `asn` int unsigned NOT NULL DEFAULT 0,
			  `asn_organization` varchar(255) NOT NULL DEFAULT '',
			  `host` varchar(255) NOT NULL DEFAULT '',
			  `method` varchar(10) NOT NULL DEFAULT '',
			  `path` varchar(500) NOT NULL DEFAULT '',
			  `uri` varchar(2000) NOT NULL DEFAULT '',
			  `query_string` text DEFAULT NULL,
			  `user_agent` varchar(500) NOT NULL DEFAULT '',
			  `crawler_code` varchar(64) DEFAULT NULL,
			  `browser` varchar(32) NOT NULL DEFAULT 'unknown',
			  `os` varchar(32) NOT NULL DEFAULT 'unknown',
			  `device_type` varchar(16) NOT NULL DEFAULT 'unknown',
			  `ssl_protocol` varchar(16) NOT NULL DEFAULT '',
			  `referer` varchar(500) NOT NULL DEFAULT '',
			  `http_version` varchar(16) NOT NULL DEFAULT '',
			  `mime_type` varchar(64) NOT NULL DEFAULT '',
			  `sent_mime_type` varchar(64) NOT NULL DEFAULT '',
			  `request_type` varchar(8) NOT NULL DEFAULT '',
			  `x_forwarded_for` varchar(255) NOT NULL DEFAULT '',
			  `x_requested_with` varchar(64) NOT NULL DEFAULT '',
			  `bytes_in` int unsigned NOT NULL DEFAULT 0,
			  `bytes_out` int unsigned NOT NULL DEFAULT 0,
			  `response_status` smallint unsigned NOT NULL DEFAULT 0,
			  `system_type` varchar(64) NOT NULL DEFAULT 'proxy',
			  `anomaly_score` smallint unsigned NOT NULL DEFAULT 0,
			  `details` json DEFAULT NULL,
			  `user_id` bigint NULL,
			  `username` varchar(255) NULL,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  KEY `idx_system_type_score` (`system_type`, `created_at`, `anomaly_score`),
			  KEY `idx_created_score` (`created_at`, `anomaly_score`),
			  KEY `idx_created_blog_ip` (`created_at`, `blog_id`, `ip`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
		Schema::add_index( $table, 'idx_created_blog_path', self::PATH_INDEX, self::PATH_INDEX_FALLBACK );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::REQUEST_LOGS ) );
	}
}
