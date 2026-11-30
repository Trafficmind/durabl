<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * The day's page-load timings, summed, one row per blog per day: what the Page load change
 * of a 30-day window compares with.
 *
 * `metric_logs` keeps 31 days of one row per page load, which cannot hold the 30 days before
 * a 30-day window. A mean is not additive but its sum and its count are, so a day is kept as
 * the two numbers per timing and a window's mean of the day means is read back from them, a
 * row a day however much traffic there was. Kept for 62 days. See `Tools/Analytics/CLAUDE.md`.
 *
 * Each timing has its own count: the report averages a timing over the page loads that
 * carry it, and a load can carry `page_load_time` without `processing_time`. `blog_id` leads
 * the key like every blog-scoped table, so a deleted blog's rows go with its sweep.
 */
class Migration0037CreateTrafficPageLoadDays implements MigrationInterface {

	public static function up(): void {
		$table = Tables::name( Tables::TRAFFIC_PAGE_LOAD_DAYS );
		$c     = Schema::charset();
		Schema::create(
			"CREATE TABLE `{$table}` (
			  `blog_id` bigint unsigned NOT NULL,
			  `day` date NOT NULL,
			  `page_load_sum` double NOT NULL DEFAULT 0,
			  `page_load_count` int unsigned NOT NULL DEFAULT 0,
			  `request_sum` double NOT NULL DEFAULT 0,
			  `request_count` int unsigned NOT NULL DEFAULT 0,
			  `response_sum` double NOT NULL DEFAULT 0,
			  `response_count` int unsigned NOT NULL DEFAULT 0,
			  `processing_sum` double NOT NULL DEFAULT 0,
			  `processing_count` int unsigned NOT NULL DEFAULT 0,
			  `updated_at` datetime NOT NULL,
			  PRIMARY KEY  (`blog_id`, `day`),
			  KEY `idx_tpld_purge` (`day`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::TRAFFIC_PAGE_LOAD_DAYS ) );
	}
}
