<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * One key on `request_logs.user_id`, for the two statements core's Export / Erase
 * Personal Data tools drive ({@see \Durabl\Plugin\Admin\PersonalDataRequests}).
 *
 * Without it both are full scans of a table budgeted to a million rows, and the
 * eraser's is a `DELETE`: core loops it one AJAX round trip per 250 rows, so an
 * administrator answering a GDPR request puts hundreds of whole-table scans — each
 * holding next-key locks — in front of every visitor's log insert.
 *
 * **This is not the dimension-leading index Migration0003 forbids.** That rule is
 * about the analytics columns, which are only ever *grouped* by inside a
 * `created_at` range and so can be served by the range keys. `user_id` has no range
 * to ride: a privacy request arrives as one account and nothing else, so an equality
 * on this column is the whole predicate.
 *
 * The insert cost it adds is one secondary index that does **not** scatter. Almost
 * every row is a signed-out visitor, so `user_id` is `NULL` and the entries share one
 * key value; within equal values InnoDB orders by the appended primary key, which is
 * the monotonic `id`, so inserts append at the right edge of that group exactly as the
 * `created_at` keys do. A signed-in account's rows append at the right edge of its own.
 *
 * `(user_id, id)` is declared rather than `(user_id)` alone so the ordering the export
 * reads with (`ORDER BY id ASC`, and the keyset cursor's `id > ?`) is stated in the
 * schema instead of inferred. InnoDB appends only the primary-key columns an index does
 * not already name, so the two are the same bytes on disk.
 */
class Migration0012RequestLogsUserIndex implements MigrationInterface {

	/** The key's name and columns; `down()` drops it by the same name. */
	private const INDEX_NAME    = 'idx_user_id';
	private const INDEX_COLUMNS = '(`user_id`, `id`)';

	public static function up(): void {
		Schema::add_index( Tables::name( Tables::REQUEST_LOGS ), self::INDEX_NAME, self::INDEX_COLUMNS );
	}

	public static function down(): void {
		global $wpdb;

		$table = Tables::name( Tables::REQUEST_LOGS );

		// Checked first: `DROP INDEX IF EXISTS` is MariaDB-only.
		if ( Schema::index_exists( $table, self::INDEX_NAME ) ) {
			$wpdb->query( 'ALTER TABLE `' . $table . '` DROP INDEX `' . self::INDEX_NAME . '`' );
		}
	}
}
