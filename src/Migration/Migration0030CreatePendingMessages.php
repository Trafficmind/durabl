<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * Emails waiting for the background sender (`Notifications\MessageSender`).
 *
 * A row names the recipient account and what to send, never the message itself: the
 * address, the language and any one-time link are resolved when it is sent. A reset
 * link is a credential and must not sit in the database, and it would be dead anyway
 * once a newer one was issued. Bounded by `network_id` like `action_logs`, because the
 * links point at one network.
 */
class Migration0030CreatePendingMessages implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::PENDING_MESSAGES );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `network_id` bigint unsigned NOT NULL,
			  `kind` varchar(64) NOT NULL,
			  `user_id` bigint unsigned NOT NULL,
			  `payload` text NOT NULL,
			  `status` enum('pending','sending','failed') NOT NULL DEFAULT 'pending',
			  `attempts` tinyint unsigned NOT NULL DEFAULT 0,
			  `error` varchar(64) NOT NULL DEFAULT '',
			  `available_at` datetime NOT NULL,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  KEY `idx_due` (`network_id`, `status`, `available_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::PENDING_MESSAGES ) );
	}
}
