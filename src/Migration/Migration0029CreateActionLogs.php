<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * The journal of the network admin's actions (today the quick actions: log out
 * everyone, reset passwords, reinstall, …): who ran which action, from which address,
 * when, and what it reported. Network-scoped and bounded by `network_id` like
 * `login_attempts`.
 *
 * `email` is the account's address at the time of the action, kept because the
 * account itself can be renamed or deleted later.
 */
class Migration0029CreateActionLogs implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::ACTION_LOGS );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `network_id` bigint unsigned NOT NULL,
			  `action` varchar(32) NOT NULL,
			  `user_id` bigint unsigned NOT NULL,
			  `email` varchar(100) NOT NULL DEFAULT '',
			  `ip` varchar(45) NOT NULL DEFAULT '',
			  `status` enum('success','partial','failed') NOT NULL,
			  `report` text NOT NULL,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  KEY `idx_network_id` (`network_id`, `id`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::ACTION_LOGS ) );
	}
}
