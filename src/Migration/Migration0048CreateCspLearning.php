<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * What CSP (Content Security Policy) learning mode collects: the sources browsers
 * reported per directive (`csp_sources`) and the pages that reported each one
 * (`csp_source_pages`).
 *
 * Bounded by `network_id` like `action_logs`: the policy is the network's, and every
 * read, limit, purge and reset names the current network. `directive`, `source` and
 * `page` are ASCII, so each UNIQUE key stays within the 767-byte index limit of older
 * row formats; their binary collation makes the keys match exactly what the collector
 * compares (a path is case-sensitive).
 */
class Migration0048CreateCspLearning implements MigrationInterface {

	public static function up(): void {
		$c       = Schema::charset();
		$sources = Tables::name( Tables::CSP_SOURCES );
		$pages   = Tables::name( Tables::CSP_SOURCE_PAGES );

		Schema::create(
			"CREATE TABLE `{$sources}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `network_id` bigint unsigned NOT NULL,
			  `directive` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			  `source` varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			  `dismissed` tinyint unsigned NOT NULL DEFAULT 0,
			  `created_at` datetime NOT NULL,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uniq_network_directive_source` (`network_id`, `directive`, `source`)
			) ENGINE=InnoDB $c;"
		);
		Schema::assert_created( $sources );

		Schema::create(
			"CREATE TABLE `{$pages}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `network_id` bigint unsigned NOT NULL,
			  `source_id` bigint unsigned NOT NULL,
			  `page` varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			  `created_at` datetime NOT NULL,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uniq_network_source_page` (`network_id`, `source_id`, `page`)
			) ENGINE=InnoDB $c;"
		);
		Schema::assert_created( $pages );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::CSP_SOURCE_PAGES ) );
		Schema::drop( Tables::name( Tables::CSP_SOURCES ) );
	}
}
