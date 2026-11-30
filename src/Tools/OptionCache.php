<?php

namespace Durabl\Plugin\Tools;

use Durabl\Plugin\Compat\Cache;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

/**
 * Batch-loads wp_options rows into the object cache, so a set of options stored
 * with autoload off costs one query instead of one per name. Call sites keep
 * using get_option().
 *
 * Not for options whose freshness comes from busting the cache (a value another
 * request writes and this one must observe): priming resolves the name, which is
 * what the bust is trying to undo.
 *
 * Persistent-object-cache caveat, shared with core's own priming: `notoptions` is
 * a single shared array, read-modify-written without a lock. If another process
 * creates one of these options between our read and our write, our write can
 * re-mark it absent, and `get_option()` — which consults `notoptions` first —
 * then serves the default until the next write to that name clears the entry.
 * The array covers every name, not only the primed ones, so such a write can also
 * restore an entry another process cleared. An `add_option()` mutex rests on that
 * pre-check alone (`ON DUPLICATE KEY UPDATE` succeeds on an existing row), so prime
 * after taking the lock, never before — {@see
 * \Durabl\Plugin\Service\ScanRunService::process_step()}.
 */
final class OptionCache {

	/**
	 * Loads the given option names into the cache get_option() reads.
	 *
	 * @param string[] $names Full option names, prefix included.
	 */
	public static function prime( array $names ): void {
		$names = array_values(
			array_unique(
				array_filter(
					$names,
					static function ( $name ): bool {
						return is_string( $name ) && '' !== $name;
					}
				)
			)
		);
		if ( empty( $names ) ) {
			return;
		}

		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( $names );
			return;
		}

		self::prime_with_query( $names );
	}

	/**
	 * WordPress 6.3 fallback for wp_prime_option_caches(): one SELECT for every
	 * name get_option() would still have to fetch, plus a `notoptions` entry per
	 * name with no row so absent options stop costing a query each.
	 *
	 * @param string[] $names
	 */
	private static function prime_with_query( array $names ): void {
		global $wpdb;

		$alloptions = wp_load_alloptions();
		$cached     = Cache::get_multiple( $names, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		$notoptions = is_array( $notoptions ) ? $notoptions : array();

		$missing = array();
		foreach ( $names as $name ) {
			if ( isset( $alloptions[ $name ] ) || isset( $notoptions[ $name ] ) ) {
				continue;
			}
			if ( ! isset( $cached[ $name ] ) || false === $cached[ $name ] ) {
				$missing[] = $name;
			}
		}

		if ( empty( $missing ) ) {
			return;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $missing ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- this query is the cache priming itself; prepared by Sql::prepare(): the table name is bound with %i, the interpolated part is a generated %s list and every value is bound.
		$rows = $wpdb->get_results( Sql::prepare( "SELECT `option_name`, `option_value` FROM %i WHERE `option_name` IN ( {$placeholders} )", array_merge( array( $wpdb->options ), $missing ) ) );

		// null means the query failed; treating it as "no rows exist" would mark
		// every name absent and serve defaults for the rest of the request.
		if ( ! is_array( $rows ) ) {
			return;
		}

		$found = array();
		foreach ( $rows as $row ) {
			// Cache the raw stored string: get_option() unserializes on read.
			$found[ (string) $row->option_name ] = $row->option_value;
		}

		if ( ! empty( $found ) ) {
			Cache::set_multiple( $found, 'options' );
		}

		$absent = array_diff( $missing, array_keys( $found ) );
		if ( empty( $absent ) ) {
			return;
		}

		// Re-read so names another process recorded while the query ran are not
		// dropped by this write. This does not make the write atomic — see the
		// class docblock.
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		$notoptions = is_array( $notoptions ) ? $notoptions : array();
		foreach ( $absent as $name ) {
			$notoptions[ $name ] = true;
		}
		wp_cache_set( 'notoptions', $notoptions, 'options' );
	}
}
