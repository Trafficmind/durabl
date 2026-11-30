<?php

namespace Durabl\Plugin\Lifecycle;

use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * How far a lifecycle step reaches on a network: which blogs it has to visit,
 * whether the network is small enough to visit them at all, and whether the
 * plugin is network-active — the fact that decides who owns the network-scoped
 * cron jobs ({@see \Durabl\Plugin\Cron\CronRegistry}).
 *
 * The `is_multisite()` calls here are the same category as
 * {@see NetworkOptionsMigrator}'s: they decide *which blogs* a step visits, never
 * where a value lives — which is what the option-scope rule in `src/Access/CLAUDE.md` forbids
 * consumers from doing. Every multisite-only
 * function used below (`get_sites()`, `switch_to_blog()`, `wp_is_large_network()`)
 * ships in `wp-includes/ms-*.php` and does not exist on single-site, so the guard
 * is also what keeps a single-site request from fataling.
 *
 * **{@see self::each_blog()} does not walk a large network.** Past `wp_is_large_network()`
 * (10 000 blogs by default) it answers `null` and its caller falls back to the blog the
 * request runs on (WP-CLI activation; the blogs left out provision themselves on their
 * first request through {@see Upgrader::run()}). The walks bounded by a deadline
 * ({@see self::each_blog_after()}, {@see self::each_blog_until()}) take any size.
 */
final class NetworkSites {

	/**
	 * Blogs fetched per `get_sites()` page. The walk is paged rather than
	 * unbounded (`'number' => 0`) so a mid-sized network never materialises tens of
	 * thousands of ids at once. The pages are id-ordered offsets: a blog created
	 * meanwhile lands after the walk's position and is still reached, but a blog
	 * deleted below it between two pages shifts the next page by one, and the walk
	 * skips that page's first blog. `WP_Site_Query` has no id range to page by id
	 * instead. The skipped blog is not lost: an activation
	 * leaves it to {@see Upgrader::run()} on its first request, and a teardown leaves
	 * it inert rows, as for a walk out of time.
	 */
	public const BATCH_SIZE = 100;

	/**
	 * Reach: the blogs of the network the request runs on. The default, and what
	 * activation and deactivation need — `active_sitewide_plugins` lives in each
	 * network's own `sitemeta`, so activating for network A must not touch network B.
	 */
	public const NETWORK = 'network';

	/**
	 * Reach: every blog of every network on this WordPress installation.
	 *
	 * For uninstall alone, and it is not a preference: the plugin's files are shared
	 * by every network, so `uninstall.php` runs once for all of them, and the rest of
	 * that teardown is installation-wide by construction — one table set under
	 * `$wpdb->base_prefix` ({@see \Durabl\Plugin\Migration\Migrator::drop_all_tables()}),
	 * one `wp_usermeta`, one `wp-content/durabl` tree. A network-scoped walk
	 * there would drop another network's tables while leaving its blogs holding
	 * option rows and a cron array for code that no longer exists.
	 */
	public const INSTALL = 'install';

	/**
	 * Run `$callback` once per blog in reach, switched into that blog.
	 *
	 * On single-site the callback runs once against the only blog there is, so
	 * callers never branch on the installation type themselves.
	 *
	 * A callback that throws does not abort the walk: one blog with a broken schema
	 * must not leave the remaining blogs unprovisioned (or, on uninstall,
	 * un-swept). The failure is logged and the walk continues.
	 *
	 * @param callable(int): void $callback Receives the blog id it is switched to.
	 * @param string              $context  Lifecycle step, for the log lines.
	 * @param string              $reach    {@see self::NETWORK} (default) or {@see self::INSTALL}.
	 *                                      Stated by the caller rather than defaulted per step:
	 *                                      the two answers differ only on a multi-network install,
	 *                                      which is exactly where a silent default is wrong.
	 * @return int|null Blogs visited, or null when the network is too large to walk.
	 */
	public static function each_blog( callable $callback, string $context, string $reach = self::NETWORK ): ?int {
		if ( ! is_multisite() ) {
			$callback( get_current_blog_id() );

			return 1;
		}

		if ( self::too_large() ) {
			Logger::log_warning(
				'Durabl: large network — the per-blog pass was skipped.',
				array(
					'context' => $context,
					'blog_id' => get_current_blog_id(),
				)
			);

			return null;
		}

		$visited = 0;
		foreach ( self::blog_ids( $reach ) as $blog_id ) {
			if ( self::visit( $blog_id, $callback, $context ) ) {
				++$visited;
			}
		}

		return $visited;
	}

	/**
	 * Run `$callback` on the blogs in reach after `$after`, in id order, until
	 * `$deadline` passes. A walk that runs out of time answers where it stopped, so the
	 * next one resumes there ({@see ActivationSweep}). Unlike {@see self::each_blog()}
	 * it never refuses a large network: the caller decides that.
	 *
	 * @param callable(int): void $callback Receives the blog id it is switched to.
	 * @param float               $deadline `microtime( true )` after which no new blog is started.
	 * @param string              $reach    {@see self::NETWORK} (default) or {@see self::INSTALL}.
	 * @return int The last blog visited when time ran out, 0 when every blog was visited.
	 */
	public static function each_blog_after( int $after, float $deadline, callable $callback, string $context, string $reach = self::NETWORK ): int {
		foreach ( self::blog_ids( $reach ) as $blog_id ) {
			if ( $blog_id <= $after ) {
				continue;
			}

			self::visit( $blog_id, $callback, $context );

			if ( microtime( true ) >= $deadline ) {
				return $blog_id;
			}
		}

		return 0;
	}

