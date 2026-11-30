<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Drops `blog_id` from the four rule tables — the WAF is the network's, not a blog's.
 *
 * Migration0002 created them with an owner column, on the assumption that each blog would
 * write its own rules. It does not: creating and editing custom rules, access rules and
 * rate limits is a network-admin surface (`Admin::pages()`, and every route in the four
 * controllers carries `Scope::requires( Scope::NETWORK )`), so one rule set protects every
 * blog and there is nobody left to own a row. A column nothing reads would be a column the
 * next writer forgets — and, with no `DEFAULT`, that write fails.
 *
 * Every key that carried the owner is rebuilt without it rather than left to shrink in
 * place: dropping a column removes it from the keys it sits in, which would leave
 * `idx_blog_enabled` covering `(enabled)` under a name naming a column that no longer
 * exists. `access_rules` needs two data steps first, while the owner is still readable — see
 * {@see self::drop_foreign_allow_rules()} and {@see self::drop_cross_blog_duplicates()}.
 */
class Migration0010DropRuleBlogIds implements MigrationInterface {

	/** Rows per de-duplication batch, and the throwaway key that makes its join seekable. */
	private const DEDUPE_BATCH_SIZE = 500;
	private const DEDUPE_INDEX      = 'tmp_dedupe_access_rule';

	/**
	 * The keys Migration0002 created with the owner column: table suffix => name =>
	 * definition. Read by `down()`, which restores them.
	 */
	private const OWNED_KEYS = array(
		Tables::CUSTOM_RULES      => array(
			'idx_blog_enabled' => 'INDEX `idx_blog_enabled` (`blog_id`, `enabled`)',
			'idx_blog_action'  => 'INDEX `idx_blog_action` (`blog_id`, `action`)',
		),
		Tables::ACCESS_RULES      => array(
			'uq_access_rule'              => 'UNIQUE KEY `uq_access_rule` (`blog_id`, `action`, `config_type`, `value`, `expires_at`)',
			'idx_access_rules_deleted_at' => 'INDEX `idx_access_rules_deleted_at` (`blog_id`, `deleted_at`)',
		),
		Tables::RATE_LIMITS       => array(
			'idx_blog_enabled' => 'INDEX `idx_blog_enabled` (`blog_id`, `enabled`)',
		),
		Tables::CUSTOM_RULES_LOGS => array(
			'idx_blog_bucket' => 'INDEX `idx_blog_bucket` (`blog_id`, `bucket_started_at`)',
		),
	);

	/** The same keys without the owner column, in the same order. */
	private const OWNERLESS_KEYS = array(
		Tables::CUSTOM_RULES      => array(
			'idx_enabled' => 'INDEX `idx_enabled` (`enabled`)',
			'idx_action'  => 'INDEX `idx_action` (`action`)',
		),
		Tables::ACCESS_RULES      => array(
			'uq_access_rule'              => 'UNIQUE KEY `uq_access_rule` (`action`, `config_type`, `value`, `expires_at`)',
			'idx_access_rules_deleted_at' => 'INDEX `idx_access_rules_deleted_at` (`deleted_at`)',
		),
		Tables::RATE_LIMITS       => array(
			'idx_enabled' => 'INDEX `idx_enabled` (`enabled`)',
		),
		Tables::CUSTOM_RULES_LOGS => array(
			'idx_bucket' => 'INDEX `idx_bucket` (`bucket_started_at`)',
		),
	);

	/**
	 * **The column gates only what needs it, never the whole table.** Taking it as a
	 * "already migrated" marker is the obvious shape and the wrong one: a pass that
	 * dropped the column and then failed to add the narrowed keys — a rejected
	 * `ADD UNIQUE`, a lock timeout — leaves no version stamped, and the retry would skip
	 * the table on that very marker. `access_rules` would stay without uniqueness while
	 * the chain reports success, which is exactly what {@see self::drop_cross_blog_duplicates()}
	 * exists to prevent. So the key rebuild runs on every pass and no-ops once the keys
	 * are there; only the data steps and the drop are guarded by the column.
	 */
	public static function up(): void {
		foreach ( self::OWNED_KEYS as $suffix => $keys ) {
			$table = Tables::name( $suffix );

			// While the column is there, the owned keys still lead with it. They go first:
			// that is what keeps `DROP COLUMN` from shrinking a key in place, under a name
			// naming a column that no longer exists.
			if ( self::has_owner_column( $table ) ) {
				self::drop_keys( $table, array_keys( $keys ) );

				if ( Tables::ACCESS_RULES === $suffix ) {
					self::drop_foreign_allow_rules( $table );
					self::drop_cross_blog_duplicates( $table );
				}

				self::drop_owner_column( $table );
			}

			self::add_keys( $table, self::OWNERLESS_KEYS[ $suffix ] );
		}
	}

