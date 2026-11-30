<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * CDN objects the scanner had quarantined (a deleted or repaired file) and the panel must
 * remove from the storage ({@see \Durabl\Plugin\Service\CdnPurgeTaskService}).
 *
 * A row lives until the panel confirms the deletion, so a lost request or a failed edge
 * refresh never leaves an infected object online. `key_hash` (md5 of `remote_key`) carries
 * the unique index: a 1024-character key exceeds the index length limit. No owner column:
 * like `cdn_files`, the storage is the installation's.
 */
class Migration0039CreateCdnPurgeTasks implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::CDN_PURGE_TASKS );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `key_hash` char(32) NOT NULL,
			  `remote_key` varchar(1024) NOT NULL,
			  `rel_path_hash` char(32) NOT NULL,
			  `job_id` char(36) DEFAULT NULL,
			  `state` varchar(16) NOT NULL DEFAULT 'queued',
			  `attempts` int unsigned NOT NULL DEFAULT 0,
			  `next_attempt_at` datetime NOT NULL,
			  `last_error_code` varchar(32) NOT NULL DEFAULT '',
			  `created_at` datetime NOT NULL,
			  `updated_at` datetime NOT NULL,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uniq_key_hash` (`key_hash`),
			  KEY `idx_state_due` (`state`, `next_attempt_at`),
			  KEY `idx_rel_path_hash` (`rel_path_hash`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::CDN_PURGE_TASKS ) );
	}
}