	/**
	 * A teardown pass over every blog in reach, for deactivation and uninstall: after
	 * them the plugin's code no longer loads, so what does not fit is not continued
	 * later. It stops at `$deadline` (never under WP-CLI); the blogs after the one it
	 * answers keep what the pass would have removed — after a deactivation, inert cron
	 * events the next activation clears. The caller logs that, each in its own way.
	 *
	 * @param callable(int): void $callback Receives the blog id it is switched to.
	 * @param string              $reach    {@see self::NETWORK} (default) or {@see self::INSTALL}.
	 * @return int The last blog reached when time ran out, 0 when every blog was.
	 */
	public static function each_blog_until( float $deadline, callable $callback, string $context, string $reach = self::NETWORK ): int {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$deadline = INF;
		}

		return self::each_blog_after( 0, $deadline, $callback, $context, $reach );
	}

	/**
	 * The blog ids in reach, in id order, fetched a page at a time.
	 *
	 * @return \Generator<int, int>
	 */
	private static function blog_ids( string $reach ): \Generator {
		$offset = 0;

		do {
			$page = (array) get_sites(
				array(
					// Always stated, never left to the default: `WP_Site_Query` reads a
					// missing — or `0` — `network_id` as "every network", so the *unscoped*
					// query is the install-wide one. Spelling both cases out here is what
					// stops a network-scoped step from silently seeding options and booking
					// cron on blogs another network's admin owns (and from reusing the
					// request-scoped `NetworkOptions` prime, which is primed for one
					// network, across every switch below).
					'network_id' => self::INSTALL === $reach ? 0 : get_current_network_id(),
					'fields'     => 'ids',
					'number'     => self::BATCH_SIZE,
					'offset'     => $offset,
					'orderby'    => 'id',
					'order'      => 'ASC',
				)
			);

			$size = count( $page );

			foreach ( $page as $id ) {
				yield (int) $id;
			}

			$offset += self::BATCH_SIZE;
		} while ( self::BATCH_SIZE === $size );
	}

	/**
	 * Run `$callback` switched into one blog. A throw is logged, not passed on.
	 *
	 * @param callable(int): void $callback
	 * @return bool Whether the callback completed.
	 */
	private static function visit( int $blog_id, callable $callback, string $context ): bool {
		switch_to_blog( $blog_id );
		try {
			$callback( $blog_id );

			return true;
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Durabl: a per-blog lifecycle pass failed.',
				array(
					'context' => $context,
					'blog_id' => $blog_id,
					'message' => $e->getMessage(),
				)
			);

			return false;
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Whether this network is past the size where WordPress itself stops doing
	 * per-blog work. `wp_is_large_network()` is filterable
	 * (`wp_is_large_network`), so a host can move the threshold; the
	 * `function_exists()` guard covers single-site, where the function is not
	 * loaded at all.
	 *
	 * Counted per network even for an {@see self::INSTALL} walk — core offers no
	 * installation-wide count, and the refusal is a budget for one request either way.
	 * The gap it leaves (several networks each under the threshold, over it together)
	 * costs an uninstall the same partial sweep a single large network already gets.
	 */
	public static function too_large(): bool {
		return function_exists( 'wp_is_large_network' ) && wp_is_large_network();
	}

	/**
	 * Whether the plugin is activated for the whole network — i.e. active on every
	 * blog, including ones created later.
	 *
	 * Deliberately not `is_plugin_active_for_network()`: that lives in
	 * `wp-admin/includes/plugin.php`, which is not loaded on front-end or cron
	 * requests, and this predicate is read from the cron strategy on ordinary
	 * requests. The body below is core's own implementation, and
	 * `active_sitewide_plugins` is one of the keys `wp_load_core_site_options()`
	 * primes, so on multisite it is a cache hit.
	 *
	 * **It answers `false` while the activation hook is running.**
	 * `activate_plugin()` fires `activate_{$plugin}` *before* it records the plugin
	 * in `active_sitewide_plugins`, so activation-time callers must not consult
	 * this — they already know, and pass the fact down explicitly (see
	 * {@see \Durabl\Plugin\Cron\CronRegistry::schedule_all()}).
	 */
	public static function plugin_network_active(): bool {
		// DURABL_PLUGIN_BASENAME is defined in the bootstrapped plugin file, which the
		// uninstall entry point never loads.
		if ( ! is_multisite() || ! defined( 'DURABL_PLUGIN_BASENAME' ) ) {
			return false;
		}

		$active = get_site_option( 'active_sitewide_plugins', array() );

		return is_array( $active ) && isset( $active[ DURABL_PLUGIN_BASENAME ] );
	}
}
