<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

/**
 * The RUM beacon store: one row per page load, Navigation-Timing plus Core Web Vitals.
 *
 * `request_id` is client-generated and is **not** joined to `request_logs` — the beacon
 * arrives from the browser long after the request row was committed, and the two
 * populations differ (a beacon needs JavaScript to run).
 *
 * Blog-scoped: a page load belongs to the blog that served the page. `blog_id` follows
 * `created_at` in the time key for the same reason as in `request_logs` — the retention
 * pass walks a time range across all blogs, per-blog reports filter inside it. The five
 * dimension keys are the ones the Web-Vitals breakdowns read and are left as they are;
 * see Migration0003 on why no *new* dimension-leading key belongs here.
 */
class Migration0004CreateMetricLogs implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$blog  = '`' . BlogScope::COLUMN . '` bigint unsigned NOT NULL';
		$table = Tables::name( Tables::METRIC_LOGS );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `request_id` binary(16) NOT NULL,
			  {$blog},
			  `uri` varchar(2048) NOT NULL DEFAULT '',
			  `host` varchar(255) NOT NULL DEFAULT '',
			  `referer` varchar(2048) NOT NULL DEFAULT '',
			  `country` char(2) NOT NULL DEFAULT '',
			  `browser` varchar(100) NOT NULL DEFAULT '',
			  `os` varchar(100) NOT NULL DEFAULT '',
			  `device_type` varchar(20) NOT NULL DEFAULT '',
			  `page_load_time` float DEFAULT NULL,
			  `request_time` float DEFAULT NULL,
			  `response_time` float DEFAULT NULL,
			  `processing_time` float DEFAULT NULL,
			  `lcp` float DEFAULT NULL,
			  `lcp_element` varchar(255) DEFAULT NULL,
			  `inp` float DEFAULT NULL,
			  `inp_element` varchar(255) DEFAULT NULL,
			  `cls` decimal(7,4) DEFAULT NULL,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`request_id`),
			  KEY `idx_created_blog` (`created_at`, `blog_id`),
			  KEY `idx_country_created` (`country`, `created_at`),
			  KEY `idx_browser_created` (`browser`, `created_at`),
			  KEY `idx_os_created` (`os`, `created_at`),
			  KEY `idx_host_created` (`host`, `created_at`),
			  KEY `idx_device_type_created` (`device_type`, `created_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::METRIC_LOGS ) );
	}
}
