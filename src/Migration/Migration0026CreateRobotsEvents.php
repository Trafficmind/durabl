<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/** Bounded, identity-free observations and background-only access-rule verdicts. */
class Migration0026CreateRobotsEvents implements MigrationInterface {
	public static function up(): void {
		$table = Tables::name( Tables::ROBOTS_EVENTS );
		$c     = Schema::charset();
		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `blog_id` bigint unsigned NOT NULL,
			  `created_at` datetime NOT NULL,
			  `origin` varchar(255) CHARACTER SET ascii NOT NULL,
			  `path` varbinary(500) NOT NULL,
			  `crawler_code` varchar(64) CHARACTER SET ascii NOT NULL DEFAULT '',
			  `product` varchar(128) CHARACTER SET ascii NOT NULL DEFAULT '',
			  `is_robots` tinyint unsigned NOT NULL DEFAULT 0,
			  `uncertain` tinyint unsigned NOT NULL DEFAULT 0,
			  `response_status` smallint unsigned NOT NULL DEFAULT 0,
			  `decision` varchar(12) CHARACTER SET ascii NOT NULL DEFAULT 'pending',
			  `directive` varbinary(512) NOT NULL DEFAULT '',
			  PRIMARY KEY  (`id`),
			  KEY `idx_robot_event_time` (`blog_id`, `created_at`, `id`),
			  KEY `idx_robot_event_pending` (`blog_id`, `decision`, `id`),
			  KEY `idx_robot_event_id` (`blog_id`, `id`),
			  KEY `idx_robot_pending_owners` (`decision`, `blog_id`, `created_at`),
			  KEY `idx_robot_expired` (`created_at`, `id`)
			) ENGINE=InnoDB $c;"
		);
		Schema::assert_created( $table );
	}
	public static function down(): void {
		Schema::drop( Tables::name( Tables::ROBOTS_EVENTS ) );
	}
}
