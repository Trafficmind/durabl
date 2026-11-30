<?php

namespace Durabl\Plugin\Repository\Query;

defined( 'ABSPATH' ) || exit;

// A direct, uncached write is the point: an atomic insert-if-absent has no core API, and
// nothing reads these rows through the options cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Insert-if-absent of a transient's two `wp_options` rows, for a single-use marker that
 * concurrent requests must claim exactly once without a lock — the passkey ceremony's
 * spent token (`LoginSecurity\PasskeyTokens::spend()`).
 */
class TransientMarker {

	/**
	 * Inserts `_transient_timeout_{$key}` (`$expires`) and `_transient_{$key}` (`'1'`) in one
	 * `INSERT IGNORE`, so the UNIQUE `option_name` decides the winner. True only when both
	 * rows were inserted.
	 *
	 * Not `set_transient()` or `add_option()`: both end in core's
	 * `INSERT … ON DUPLICATE KEY UPDATE`, which reports success for a row that already
	 * existed whenever the written value differs — two concurrent callers would both be
	 * told they won. One statement is atomic in InnoDB, so the winner inserts both rows
	 * and every other caller inserts neither; anything short of two rows (a failed query,
	 * a stray row under one of the names) is refused, which is the safe answer. The
	 * timeout row is what lets core's daily `delete_expired_transients()` remove the pair.
	 * `autoload` is `no`, which every core version since 6.3 reads as not autoloaded.
	 */
	public static function insert_once( string $key, int $expires ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$inserted = $wpdb->query(
			Sql::prepare(
				"INSERT IGNORE INTO %i (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no'), (%s, %s, 'no')",
				$wpdb->options,
				'_transient_timeout_' . $key,
				(string) $expires,
				'_transient_' . $key,
				'1'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return 2 === $inserted;
	}
}
// phpcs:enable