	/**
	 * Guarded step by step for the reason {@see self::up()} gives, mirrored — but never
	 * throwing: `Migrator::rollback()` abandons the descending chain on an exception, and
	 * `Migration0002::down()` drops these five tables a few steps later. Failing to restore
	 * a column nothing will read must not be what leaves every table in the database.
	 */
	public static function down(): void {
		global $wpdb;

		foreach ( self::OWNED_KEYS as $suffix => $keys ) {
			$table = Tables::name( $suffix );

			try {
				if ( ! self::has_owner_column( $table ) ) {
					self::drop_keys( $table, array_keys( self::OWNERLESS_KEYS[ $suffix ] ) );

					$suppress = $wpdb->suppress_errors();
					$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `" . BlogScope::COLUMN . '` bigint unsigned NOT NULL' );
					// Existing rows predate any owner, and the network's rules are the main site's
					// as far as a per-blog schema can express it.
					$wpdb->query( "UPDATE `{$table}` SET `" . BlogScope::COLUMN . '` = ' . (int) Network::main_site_id() );
					$wpdb->suppress_errors( $suppress );
				}

				self::add_keys( $table, $keys );
			} catch ( \Throwable $e ) {
				Logger::log_warning(
					"Migration0010: rollback of {$table} skipped; the table is dropped by Migration0002 anyway.",
					array( 'error' => $e->getMessage() )
				);
			}
		}
	}

	/**
	 * Drop `allow` rows that belonged to a blog other than the main site.
	 *
	 * The de-duplication below merges only rows that are already identical; two blogs
	 * disagreeing about the same address keep both rows, and once the owner column goes
	 * every survivor is the network's. `AccessRulesFirewall` evaluates allow rules first
	 * and returns on the first match, so one blog's allow would suppress every other
	 * blog's block/challenge on that address — rate-limit auto-blocks and
	 * `source='ip_blacklist'` promotions included. A blog's allowlist becoming the
	 * network's is the one direction of this merge that removes protection, and the rows
	 * were writable by any `manage_options` holder before the reach split landed.
	 *
	 * The main site's rows stay, matching what {@see self::down()} restores the network's
	 * rules as. Conflict is not tested for: an allow is a CIDR as often as an address, so
	 * "does another blog block something inside it" is not a question the equality join
	 * below can ask, and a missed overlap is exactly the case this exists to stop.
	 *
	 * The `DELETE` is unconditional — the read before it only names the blogs for the log,
	 * and gating the statement on it would make the sweep depend on a `SELECT` succeeding.
	 * A warning line reports how many rows went and which blogs held them, so the network
	 * admin knows an allowlist shrank — but **never the addresses themselves**: these logs
	 * ship to the panel and `LogSanitizer` keeps `ip` off its whitelist on purpose. The row
	 * is deleted rather than soft-deleted for the same reason the de-duplication below
	 * deletes: `uq_access_rule` does not carry `deleted_at`, so a marked-deleted allow would
	 * hold the slot and answer the admin re-adding it with a duplicate error.
	 */
	private static function drop_foreign_allow_rules( string $table ): void {
		global $wpdb;

		$main_site_id = (int) Network::main_site_id();
		$owner        = '`' . BlogScope::COLUMN . '`';

		$blog_ids = $wpdb->get_col(
			$wpdb->prepare(
				// @phpstan-ignore argument.type (a shipped migration is never rewritten; the table name is Tables::name() of a suffix from self::OWNED_KEYS, resolved by up() and down().)
				"SELECT DISTINCT {$owner} FROM `{$table}` WHERE `action` = 'allow' AND {$owner} <> %d",
				$main_site_id
			)
		);

		$deleted = $wpdb->query(
			$wpdb->prepare(
				// @phpstan-ignore argument.type (a shipped migration is never rewritten; the table name is Tables::name() of a suffix from self::OWNED_KEYS, resolved by up() and down().)
				"DELETE FROM `{$table}` WHERE `action` = 'allow' AND {$owner} <> %d",
				$main_site_id
			)
		);

		if ( empty( $blog_ids ) ) {
			return;
		}

		Logger::log_warning(
			'Migration0010: dropped access rules with action=allow that belonged to a blog other than the main site. Merged into the network rule set they would have suppressed every other blog\'s block, challenge and rate-limit rules for the same address. Re-add the ones still wanted from the network WAF screen.',
			array(
				'deleted' => is_numeric( $deleted ) ? (int) $deleted : 0,
				'blog_id' => implode( ',', array_map( 'intval', $blog_ids ) ),
			)
		);
	}

	/**
	 * Keep one row per (action, type, value, expiry) group: an active row ahead of a
	 * tombstone, then the lowest-numbered blog.
	 *
	 * The old UNIQUE carried `blog_id`, so two blogs could each hold a rule on the same
	 * address; without it the narrower UNIQUE below refuses the second one, and a rejected
	 * `ADD UNIQUE` would leave the table with no uniqueness at all. `<=>` because
	 * `expires_at` is nullable and a plain `=` never matches two NULLs.
	 *
	 * `deleted_at` is outside the group key, so it has to be inside the ranking: by `blog_id`
	 * alone the survivor of "blog 1 deleted this rule, blog 3 still holds it" is blog 1's
	 * tombstone, leaving the address unpoliced network-wide with nothing logged.
	 *
	 * No key on the table can serve the join — the UNIQUE just dropped led with `blog_id` —
	 * so a temporary one goes on first: unindexed, this is a block-nested-loop self-join over
	 * a table that reaches 100k promoted `ip_blacklist` rows, run under the migration lock on
	 * an `init` request. Deletes are batched for the reason
	 * `AccessRulesRepository::delete_by_source()` batches: short row locks on the table every
	 * WAF request reads.
	 */
	private static function drop_cross_blog_duplicates( string $table ): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors();

