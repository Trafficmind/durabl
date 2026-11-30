<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

/**
 * The scanner's five tables, all network-scoped:
 *
 * **One filesystem per network ⇒ one run, one file index, one activity log.**
 * `scan_runs`, `scan_file_entries`, `scan_logs` and the remote-verdict cache
 * `malware_analysis_cache` carry no `blog_id`: they describe the shared `wp-content`
 * tree, which every blog of the network shares byte for byte. Indexing it once per blog
 * was the largest single waste the shared schema removes.
 *
 * `scan_issues` is created here **with** a `blog_id` and its three keys, and
 * {@see Migration0011ScanIssuesNetworkScope} drops both — no read ever filtered on the
 * column, and the scan is network-scoped down to its routes, so no blog is shown a subset
 * of the findings. Neither this file nor its SQL may be edited to remove them (never
 * modify a shipped migration); the table's current shape is 0011's.
 *
 * `scan_file_entries.malware_processed_run_id` is strictly a per-run progress marker —
 * never a verdict, and never mass-reset between runs (see Scanner/Checks/CLAUDE.md).
 * `malware_analysis_cache` is keyed by `rel_path_hash`, not by path: the column is a
 * `varchar` wide enough that matching it would be a scan.
 */
class Migration0005CreateScannerTables implements MigrationInterface {

	public static function up(): void {
		$c       = Schema::charset();
		$blog    = '`' . BlogScope::COLUMN . '` bigint unsigned NOT NULL';
		$runs    = Tables::name( Tables::SCAN_RUNS );
		$issues  = Tables::name( Tables::SCAN_ISSUES );
		$entries = Tables::name( Tables::SCAN_FILE_ENTRIES );
		$logs    = Tables::name( Tables::SCAN_LOGS );
		$malware = Tables::name( Tables::MALWARE_ANALYSIS_CACHE );

		Schema::create(
			"CREATE TABLE `{$runs}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `status` varchar(20) NOT NULL DEFAULT 'pending',
			  `started_at` datetime DEFAULT NULL,
			  `finished_at` datetime DEFAULT NULL,
			  `duration` int DEFAULT NULL,
			  `issue_count` int NOT NULL DEFAULT 0,
			  `count_critical` int NOT NULL DEFAULT 0,
			  `count_high` int NOT NULL DEFAULT 0,
			  `count_medium` int NOT NULL DEFAULT 0,
			  `count_low` int NOT NULL DEFAULT 0,
			  `error` text DEFAULT NULL,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  KEY `idx_scan_runs_status` (`status`),
			  KEY `idx_scan_runs_created_at` (`created_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$issues}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  {$blog},
			  `scan_run_id` bigint unsigned NOT NULL,
			  `type` varchar(50) NOT NULL,
			  `severity` varchar(10) NOT NULL,
			  `status` varchar(10) NOT NULL DEFAULT 'new',
			  `short_message` varchar(500) NOT NULL,
			  `long_message` text DEFAULT NULL,
			  `context` json DEFAULT NULL,
			  `ignore_hash` char(32) DEFAULT NULL,
			  `ignore_file_md5` char(32) DEFAULT NULL,
			  `rel_path_hash` char(32) NOT NULL DEFAULT '',
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  KEY `idx_scan_issues_blog_run` (`blog_id`, `scan_run_id`),
			  KEY `idx_scan_issues_blog_status` (`blog_id`, `status`),
			  KEY `idx_scan_issues_blog_severity` (`blog_id`, `severity`),
			  KEY `idx_scan_issues_type` (`type`),
			  KEY `idx_scan_issues_ignore_hash` (`ignore_hash`),
			  KEY `idx_scan_issues_rel_path_hash` (`scan_run_id`, `rel_path_hash`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$entries}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `rel_path` varchar(500) NOT NULL DEFAULT '',
			  `rel_path_hash` char(32) NOT NULL DEFAULT '',
			  `abs_path` varchar(1000) NOT NULL DEFAULT '',
			  `md5` char(32) NOT NULL DEFAULT '',
			  `md5_prev` char(32) NOT NULL DEFAULT '',
			  `content_scannable` tinyint NOT NULL DEFAULT 0,
			  `component_type` varchar(20) NOT NULL DEFAULT '',
			  `component_slug` varchar(200) NOT NULL DEFAULT '',
			  `component_name` varchar(200) NOT NULL DEFAULT '',
			  `component_version` varchar(30) NOT NULL DEFAULT '',
			  `file_status` varchar(15) NOT NULL DEFAULT 'unchecked',
			  `last_run_id` bigint NOT NULL DEFAULT 0,
			  `malware_processed_run_id` bigint unsigned NOT NULL DEFAULT 0,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uq_scan_file_entries_rel` (`rel_path_hash`),
			  KEY `idx_scan_file_entries_rel_path` (`rel_path`(191)),
			  KEY `idx_scan_file_entries_content` (`content_scannable`, `file_status`),
			  KEY `idx_scan_file_entries_unknown` (`file_status`, `abs_path`(191)),
			  KEY `idx_scan_file_entries_malware_run` (`malware_processed_run_id`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$logs}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `scan_run_id` bigint unsigned NOT NULL,
			  `check_id` varchar(80) DEFAULT NULL,
			  `level` varchar(20) NOT NULL,
			  `event` varchar(80) NOT NULL,
			  `message` varchar(1000) NOT NULL,
			  `context` json DEFAULT NULL,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  KEY `idx_scan_logs_run_id_id` (`scan_run_id`, `id`),
			  KEY `idx_scan_logs_run_id_created_at` (`scan_run_id`, `created_at`),
			  KEY `idx_scan_logs_level` (`level`),
			  KEY `idx_scan_logs_check_id` (`check_id`),
			  KEY `idx_scan_logs_event` (`event`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$malware}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `rel_path_hash` char(32) NOT NULL DEFAULT '',
			  `file_md5` char(32) NOT NULL DEFAULT '',
			  `score` decimal(4,2) NOT NULL DEFAULT 0.00,
			  `summary` varchar(255) NOT NULL DEFAULT '',
			  `analyzed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uq_malware_cache_path` (`rel_path_hash`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $runs, $issues, $entries, $logs, $malware );
	}

	public static function down(): void {
		Schema::drop(
			Tables::name( Tables::MALWARE_ANALYSIS_CACHE ),
			Tables::name( Tables::SCAN_LOGS ),
			Tables::name( Tables::SCAN_FILE_ENTRIES ),
			Tables::name( Tables::SCAN_ISSUES ),
			Tables::name( Tables::SCAN_RUNS )
		);
	}
}
