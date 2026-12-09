<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * One row per complete scan run: how many files it scanned, for the Malware scan
 * card's history chart.
 *
 * `scan_runs` cannot carry it: retention keeps the newest closed run and one complete
 * run beside it, so the history has to outlive the rows it describes. `run_id` is
 * UNIQUE, which makes a repeated write for the same run an update. Like `scan_runs`,
 * the table is the network's and has no owner blog.
 */
class Migration0049CreateScanHistory implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::SCAN_HISTORY );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `run_id` bigint unsigned NOT NULL,
			  `finished_at` datetime NOT NULL,
			  `scanned_files` int unsigned NOT NULL DEFAULT 0,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uniq_scan_history_run` (`run_id`),
			  KEY `idx_scan_history_finished_at` (`finished_at`)
			) ENGINE=InnoDB $c;"
		);
		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::SCAN_HISTORY ) );
	}
}
