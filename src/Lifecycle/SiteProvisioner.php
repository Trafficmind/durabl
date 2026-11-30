<?php

namespace Durabl\Plugin\Lifecycle;

use Durabl\Plugin\Access\EdgeCoverage;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Migration\Migrator;
use Durabl\Plugin\Repository\Query\BlogDataPurger;
use Durabl\Plugin\Scanner\AdminUserMonitor;
use Durabl\Plugin\Settings\Defaults;
use Durabl\Plugin\Tools\Analytics\Rollup\RollupWatermarks;

defined( 'ABSPATH' ) || exit;

/**
 * Everything the plugin has to own **per blog**: bringing the shared schema up to
 * date ({@see \Durabl\Plugin\Model\Tables} — one table set per network, not per
 * blog), the seeded per-blog defaults, the stored plugin version and the blog's own
 * cron events.
 *
 * Extracted from {@see Activator} because on a network the same work has four
 * entry points, and they must not drift:
 *
 *  - a network-wide activation, once per existing blog ({@see Activator});
 *  - a blog created later, from `wp_initialize_site`
 *    ({@see self::provision_site()});
 *  - the first request of a blog activation never reached — a network too large to
 *    walk, or an activation that died partway ({@see Upgrader::run()});
 *  - a single-site activation, which is the same call with one blog.
 *
 * Everything here is idempotent: the seeds are `add_option()` calls, the schema
 * step is {@see Migrator::maybe_upgrade_db()}, and the cron installers guard with
 * `wp_next_scheduled()`.
 *
 * Network-scoped state is **not** this class's concern — the identity, the
 * entitlements and the proxy topology are one per network
 * ({@see \Durabl\Plugin\Access\NetworkOptions}), so they are seeded once by
 * {@see Activator} and copied up by {@see NetworkOptionsMigrator}.
 */
class SiteProvisioner {

	/** @var CronRegistry */
	private $cron;

	public function __construct(
		CronRegistry $cron
	) {
		$this->cron = $cron;
	}

	/**
	 * Activate the plugin on the blog the request is currently switched to.
	 *
	 * The prefix sweep is what separates this from {@see self::provision()}: normal
	 * teardown can miss the runtime-booked scan/CDN hooks (they carry a run id or a
	 * uniqueness token), and a surviving watchdog would resume that run right after
	 * reactivation. It runs *before* the booking below, never after, or it would
	 * clear the events just booked.
	 *
	 * @param bool|null $network_active Whether the plugin is active for the whole
	 *                                  network. Pass it explicitly from the
	 *                                  activation hook, where WordPress has not
	 *                                  recorded it yet
	 *                                  ({@see NetworkSites::plugin_network_active()});
	 *                                  null lets the cron strategy detect it.
	 * @param bool      $activation Trusted plugin activation, not new-blog provisioning.
	 * @return bool Whether the schema is now up to date.
	 */
	public function activate( ?bool $network_active = null, bool $activation = false ): bool {
		CronRegistry::unschedule_by_prefix();

		return $this->provision( $network_active, $activation );
	}

	/**
	 * Bring the current blog up to date: schema, seeded defaults, version stamp and
	 * its own cron events.
	 *
	 * Seeding and the version stamp happen only once the schema is in place — a
	 * failed migration must not leave the blog half-configured, and an unstamped
	 * version is exactly what makes {@see Upgrader::run()} try again on the next
	 * request. The cron booking is deliberately outside that gate: a blog whose
	 * migration failed still needs its heartbeat, which carries the hourly
	 * entitlement refresh.
	 *
	 * @param bool|null $network_active See {@see self::activate()}.
	 * @param bool      $activation See {@see self::activate()}.
	 * @return bool Whether the schema is now up to date.
	 */
	public function provision( ?bool $network_active = null, bool $activation = false ): bool {
		$migrated = Migrator::maybe_upgrade_db( $activation );

		if ( $migrated ) {
			$this->seed_default_options();
			// This blog's echo of the build stamp, never the network's half
			// ({@see Upgrader::OPTION_VERSION}, stamped once by {@see Activator}):
			// booking cron and seeding option rows is work no blog can do for another.
			// Autoloaded — {@see Upgrader::run()} reads it on every request.
			update_option( Upgrader::OPTION_VERSION_BLOG, DURABL_PLUGIN_VERSION, true );
		}
		// Migrator records actual failures; lock contention is only a deferred retry.

		$this->cron->schedule_all( $network_active );

		return $migrated;
	}

