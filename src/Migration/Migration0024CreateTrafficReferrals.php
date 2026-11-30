<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/** Referral buckets have independent progress and cannot rewrite crawler history. */
class Migration0024CreateTrafficReferrals implements MigrationInterface {

	public static function up(): void {
		$table = Tables::name( Tables::TRAFFIC_REFERRALS );
		$c     = Schema::charset();
		Schema::create(
			"CREATE TABLE `{$table}` (
			  `resolution` char(2) CHARACTER SET ascii NOT NULL,
			  `dimension` varchar(12) CHARACTER SET ascii NOT NULL,
			  `blog_id` bigint unsigned NOT NULL,
			  `bucket_started_at` datetime NOT NULL,
			  `crawler_code` varchar(64) CHARACTER SET ascii NOT NULL,
			  `status_class` tinyint unsigned NOT NULL DEFAULT 0,
			  `label_hash` binary(8) NOT NULL,
			  `label` varchar(500) NOT NULL DEFAULT '',

			  `requests` int unsigned NOT NULL DEFAULT 0,
			  `bytes_out` bigint unsigned NOT NULL DEFAULT 0,
			  `success_requests` int unsigned NOT NULL DEFAULT 0,
			  `success_bytes_out` bigint unsigned NOT NULL DEFAULT 0,
			  `blocked_requests` int unsigned NOT NULL DEFAULT 0,
			  `host` varchar(255) NOT NULL DEFAULT '',
			  `request_type` varchar(8) NOT NULL DEFAULT '',

			  `updated_at` datetime NOT NULL,
			  PRIMARY KEY  (`resolution`, `dimension`, `blog_id`, `bucket_started_at`, `crawler_code`, `status_class`, `label_hash`),
			  KEY `idx_tref_purge` (`resolution`, `bucket_started_at`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::TRAFFIC_REFERRALS ) );
	}
}
