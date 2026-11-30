<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * Login history for Login Security → Login Attempts. Network-scoped like the
 * lockout itself: every blog signs in against the one `wp_users` table.
 *
 * `network_id` because the table sits under `base_prefix`, i.e. one per installation:
 * on a multi-network install each network is a tenant of its own, and its
 * administrators must see only its sign-ins. No `DEFAULT`, so a writer that forgets
 * it fails instead of filing the row under network 0.
 */
class Migration0015CreateLoginAttempts implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::LOGIN_ATTEMPTS );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `network_id` bigint unsigned NOT NULL,
			  `status` enum('success','failed') NOT NULL,
			  `username` varchar(60) NOT NULL DEFAULT '',
			  `ip` varchar(45) NOT NULL DEFAULT '',
			  `site` varchar(255) NOT NULL DEFAULT '',
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  KEY `idx_network_status_id` (`network_id`, `status`, `id`),
			  KEY `idx_network_id` (`network_id`, `id`),
			  KEY `idx_username_id` (`username`, `id`),
			  KEY `idx_created_at` (`created_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::LOGIN_ATTEMPTS ) );
	}
}
