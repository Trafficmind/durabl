<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * Platform IP blacklist verdict cache, keyed by the address itself.
 *
 * Network-scoped: the verdict is a property of the address as the panel sees it, not of
 * the blog that happened to ask — so one lookup serves every blog, and the `expires_at`
 * sweep runs once.
 */
class Migration0008CreateBlacklistCache implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::BLACKLIST_CACHE );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `ip` varchar(45) NOT NULL,
			  `verdict` enum('clean','blacklisted') NOT NULL,
			  `details` json DEFAULT NULL,
			  `checked_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `expires_at` datetime NOT NULL,
			  PRIMARY KEY  (`ip`),
			  KEY `idx_blacklist_cache_expires_at` (`expires_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::BLACKLIST_CACHE ) );
	}
}
