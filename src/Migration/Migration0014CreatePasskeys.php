<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * WebAuthn credentials — the store behind Login Security → My Passkeys.
 *
 * **Network-scoped, and not by the usual argument.** The other shared tables describe
 * one installation-wide thing (the filesystem, the firewall, the CDN storage). This one
 * is per *user*, and it is network-scoped because `wp_users` is: an account exists once
 * for the whole installation and `wp-login.php` accepts its credentials on every blog,
 * so a passkey proving that account cannot belong to a blog. Rows are filtered by
 * `user_id` and by nothing else — this is the one table a subsite screen reads without a
 * `blog_id`, and the owner it is narrowed to is the account, not the site.
 *
 * `credential_id_hash` exists only because `credential_id` cannot be indexed: the
 * WebAuthn credential ID is up to 1023 bytes and the login lookup is an equality on it,
 * so the UNIQUE that makes one credential resolve to one row rides a sha256 of it
 * instead. It is a physical index key and nothing else — {@see
 * \Durabl\Plugin\Repository\PasskeyRepository} derives it and no other layer ever
 * sees it.
 *
 * `sign_count` is the authenticator's own counter, stored so a replayed assertion can be
 * refused; `last_used_at` is the display value beside it and is not a security signal.
 */
class Migration0014CreatePasskeys implements MigrationInterface {

	public static function up(): void {
		$c     = Schema::charset();
		$table = Tables::name( Tables::PASSKEYS );

		Schema::create(
			"CREATE TABLE `{$table}` (
			  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` bigint unsigned NOT NULL,
			  `credential_id` varbinary(1023) NOT NULL,
			  `credential_id_hash` binary(32) NOT NULL,
			  `public_key` blob NOT NULL,
			  `user_handle` varbinary(64) NOT NULL,
			  `sign_count` bigint unsigned NOT NULL DEFAULT 0,
			  `transports` varchar(255) NOT NULL DEFAULT '',
			  `label` varchar(255) NOT NULL DEFAULT '',
			  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			  `last_used_at` datetime DEFAULT NULL,
			  PRIMARY KEY  (`id`),
			  UNIQUE KEY `uq_passkeys_credential_hash` (`credential_id_hash`),
			  KEY `idx_passkeys_user_id` (`user_id`, `id`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $table );
	}

	public static function down(): void {
		Schema::drop( Tables::name( Tables::PASSKEYS ) );
	}
}
