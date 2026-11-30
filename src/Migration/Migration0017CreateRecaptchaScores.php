<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * The reCAPTCHA score counters behind Login Security → Settings' "Request scores" chart.
 *
 * An aggregate of scored submissions: one row per network, UTC day, form and score bucket,
 * incremented with `INSERT … ON DUPLICATE KEY UPDATE`, so it holds no personal data.
 * Network-scoped like `login_attempts` — the login policy is the network's — and for the
 * same reason it carries `network_id` with no `DEFAULT`: one table per installation, and a
 * writer that forgets the network fails instead of filing its counts under network 0.
 */
class Migration0017CreateRecaptchaScores implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::RECAPTCHA_SCORES );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `network_id` bigint unsigned NOT NULL,
			  `day` date NOT NULL,
			  `form` varchar(32) NOT NULL,
			  `bucket` tinyint unsigned NOT NULL,
			  `hits` int unsigned NOT NULL DEFAULT 0,
			  PRIMARY KEY  (`network_id`, `day`, `form`, `bucket`),
			  KEY `idx_day` (`day`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::RECAPTCHA_SCORES ) );
	}
}
