<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * The record of each file the scanner deleted ({@see \Durabl\Plugin\Service\ScanFileBackupService}).
 *
 * The bytes live in the plugin's private tree under `token`, a random name; this row is the
 * only place that says which file they came from. `path_hash` (md5 of `file_path`) carries the
 * lookup key, since a 1000-character path exceeds the index length limit. `state` is `stored`
 * until the file is restored, `restored` after; a row is removed once `expires_at` has passed.
 * No owner column: one filesystem, so a copy belongs to the installation.
 */
class Migration0043CreateScanFileBackups implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::SCAN_FILE_BACKUPS );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `token` char(32) NOT NULL,
			  `path_hash` char(32) NOT NULL,
			  `file_path` varchar(1000) NOT NULL,
			  `size` bigint unsigned NOT NULL DEFAULT 0,
			  `sha256` char(64) NOT NULL,
			  `file_mode` smallint unsigned NOT NULL DEFAULT 0,
			  `finding_type` varchar(64) NOT NULL DEFAULT '',
			  `deleted_by` bigint unsigned NOT NULL DEFAULT 0,
			  `state` varchar(16) NOT NULL DEFAULT 'stored',
			  `expires_at` datetime NOT NULL,
			  `created_at` datetime NOT NULL,
			  `restored_at` datetime DEFAULT NULL,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uniq_token` (`token`),
			  KEY `idx_state_expires` (`state`, `expires_at`),
			  KEY `idx_path_hash` (`path_hash`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::SCAN_FILE_BACKUPS ) );
	}
}