		// Best-effort: a refused index costs speed, not correctness.
		$wpdb->query( "ALTER TABLE `{$table}` ADD INDEX `" . self::DEDUPE_INDEX . '` (`action`, `config_type`, `value`, `expires_at`)' );

		// Row comparison ranks active (0) before tombstoned (1), then blog, then id — a total
		// order, so exactly one row of each group survives.
		$doomed = $wpdb->prepare(
			// @phpstan-ignore argument.type (a shipped migration is never rewritten; the table name is Tables::name() of a suffix from self::OWNED_KEYS, resolved by up() and down().)
			"SELECT LOWER(HEX(`dup`.`id`)) FROM `{$table}` `dup`
			   JOIN `{$table}` `keep`
			     ON `keep`.`action` = `dup`.`action`
			    AND `keep`.`config_type` = `dup`.`config_type`
			    AND `keep`.`value` = `dup`.`value`
			    AND `keep`.`expires_at` <=> `dup`.`expires_at`
			    AND ( ( `keep`.`deleted_at` IS NOT NULL ), `keep`.`blog_id`, `keep`.`id` )
			      < ( ( `dup`.`deleted_at` IS NOT NULL ), `dup`.`blog_id`, `dup`.`id` )
			  LIMIT %d",
			self::DEDUPE_BATCH_SIZE
		);

		do {
			$ids   = $wpdb->get_col( $doomed );
			$batch = count( $ids );

			if ( 0 === $batch ) {
				break;
			}

			$deleted = $wpdb->query(
				$wpdb->prepare(
					// @phpstan-ignore argument.type (a shipped migration is never rewritten; the table name is Tables::name() of a suffix from self::OWNED_KEYS, resolved by up() and down().)
					"DELETE FROM `{$table}` WHERE `id` IN (" . implode( ', ', array_fill( 0, $batch, 'UNHEX(%s)' ) ) . ')',
					...$ids
				)
			);

			// Also the loop's stop condition on a failed batch: the same ids would come back.
			if ( ! is_int( $deleted ) || $deleted <= 0 ) {
				break;
			}
		} while ( self::DEDUPE_BATCH_SIZE === $batch );

		if ( Schema::index_exists( $table, self::DEDUPE_INDEX ) ) {
			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `" . self::DEDUPE_INDEX . '`' );
		}

		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Drop keys by name, proving each one went.
	 *
	 * The proof is what lets the caller move on to `DROP COLUMN`: a key that survived
	 * would shrink in place there, keeping a name that names a column no longer in it —
	 * and nothing afterwards would notice, because the rebuild below adds its own names.
	 *
	 * @param string[] $names
	 */
	private static function drop_keys( string $table, array $names ): void {
		global $wpdb;

		// Independent statements, each guarded: a key already gone must not abort the rest.
		foreach ( $names as $name ) {
			if ( ! Schema::index_exists( $table, $name ) ) {
				continue;
			}

			$wpdb->query( "ALTER TABLE `{$table}` DROP INDEX `{$name}`" );

			if ( Schema::index_exists( $table, $name ) ) {
				throw new \RuntimeException(
					esc_html( "Durabl: failed to drop key {$name} on {$table}: {$wpdb->last_error}" )
				);
			}
		}
	}

	/**
	 * Add keys, proving each one landed.
	 *
	 * @param array<string, string> $keys Key name => full definition.
	 */
	private static function add_keys( string $table, array $keys ): void {
		global $wpdb;

		foreach ( $keys as $name => $definition ) {
			if ( Schema::index_exists( $table, $name ) ) {
				continue;
			}

			$wpdb->query( "ALTER TABLE `{$table}` ADD {$definition}" );

			if ( ! Schema::index_exists( $table, $name ) ) {
				throw new \RuntimeException(
					esc_html( "Durabl: failed to add key {$name} on {$table}: {$wpdb->last_error}" )
				);
			}
		}
	}

	/**
	 * Drop the column and prove it is gone: an unverified `ALTER` returns quietly and lets
	 * {@see Migrator} stamp a version over a schema that never changed.
	 */
	private static function drop_owner_column( string $table ): void {
		global $wpdb;

		$wpdb->query( "ALTER TABLE `{$table}` DROP COLUMN `" . BlogScope::COLUMN . '`' );

		if ( self::has_owner_column( $table ) ) {
			throw new \RuntimeException(
				esc_html( "Durabl: failed to drop blog_id from {$table}: {$wpdb->last_error}" )
			);
		}
	}

	private static function has_owner_column( string $table ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var(
			$wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", BlogScope::COLUMN ) // @phpstan-ignore argument.type (a shipped migration is never rewritten; the table name is Tables::name() of a suffix from self::OWNED_KEYS, resolved by up() and down().)
		);
	}
}
