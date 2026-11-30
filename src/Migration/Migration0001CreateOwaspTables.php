<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * OWASP rule metadata: groups and rules, seeded once from `data/`.
 *
 * Network-scoped, no `blog_id`: these rows describe the engine, not a blog's traffic.
 * The regexes, targets and transforms are **not** here — they live in
 * `Waf/OWASP/owasp-rules-config.php`; this table carries group, paranoia level,
 * severity and the per-rule enabled override.
 *
 * Group 950 (WordPress Attack) is deliberately absent from the seed data — see
 * `Waf/OWASP/CLAUDE.md`. Changing a seeded row on an installed site needs a new migration
 * with `INSERT … ON DUPLICATE KEY UPDATE`; the seeds here run only on an empty table.
 */
class Migration0001CreateOwaspTables implements MigrationInterface {

	public static function up(): void {
		$c      = Schema::charset();
		$groups = Tables::name( Tables::OWASP_RULE_GROUPS );
		$rules  = Tables::name( Tables::OWASP_RULES );

		Schema::create(
			"CREATE TABLE `{$groups}` (
			  `id` int unsigned NOT NULL,
			  `description` varchar(100) NOT NULL DEFAULT '',
			  PRIMARY KEY  (`id`)
			) ENGINE=InnoDB $c;"
		);

		Schema::create(
			"CREATE TABLE `{$rules}` (
			  `id` int unsigned NOT NULL,
			  `owasp_group_id` int unsigned NOT NULL,
			  `paranoia_level` tinyint unsigned NOT NULL DEFAULT 1,
			  `severity` varchar(20) NOT NULL DEFAULT '',
			  `enabled_override` tinyint unsigned DEFAULT NULL,
			  `description` text NOT NULL,
			  PRIMARY KEY  (`id`),
			  KEY `idx_group` (`owasp_group_id`),
			  KEY `idx_paranoia` (`paranoia_level`)
			) ENGINE=InnoDB $c;"
		);

		Schema::assert_created( $groups, $rules );

		self::seed(
			$groups,
			'owasp-groups.php',
			array(
				'id'          => '%d',
				'description' => '%s',
			)
		);
		self::seed(
			$rules,
			'owasp-rules.php',
			array(
				'id'             => '%d',
				'owasp_group_id' => '%d',
				'paranoia_level' => '%d',
				'severity'       => '%s',
				'description'    => '%s',
			)
		);
	}

	public static function down(): void {
		Schema::drop(
			Tables::name( Tables::OWASP_RULES ),
			Tables::name( Tables::OWASP_RULE_GROUPS )
		);
	}

	/**
	 * Load one seed file into an empty table, in a transaction so a partial seed is
	 * never left behind for the next run to top up.
	 *
	 * @param array<string, string> $format_map Column => wpdb format, filtered per row
	 *                                          so a seed file may omit optional columns.
	 */
	private static function seed( string $table, string $file, array $format_map ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ) > 0 ) {
			return;
		}

		$rows = require __DIR__ . '/data/' . $file;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'START TRANSACTION' );

		foreach ( $rows as $row ) {
			$formats = array_values( array_intersect_key( $format_map, $row ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( false === $wpdb->insert( $table, $row, $formats ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( 'ROLLBACK' );

				throw new \RuntimeException(
					esc_html( "Durabl: failed to seed {$table} row {$row['id']}: {$wpdb->last_error}" )
				);
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( 'COMMIT' );
	}
}
