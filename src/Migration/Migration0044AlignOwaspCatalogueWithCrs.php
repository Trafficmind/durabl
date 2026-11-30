<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Aligns the OWASP rule catalogue with CRS 4.25.0, the release the plugin's rule data is
 * generated from, the edge runs and the panel's catalogue lists (`data/owasp-rules-crs-4.25.0.php`,
 * a frozen copy of `resources/owasp-crs/meta.php` at that release — never regenerated, so this
 * migration does the same on every install whatever release ships later).
 *
 * The Migration0001 seed was derived from CRS 4.0: it lacked 64 rules, held three ids no
 * CRS release has (932100, 932110, 934200) and a dozen paranoia levels and
 * severities that differ, so the WAF Rules screen listed a rule set neither engine ran.
 *
 * Every catalogue rule is upserted with its CRS group, paranoia level, severity and message,
 * **keeping `enabled_override`**, the administrator's switch; rows for ids outside the
 * catalogue are deleted, overrides with them, since no engine runs them. The cached active
 * rule sets are dropped so the next request reads the new catalogue.
 */
class Migration0044AlignOwaspCatalogueWithCrs implements MigrationInterface {

	public static function up(): void {
		global $wpdb;

		$table   = Tables::name( Tables::OWASP_RULES );
		$catalog = require __DIR__ . '/data/owasp-rules-crs-4.25.0.php';

		$values = array();
		$ids    = array();
		foreach ( $catalog as $id => $rule ) {
			list( $group, $paranoia, $severity, $message ) = $rule;

			$values[] = $wpdb->prepare( '(%d, %d, %d, %s, %s)', $id, $group, $paranoia, $severity, $message );
			$ids[]    = (int) $id;
		}

		if ( array() === $ids ) {
			throw new \RuntimeException( 'Durabl: the OWASP rule catalogue is empty.' );
		}

		$upsert = "INSERT INTO `{$table}` (`id`, `owasp_group_id`, `paranoia_level`, `severity`, `description`) VALUES "
			. implode( ', ', $values )
			. ' ON DUPLICATE KEY UPDATE `owasp_group_id` = VALUES(`owasp_group_id`), `paranoia_level` = VALUES(`paranoia_level`),'
			. ' `severity` = VALUES(`severity`), `description` = VALUES(`description`)';

		if ( false === $wpdb->query( $upsert ) ) {
			throw new \RuntimeException( 'Durabl: failed to align the OWASP rule catalogue.' );
		}

		if ( false === $wpdb->query( "DELETE FROM `{$table}` WHERE `id` NOT IN (" . implode( ', ', $ids ) . ')' ) ) {
			throw new \RuntimeException( 'Durabl: failed to remove OWASP rules outside the catalogue.' );
		}

		for ( $level = 1; $level <= 4; $level++ ) {
			wp_cache_delete( 'active_rules_pl' . $level, DURABL_PREFIX . 'waf' );
		}
	}

	/**
	 * Nothing to undo: the CRS 4.0 metadata it replaced is not kept, and a later migration,
	 * not a rollback, moves the catalogue to the next CRS release.
	 */
	public static function down(): void {
	}
}
