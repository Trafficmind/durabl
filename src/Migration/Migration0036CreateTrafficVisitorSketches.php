<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * One distinct-visitor sketch per blog per day, for the Users change of a 30-day window.
 *
 * The visitors tier keeps a row per distinct visitor per day for 35 days, which cannot
 * hold the 30 days before a 30-day window without growing with traffic. A sketch costs a
 * few kilobytes a day however many visitors the day had, so these are kept for 62 days.
 * See `Tools/Analytics/CLAUDE.md`.
 *
 * `blog_id` leads the key, like every blog-scoped table: a deleted blog's sketches go with
 * the sweep driven by `Tables::blog_scoped()`. `visitors` is the exact count the day was
 * sketched from, kept so a sketch can be checked against what it summarises.
 */
class Migration0036CreateTrafficVisitorSketches implements MigrationInterface {

	public static function up(): void {
		$table = Tables::name( Tables::TRAFFIC_VISITOR_SKETCHES );
		$c     = Schema::charset();
		Schema::create(
			"CREATE TABLE `{$table}` (
			  `blog_id` bigint unsigned NOT NULL,
			  `day` date NOT NULL,
			  `sketch` varbinary(4100) NOT NULL,
			  `visitors` int unsigned NOT NULL DEFAULT 0,
			  `updated_at` datetime NOT NULL,
			  PRIMARY KEY  (`blog_id`, `day`),
			  KEY `idx_tvsk_purge` (`day`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::TRAFFIC_VISITOR_SKETCHES ) );
	}
}
