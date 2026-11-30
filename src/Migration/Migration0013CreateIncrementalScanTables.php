<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * The incremental scan pipeline's three tables, network-scoped like the rest of the
 * scanner (one filesystem per installation, so no `blog_id`):
 *
 * - `scan_file_state`: the delta walk's `(size, mtime)` baseline per monitored file,
 *   stamped with the token of the generation that last saw it;
 * - `scan_path_queue`: the pending-path queue — one row per path (`rel_path_hash`
 *   UNIQUE), whose conditional state transitions are the whole concurrency model;
 * - `scan_incremental_findings`: one row per logical finding (`identity_hash` UNIQUE,
 *   the ignore-rule identity), with its active/resolved lifecycle.
 *
 * `rel_path` is `varchar(1000)` everywhere — the pipeline's supported path length,
 * longer paths are refused rather than truncated — and every lookup goes through
 * `rel_path_hash = md5(rel_path)`, the same key `scan_file_entries` and
 * `malware_analysis_cache` use, so no index is bound by the path's width.
 */
class Migration0013CreateIncrementalScanTables implements MigrationInterface {

	public static function up(): void {
		$c        = Schema::charset();
		$state    = Tables::name( Tables::SCAN_FILE_STATE );
		$queue    = Tables::name( Tables::SCAN_PATH_QUEUE );
		$findings = Tables::name( Tables::SCAN_INCREMENTAL_FINDINGS );

		Schema::create(
			"CREATE TABLE `{$state}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `rel_path` varchar(1000) NOT NULL,
			  `rel_path_hash` char(32) NOT NULL,
			  `size` bigint unsigned NOT NULL DEFAULT 0,
			  `mtime` bigint NOT NULL DEFAULT 0,
			  `last_seen_token` char(32) NOT NULL DEFAULT '',
			  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uniq_scan_file_state_path` (`rel_path_hash`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$queue}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `rel_path` varchar(1000) NOT NULL,
			  `rel_path_hash` char(32) NOT NULL,
			  `source` varchar(20) NOT NULL DEFAULT '',
			  `status` varchar(10) NOT NULL DEFAULT 'pending',
			  `phase` varchar(10) DEFAULT NULL,
			  `dirty` tinyint(1) NOT NULL DEFAULT 0,
			  `claim_token` char(32) DEFAULT NULL,
			  `lease_until` datetime DEFAULT NULL,
			  `attempts` smallint unsigned NOT NULL DEFAULT 0,
			  `retry_count` smallint unsigned NOT NULL DEFAULT 0,
			  `last_error` varchar(32) DEFAULT NULL,
			  `available_at` datetime NOT NULL,
			  `analysis_md5` char(32) DEFAULT NULL,
			  `submitted_at` datetime DEFAULT NULL,
			  `next_poll_at` datetime DEFAULT NULL,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uniq_scan_path_queue_path` (`rel_path_hash`),
			  KEY `idx_scan_path_queue_available` (`status`, `available_at`),
			  KEY `idx_scan_path_queue_lease` (`status`, `lease_until`),
			  KEY `idx_scan_path_queue_poll` (`status`, `next_poll_at`),
			  KEY `idx_scan_path_queue_claim` (`claim_token`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$findings}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `identity_hash` char(32) NOT NULL,
			  `rel_path` varchar(1000) NOT NULL,
			  `rel_path_hash` char(32) NOT NULL,
			  `type` varchar(50) NOT NULL,
			  `severity` varchar(10) NOT NULL,
			  `status` varchar(10) NOT NULL DEFAULT 'active',
			  `resolution` varchar(10) DEFAULT NULL,
			  `monitored` tinyint(1) NOT NULL DEFAULT 1,
			  `engine` varchar(10) NOT NULL,
			  `content_md5` char(32) NOT NULL,
			  `short_message` varchar(500) NOT NULL,
			  `long_message` text DEFAULT NULL,
			  `context` json DEFAULT NULL,
			  `detected_at` datetime NOT NULL,
			  `last_confirmed_at` datetime NOT NULL,
			  `resolved_at` datetime DEFAULT NULL,
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uniq_scan_incremental_identity` (`identity_hash`),
			  KEY `idx_scan_incremental_path` (`rel_path_hash`),
			  KEY `idx_scan_incremental_status_severity` (`status`, `severity`),
			  KEY `idx_scan_incremental_status_resolved` (`status`, `resolved_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $state, $queue, $findings );
	}

	public static function down(): void {
		Schema::drop(
			Tables::name( Tables::SCAN_INCREMENTAL_FINDINGS ),
			Tables::name( Tables::SCAN_PATH_QUEUE ),
			Tables::name( Tables::SCAN_FILE_STATE )
		);
	}
}
