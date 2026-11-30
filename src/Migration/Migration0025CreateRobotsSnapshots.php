<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/** Observed robots policies retain their own forward-only validity intervals. */
class Migration0025CreateRobotsSnapshots implements MigrationInterface {

	public static function up(): void {
		$table = Tables::name( Tables::ROBOTS_SNAPSHOTS );
		$c     = Schema::charset();
		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `blog_id` bigint unsigned NOT NULL,
			  `origin` varchar(255) CHARACTER SET ascii NOT NULL,
			  `source_url` varchar(2048) CHARACTER SET ascii NOT NULL DEFAULT '',
			  `observed_at` datetime NOT NULL,
			  `checked_at` datetime NOT NULL,
			  `valid_from` datetime NOT NULL,
			  `valid_until` datetime NOT NULL,
			  `outcome` varchar(32) CHARACTER SET ascii NOT NULL,
			  `http_status` smallint unsigned NOT NULL DEFAULT 0,
			  `content_type` varchar(128) CHARACTER SET ascii NOT NULL DEFAULT '',
			  `body_sha256` char(64) CHARACTER SET ascii NOT NULL DEFAULT '',
			  `body` mediumblob NOT NULL,
			  PRIMARY KEY  (`id`),
			  KEY `idx_robots_blog_time` (`blog_id`, `valid_from`, `id`),
			  KEY `idx_robots_blog_id` (`blog_id`, `id`)
			) ENGINE=InnoDB $c;"
		);
		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::ROBOTS_SNAPSHOTS ) );
	}
}
