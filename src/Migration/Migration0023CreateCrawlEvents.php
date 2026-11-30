<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/** Minimal local measurements omitted by the full request-log policy. */
class Migration0023CreateCrawlEvents implements MigrationInterface {

	public static function up(): void {
		$table = Tables::name( Tables::CRAWL_EVENTS );
		$c     = Schema::charset();
		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `blog_id` bigint unsigned NOT NULL,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `crawler_code` varchar(64) NOT NULL DEFAULT '',
			  `host` varchar(255) NOT NULL DEFAULT '',
			  `path` varchar(500) NOT NULL DEFAULT '',
			  `referer_host` varchar(255) NOT NULL DEFAULT '',
			  `mime_type` varchar(100) NOT NULL DEFAULT '',
			  `request_type` varchar(20) NOT NULL DEFAULT '',
			  `response_status` smallint unsigned NOT NULL DEFAULT 0,
			  `system_type` varchar(32) NOT NULL DEFAULT 'proxy',
			  `bytes_out` bigint unsigned NOT NULL DEFAULT 0,
			  PRIMARY KEY  (`id`),
			  KEY `idx_created_blog` (`created_at`, `blog_id`),
			  KEY `idx_blog_id` (`blog_id`, `id`)
			) ENGINE=InnoDB $c;"
		);
		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::CRAWL_EVENTS ) );
	}
}
