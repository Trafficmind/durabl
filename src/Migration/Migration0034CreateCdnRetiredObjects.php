<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * CDN objects no tracked file points at any more, kept on the storage for a grace period
 * before the push deletes them (`Service\CdnSyncService`).
 *
 * A changed file goes up under a new versioned key, and a deleted one leaves its key
 * behind; either way a page cached before the change can still ask for the old object.
 * Deleting it the moment it was superseded turned every such page into a 404, so the key
 * is recorded here and removed only once `retired_at` is older than the window.
 *
 * `rel_path_hash` names the file the key belonged to, so the sweep can confirm with one
 * `uniq_rel_path_hash` lookup that the row has not come back to that very key (a file
 * reverted to an earlier version reuses its key) before it deletes anything. No owner
 * column: like `cdn_files`, the storage is the installation's.
 */
class Migration0034CreateCdnRetiredObjects implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::CDN_RETIRED_OBJECTS );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `rel_path_hash` char(32) NOT NULL,
			  `remote_key` varchar(1024) NOT NULL,
			  `retired_at` datetime NOT NULL,
			  PRIMARY KEY  (`id`),
			  KEY `idx_retired_at` (`retired_at`),
			  KEY `idx_rel_path_hash` (`rel_path_hash`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::CDN_RETIRED_OBJECTS ) );
	}
}
