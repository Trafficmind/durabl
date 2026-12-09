<?php

namespace Durabl\Plugin\Lifecycle;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Installer\CrawlerIpDatabaseInstaller;
use Durabl\Plugin\Service\PublicSuffixListUpdater;
use Durabl\Plugin\Service\RobotsSnapshotService;

defined( 'ABSPATH' ) || exit;

/**
 * The administrator's acceptance of the first-run setup screen ("Agree & Install Durabl",
 * {@see \Durabl\Plugin\Admin\FirstRunSetup::accept_all()}), as the background downloads read it.
 *
 * **The model.** Activation starts one download before that acceptance: the trusted-proxy
 * presets, booked at activation and repeated daily
 * ({@see \Durabl\Plugin\Service\DetectProxyService::schedule_presets_refresh_now()}). It cannot
 * wait, because the firewall and the login limiter run from activation, and without the presets
 * a site behind a CDN (content delivery network) or the Trafficmind edge resolves every visitor
 * to the CDN's address ({@see \Durabl\Plugin\Tools\Ip\IpResolver::is_shared_peer()}). Three jobs
 * wait for the acceptance instead, and their bodies check it, so a booking from any path — the
 * activation, a new blog's provisioning, the per-request repair of a lost event — sends nothing
 * before it:
 *
 *  - the Public Suffix List download ({@see PublicSuffixListUpdater}), whose activation booking
 *    is also withheld;
 *  - the crawler IP ranges download ({@see CrawlerIpDatabaseInstaller});
 *  - the check of the site's own robots.txt ({@see RobotsSnapshotService}).
 *
 * The other automatic paths that would send a request before the acceptance check it too, and
 * simply skip their work until then; none of them is started early by the acceptance:
 *
 *  - the scheduled scan ({@see \Durabl\Plugin\Plugin::handle_scheduled_scan()}), which downloads
 *    the malware signatures and the official checksums: the slot is skipped and the next slot
 *    after the acceptance runs, or an administrator starts a scan;
 *  - the loopback dispatch of background steps ({@see \Durabl\Plugin\Tools\LoopbackDetector::dispatch_ajax()}),
 *    which answers `false`, so the steps travel as WP-Cron events;
 *  - core's weekly Site Health check of the two Durabl tests that make loopback requests
 *    ({@see \Durabl\Plugin\Admin\FirewallCoverageHealthCheck}, {@see \Durabl\Plugin\Admin\PrivateStorageHealthCheck}),
 *    which skips them because both set `skip_cron` (the only key core's check skips a test
 *    for: without `async_direct_test` it would post to admin-ajax instead); the Site Health
 *    screen ignores the key and still runs them when an administrator opens it;
 *  - the focus map download for an email ({@see \Durabl\Plugin\Notifications\Graphics\FocusMapFiles}),
 *    which uses the world map instead.
 *
 * Every other automatic request already waits for a consent the setup screen grants (all of
 * them are off before it), a panel connection, or a feature that is off by default. Core's own
 * WP-Cron spawn request is WordPress behaviour and is not gated.
 *
 * **The flag is the setup marker** ({@see Activator::OPTION_SETUP_REQUIRED}), network-scoped, so
 * one acceptance covers every blog of a network. A fresh activation arms it, also when its
 * provisioning failed (the schema did not come up): otherwise that install would read as accepted
 * and the jobs above would run without the setup screen. The screen and its acceptance need
 * network options only, so they work before the schema is up, and the retry of the provisioning
 * ({@see Upgrader::run()}) neither arms nor clears it. "Cancel installation" keeps it while it
 * deactivates the plugin, and only a successful acceptance deletes it. An installation that
 * never had it (accepted before, or an existing installation upgraded) reads as accepted
 * and behaves as before. Reset Durabl settings does not touch it.
 *
 * Read on cron and admin paths only: never add a call to the front-end request path, where an
 * absent option costs a query on every request.
 */
final class SetupConsent {

	/** Whether the first-run setup screen is still waiting for its acceptance. */
	public static function pending(): bool {
		return (bool) NetworkOptions::get( Activator::OPTION_SETUP_REQUIRED, false );
	}

	/**
	 * Start the deferred jobs at once, right after the acceptance, rather than on their next
	 * scheduled run. Books on the blog the request runs on (the main site, since the setup
	 * screen is a network page); every other blog runs its own robots.txt check on its next
	 * hourly tick, and the two downloads fill files and options the whole network shares.
	 * Off this request: the events are due now and WP-Cron is nudged.
	 */
	public static function start_deferred_jobs(): void {
		PublicSuffixListUpdater::schedule_fetch();
		CrawlerIpDatabaseInstaller::schedule_install_now();
		RobotsSnapshotService::schedule_now();
		spawn_cron();
	}
}
