<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

/**
 * The WAF's rule tables — custom DSL rules, access rules, rate limits — plus the two
 * tables that count against them.
 *
 * **The `blog_id` column and every key leading with it are gone**, dropped by
 * Migration0010: the rules are the network admin's, so one set protects every blog and
 * no row has an owner. Read that migration for the current key layout; this one stays as
 * it shipped, per the never-edit rule.
 *
 * `rate_limit_hits` never had the column: a counter row is a (rule, subject, window)
 * triple, and the rule is the network's. `purge_expired()` sweeps the whole table.
 */
class Migration0002CreateRuleTables implements MigrationInterface {

	public static function up(): void {
		$c      = Schema::charset();
		$blog   = '`' . BlogScope::COLUMN . '` bigint unsigned NOT NULL';
		$custom = Tables::name( Tables::CUSTOM_RULES );
		$access = Tables::name( Tables::ACCESS_RULES );
		$limits = Tables::name( Tables::RATE_LIMITS );
		$hits   = Tables::name( Tables::RATE_LIMIT_HITS );
		$c_logs = Tables::name( Tables::CUSTOM_RULES_LOGS );

		Schema::create(
			"CREATE TABLE `{$custom}` (
			  `id` binary(16) NOT NULL,
			  {$blog},
			  `name` varchar(255) NOT NULL,
			  `action` enum('challenge','block','allow') NOT NULL,
			  `enabled` tinyint(1) NOT NULL DEFAULT 1,
			  `expression` text NOT NULL,
			  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  KEY `idx_blog_enabled` (`blog_id`, `enabled`),
			  KEY `idx_blog_action` (`blog_id`, `action`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$access}` (
			  `id` binary(16) NOT NULL,
			  {$blog},
			  `action` varchar(50) NOT NULL,
			  `config_type` varchar(50) NOT NULL,
			  `value` varchar(255) NOT NULL,
			  `country_code` varchar(2) DEFAULT NULL,
			  `source` enum('manual','auto','ip_blacklist') NOT NULL DEFAULT 'manual',
			  `trigger_details` json DEFAULT NULL,
			  `notes` text DEFAULT NULL,
			  `expires_at` timestamp NULL DEFAULT NULL,
			  `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			  `deleted_at` timestamp NULL DEFAULT NULL,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uq_access_rule` (`blog_id`, `action`, `config_type`, `value`, `expires_at`),
			  KEY `idx_access_rules_deleted_at` (`blog_id`, `deleted_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$limits}` (
			  `id` binary(16) NOT NULL,
			  {$blog},
			  `name` varchar(255) NOT NULL,
			  `scope_type` enum('domain','links','expression') NOT NULL DEFAULT 'domain',
			  `threshold` int unsigned NOT NULL DEFAULT 1,
			  `threshold_interval` varchar(20) NOT NULL DEFAULT '10s',
			  `threshold_action` enum('block','challenge') NOT NULL DEFAULT 'block',
			  `action_duration` varchar(20) NOT NULL DEFAULT '10m',
			  `content_types` text NOT NULL,
			  `expression` text DEFAULT NULL,
			  `enabled` tinyint(1) NOT NULL DEFAULT 1,
			  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  KEY `idx_blog_enabled` (`blog_id`, `enabled`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$hits}` (
			  `rule_id` binary(16) NOT NULL,
			  `ip` varchar(45) NOT NULL,
			  `scope_key` varchar(32) NOT NULL DEFAULT '',
			  `window` bigint NOT NULL,
			  `hits` int unsigned NOT NULL DEFAULT 1,
			  `expires_at` datetime NOT NULL,
			  PRIMARY KEY  (`rule_id`, `ip`, `scope_key`, `window`),
			  KEY `idx_expires_at` (`expires_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$c_logs}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  {$blog},
			  `rule_id` binary(16) NOT NULL,
			  `context_hash` char(64) NOT NULL,
			  `bucket_started_at` timestamp NOT NULL DEFAULT '1970-01-02 00:00:01',
			  `count` int unsigned NOT NULL DEFAULT 1,
			  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uq_rule_hash_bucket` (`rule_id`, `context_hash`, `bucket_started_at`),
			  KEY `idx_rule_id` (`rule_id`),
			  KEY `idx_blog_bucket` (`blog_id`, `bucket_started_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $custom, $access, $limits, $hits, $c_logs );
	}

	public static function down(): void {
		Schema::drop(
			Tables::name( Tables::CUSTOM_RULES_LOGS ),
			Tables::name( Tables::RATE_LIMIT_HITS ),
			Tables::name( Tables::RATE_LIMITS ),
			Tables::name( Tables::ACCESS_RULES ),
			Tables::name( Tables::CUSTOM_RULES )
		);
	}
}
