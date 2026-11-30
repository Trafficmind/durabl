<?php

namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

// The table name is a `%i` placeholder and the only value is a bound `%d`; what the
// sniff sees interpolated is the `blog_id` column name, which comes from BlogScope and
// never from a caller.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Deletes one blog's rows out of the shared schema.
 *
 * The plugin keeps **one** table set per network ({@see Tables}), so a deleted blog
 * leaves rows behind rather than tables: WordPress drops `$wpdb->tables( 'blog' )`,
 * which our `{$wpdb->base_prefix}durabl_*` tables are not part of. Rolling the
 * migration chain back in the deleted blog's context — the shape this used to take —
 * would drop **every** table of **every** blog, because the names resolve through
 * `base_prefix` and the schema version is a network option. Row deletion is therefore
 * not a refinement of that, it is the opposite operation.
 *
 * The sweep is driven by {@see Tables::blog_scoped()} and never by a literal list: a
 * table added to the inventory is swept from the day it exists, and a table moved
 * between scopes moves here with it.
 *
 * **Rows owned by the network are never touched.** `blog_id = 0` on a
 * {@see Tables::SCOPE_BLOG_AND_NETWORK} table is a finding on the shared filesystem or
 * a core/plugin/theme asset ({@see BlogScope::NETWORK}); it outlives any single blog,
 * so the sweep refuses a blog id that could name it. On a plain blog-scoped table the
 * same value is nobody's row instead, which is what {@see self::purge_unowned()} clears
 * — those two tables excluded.
 */
final class BlogDataPurger {

	/**
	 * Rows per `DELETE`. Bounded like every other bulk delete in the plugin
	 * ({@see \Durabl\Plugin\Repository\TrafficAggregatesRepository::delete_older_than()}):
	 * this runs inside the site-deletion request, and one unbounded statement over a
	 * busy blog's request log is a lock the rest of the network waits on.
	 */
	private const DELETE_CHUNK = 1000;

	/**
	 * Delete every row the blog owns, table by table.
	 *
	 * A table that fails is recorded and the sweep continues: the leftovers are inert
	 * rows of a blog that no longer exists, while an aborted sweep leaves that state on
	 * every remaining table too.
	 *
	 * @param  int $blog_id The blog being deleted.
	 * @return array{deleted: int, failed: array<string, string>} Rows removed, and
	 *         suffix => DB error for each table that could not be swept.
	 * @throws \InvalidArgumentException When the id does not name a blog.
	 */
	public static function purge( int $blog_id ): array {
		global $wpdb;

		if ( $blog_id <= BlogScope::NETWORK ) {
			throw new \InvalidArgumentException(
				esc_html( "Durabl: '{$blog_id}' does not name a blog; refusing to sweep network-owned rows." )
			);
		}

		// A blog can be deleted on an install whose schema never ran, and a driver error
		// printed from `wp_uninitialize_site` lands in the middle of the Network Admin
		// page doing the deleting. `last_error` is still set, so the failure is reported
		// through the return value instead of the response.
		$previous = $wpdb->suppress_errors( true );

		try {
			return self::purge_tables( Tables::blog_scoped(), $blog_id );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Remove rows stamped with owner `0` where that is nobody's row.
	 *
	 * A repair, not a routine sweep: a write that ran while WordPress had resolved no blog
	 * stamped `0`, and in a plain blog-scoped table such a row is read by no report, counted
	 * by no budget and removed by no blog's deletion — {@see self::purge()} refuses that id
	 * outright, because in `scan_issues` and `cdn_files` it names the network. A live network
	 * was found carrying 235 such aggregate rows. {@see BlogScope::assert_owner()} is what
	 * stops new ones; this is the one-time cleanup, driven once per installation from
	 * {@see \Durabl\Plugin\Lifecycle\Upgrader} behind its own marker — which is only
	 * stamped when nothing failed, since retiring a half-finished repair leaves the rest for
	 * good.
	 *
	 * @return array{deleted: int, failed: array<string, string>}
	 */
	public static function purge_unowned(): array {
		global $wpdb;

		$suffixes = array_values(
			array_filter(
				Tables::blog_scoped(),
				// `blog_id = 0` is a real row there: a finding on the shared filesystem, a
				// core/plugin/theme asset.
				static function ( string $suffix ): bool {
					return ! Tables::holds_network_rows( $suffix );
				}
			)
		);

		$previous = $wpdb->suppress_errors( true );

		try {
			return self::purge_tables( $suffixes, BlogScope::NETWORK );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Chunked delete over a set of tables, owner fixed.
	 *
	 * A table that fails is recorded and the sweep continues: the leftovers are inert rows,
	 * while an aborted sweep leaves that state on every remaining table too.
	 *
	 * @param  string[] $suffixes Table suffixes to sweep.
	 * @param  int      $blog_id  Owner whose rows go.
	 * @return array{deleted: int, failed: array<string, string>}
	 */
	private static function purge_tables( array $suffixes, int $blog_id ): array {
		$deleted = 0;
		$failed  = array();

		foreach ( $suffixes as $suffix ) {
			$result = self::purge_table( Tables::name( $suffix ), $blog_id );

			$deleted += $result['deleted'];

			if ( '' !== $result['error'] ) {
				$failed[ $suffix ] = $result['error'];
			}
		}

		return array(
			'deleted' => $deleted,
			'failed'  => $failed,
		);
	}

	/**
	 * One table's chunked delete.
	 *
	 * @return array{deleted: int, error: string}
	 */
	private static function purge_table( string $table, int $blog_id ): array {
		global $wpdb;

		$sql = Sql::prepare(
			'DELETE FROM %i WHERE ' . BlogScope::column() . ' = %d LIMIT %d',
			$table,
			$blog_id,
			self::DELETE_CHUNK
		);

		$deleted = 0;

		do {
			$result = $wpdb->query( $sql );

			if ( false === $result ) {
				return array(
					'deleted' => $deleted,
					// The driver message, for the log line only — this never reaches a response.
					'error'   => (string) $wpdb->last_error,
				);
			}

			$deleted += (int) $result;
		} while ( self::DELETE_CHUNK === (int) $result );

		return array(
			'deleted' => $deleted,
			'error'   => '',
		);
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