	/**
	 * Provision a blog that has just joined the network (`wp_initialize_site`).
	 *
	 * Only for a network-active plugin: a plugin activated per site is not active on
	 * a blog nobody activated it on, so provisioning it there would create ~20 tables
	 * and a full cron schedule for a blog that never runs a line of this code.
	 *
	 * Switches deliberately, even though core fires the hook already switched into
	 * the new blog: `switch_to_blog()` stacks, and the guarantee this method needs —
	 * that it writes the *new* blog's options and cron — must not depend on a core
	 * implementation detail.
	 *
	 * @param mixed $site `WP_Site` (as core passes it) or a blog id.
	 */
	public function provision_site( $site ): void {
		$blog_id = self::blog_id( $site );

		if ( 0 === $blog_id || ! NetworkSites::plugin_network_active() ) {
			return;
		}

		switch_to_blog( $blog_id );
		try {
			$this->activate( true );
		} catch ( \Throwable $e ) {
			// Site creation must not fail because of the plugin: the blog exists either
			// way, and the first request on it retries through Upgrader::run().
			Logger::log_error(
				'Durabl: could not provision a new blog.',
				array(
					'blog_id' => $blog_id,
					'message' => $e->getMessage(),
				)
			);
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Sweep a deleted blog's rows out of the shared schema (`wp_uninitialize_site`).
	 *
	 * **It must never drop a table.** The plugin keeps one table set per network and
	 * the names resolve through `$wpdb->base_prefix`, so {@see Migrator::drop_all_tables()}
	 * — or the rollback that preceded it — inside the deleted blog's context would drop
	 * every table for every blog on the network: deleting one subsite would destroy the
	 * whole installation's data, silently and without an error to log. What a deleted
	 * blog leaves behind is rows, and rows are what goes
	 * ({@see BlogDataPurger}); rows owned by the network (`blog_id = 0`) stay, because
	 * they describe the shared filesystem rather than any blog.
	 *
	 * **Everything else the blog owned, core removes for us.** Its options, its
	 * transients and its `cron` array all live in `wp_{n}_options`, which core's own
	 * handler drops together with the rest of `$wpdb->tables( 'blog' )`. That handler
	 * is hooked at 10, which is why this one runs at **5** — the sweep needs the blog's
	 * context and its rows still readable.
	 *
	 * `$release_remote` is the seam for an upstream resource that belongs to *one blog*
	 * and becomes unreachable once its options row is gone. **One thing passes one: the
	 * blog's own hostname** — the network's zone holds a proxied record for a name that
	 * is about to stop answering, and nothing else retires it (the panel's own registry
	 * prune deletes its rows and leaves DNS alone). It is handed over by
	 * {@see \Durabl\Plugin\Plugin::host_release_for()}, which resolves the service
	 * *inside* the closure and answers `null` for every case where there is nothing to
	 * release — so this class is still resolved on the `init` path of every request
	 * without a panel service graph being built behind it.
	 *
	 * The **CDN storage is the deliberate counter-example**, and the pair is what the
	 * parameter's contract is: a hostname belongs to one blog, a storage does not. There
	 * is one storage per installation behind a network option, so releasing it on a
	 * subsite deletion would take the whole network's CDN with it. The other half of the
	 * difference is reversibility — an unbind switches a proxy flag and the zone keeps
	 * the record, while deleting a storage is final.
	 *
	 * Whichever it is, it runs *switched into the deleted blog* and **cannot cancel the
	 * sweep**: an upstream call that fails leaves a stale record for an operator to
	 * drop, while rows left in the shared tables are invisible to every blog-scoped
	 * read and findable only by hand.
	 *
	 * **It only runs when the plugin is loaded for the deleting request, which in
	 * practice means network-active.** There is no check here — rows the blog wrote
	 * must go whatever activated it — but `wp_delete_site()` is driven from Network
	 * Admin, which runs in the main site's context and loads only the network-active
	 * plugins plus the *main site's* `active_plugins`. A plugin activated on the
	 * deleted subsite alone is therefore never on the hook, and its rows stay in the
	 * shared tables: inert, invisible to every blog-scoped read, but still counted by
	 * the one deliberately network-wide read
	 * ({@see \Durabl\Plugin\Repository\Query\TrafficAggregateQueries::totals_by_blog()}),
	 * which is why that method's contract is to intersect with `get_sites()` rather
	 * than treat its rows as a site list. Reconciling those orphans is a separate
	 * change; do not read this hook as the guarantee.
	 *
	 * The `is_multisite()` guard is not defensive noise: the hook only exists on a
	 * network, and `switch_to_blog()` is not even defined outside one.
	 *
	 * @param mixed                      $site           `WP_Site` (as core passes it) or a blog id.
	 * @param (callable(int): void)|null $release_remote Best-effort release of the blog's upstream
	 *                                                   resources, run switched into that blog;
	 *                                                   receives the blog id.
	 */
	public function deprovision_site( $site, ?callable $release_remote = null ): void {
		$blog_id = self::blog_id( $site );

		if ( 0 === $blog_id || ! is_multisite() ) {
			return;
		}

		switch_to_blog( $blog_id );
		try {
			// Ordered, not merely grouped: an upstream release reads the blog's own
			// options, and the local sweep must run even when that call fails.
			self::release_remote_resources( $blog_id, $release_remote );
			self::purge_blog_rows( $blog_id );
			self::forget_edge_verdict( $blog_id );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Take the deleted blog out of the network's edge index. Best-effort like the row
	 * sweep beside it: {@see EdgeCoverage::summary()} intersects the index with the
	 * blogs that still exist, so a survivor is never counted, only carried.
	 */
	private static function forget_edge_verdict( int $blog_id ): void {
		try {
			EdgeCoverage::forget( $blog_id );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Durabl: could not drop a deleted blog from the edge index.',
				array(
					'blog_id' => $blog_id,
					'message' => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Delete the blog's rows from every blog-scoped table.
	 *
	 * The failure is swallowed on purpose, and — unlike the schema rollback this
	 * replaced — the reason now holds: what survives a failed sweep is orphaned rows of
	 * one blog, which are inert and removable by hand, while a site deletion aborted
	 * halfway is not recoverable at all. A partial sweep is logged with the tables it
	 * could not reach, so the leftovers are never silent.
	 */
	private static function purge_blog_rows( int $blog_id ): void {
		try {
			$result = BlogDataPurger::purge( $blog_id );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Durabl: could not sweep a deleted blog\'s rows.',
				array(
					'blog_id' => $blog_id,
					'message' => $e->getMessage(),
				)
			);

			return;
		}

		if ( array() !== $result['failed'] ) {
			Logger::log_error(
				'Durabl: a deleted blog\'s rows were left behind on some tables.',
				array(
					'blog_id' => $blog_id,
					'deleted' => $result['deleted'],
					'tables'  => array_keys( $result['failed'] ),
				)
			);

			return;
		}

		// Last, and only now: while any row remains the blog is still an owner as far as
		// the log's trim and the rollup sweep are concerned, and both read this map.
		RollupWatermarks::forget( $blog_id );

		Logger::log_info(
			'Durabl: swept a deleted blog\'s rows.',
			array(
				'blog_id' => $blog_id,
				'deleted' => $result['deleted'],
			)
		);
	}

	/**
	 * Best-effort, and never a reason to leave the local rows in place.
	 *
	 * @param (callable(int): void)|null $release_remote Receives the deleted blog's id.
	 */
	private static function release_remote_resources( int $blog_id, ?callable $release_remote ): void {
		if ( null === $release_remote ) {
			return;
		}

		try {
			$release_remote( $blog_id );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Durabl: could not release a deleted blog\'s upstream resources.',
				array(
					'blog_id' => $blog_id,
					'message' => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * Blog id out of whatever the hook handed us. `WP_Site` carries `blog_id`; a
	 * plain id is accepted so the two methods above can be driven directly.
	 *
	 * Public because the same hook payload has other consumers: the auto-bind on
	 * {@see \Durabl\Plugin\Plugin::handle_site_initialized()} and the host
	 * lifecycle on {@see \Durabl\Plugin\Plugin::handle_site_updated()} ask
	 * core's argument the same question, and three normalisations of one shape is two
	 * too many.
	 *
	 * @param mixed $site
	 */
	public static function blog_id( $site ): int {
		if ( is_object( $site ) ) {
			return isset( $site->blog_id ) ? (int) $site->blog_id : 0;
		}

		return is_numeric( $site ) ? (int) $site : 0;
	}

	/**
	 * Seed the per-blog defaults. Every call is `add_option()`-shaped, so a blog that
	 * has configured any of these keeps its values.
	 */
	private function seed_default_options(): void {
		Defaults::seed();

		// Anchor admin-activity monitoring at install time so dormant-admin
		// detection never claims inactivity from before the plugin existed.
		// Network-scoped, like the baseline it anchors, so a per-blog activation
		// pass over a network stamps one anchor rather than the last blog's clock.
		NetworkOptions::claim( AdminUserMonitor::OPTION_MONITOR_SINCE, time(), false );

		// Claim the one-shot rotation marker: a secret minted here never travelled
		// as a header value, so the first upgrade must not retire a live key.
		// Network-scoped, like the secret — see Upgrader::OPTION_LOOPBACK_ROTATED —
		// which is also why a per-blog pass over a network claims it at most once.
		NetworkOptions::claim( Upgrader::OPTION_LOOPBACK_ROTATED, 1, false );
	}
}
