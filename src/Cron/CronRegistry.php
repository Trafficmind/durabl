<?php

namespace Durabl\Plugin\Cron;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Installer\AsnDatabaseInstaller;
use Durabl\Plugin\Installer\CrawlerIpDatabaseInstaller;
use Durabl\Plugin\Installer\DomainBlocklistInstaller;
use Durabl\Plugin\Installer\GeoIpDatabaseInstaller;
use Durabl\Plugin\Installer\IpBlacklistInstaller;
use Durabl\Plugin\Lifecycle\ActivationSweep;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\MetricLog\MetricLogsPurger;
use Durabl\Plugin\Service\CdnRemoteChangesService;
use Durabl\Plugin\Service\RemoteAnalysisTierService;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Service\ActionLogsShipper;
use Durabl\Plugin\Service\ScanFileBackupService;
use Durabl\Plugin\Service\CustomRulesLogsRetentionService;
use Durabl\Plugin\Service\LoginAttemptsService;
use Durabl\Plugin\Service\LoginFailuresReporter;
use Durabl\Plugin\Service\RecaptchaStatsService;
use Durabl\Plugin\RequestLog\RequestLogsPurger;
use Durabl\Plugin\RequestLog\StaticProxyCalibration;
use Durabl\Plugin\Scanner\Notifications\ScanNotificationDispatcher;
use Durabl\Plugin\Scanner\ScanScheduler;
use Durabl\Plugin\Scanner\IncrementalScanCron;
use Durabl\Plugin\Scanner\SignatureDescriptions;
use Durabl\Plugin\Tools\Analytics\Rollup\TrafficRollupCron;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Service\CacheInvalidationService;
use Durabl\Plugin\Service\DetectProxyService;
use Durabl\Plugin\Service\DatabaseBackupService;
use Durabl\Plugin\Service\DatabaseOperationsService;
use Durabl\Plugin\Service\DatabaseStorageService;
use Durabl\Plugin\Service\DiskUsageService;
use Durabl\Plugin\Service\DomainSettingsService;
use Durabl\Plugin\Service\NetworkSitesSyncService;
use Durabl\Plugin\Notifications\Events\AlertDigest;
use Durabl\Plugin\Notifications\Events\Reports\ReportSender;
use Durabl\Plugin\Notifications\Events\Site\SslExpiryWatch;
use Durabl\Plugin\Service\PerformanceHostVerification;
use Durabl\Plugin\Logging\LogsPurger;
use Durabl\Plugin\Logging\LogShipper;
use Durabl\Plugin\Service\PublicSuffixListUpdater;
use Durabl\Plugin\Notifications\MessageSender;
use Durabl\Plugin\Notifications\RecipientKeyRegistration;
use Durabl\Plugin\Service\RobotsSnapshotService;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for the plugin's WP-Cron hooks.
 *
 * Holds the scan hook names (booked dynamically at runtime by the scanner)
 * and orchestrates the recurring lifecycle jobs owned by the individual tool
 * classes. The per-job interval logic stays in those tools — this class only
 * decides *which* jobs exist, so activation and teardown can never drift out
 * of sync (the bug this consolidates: deactivate() and uninstall() used to
 * maintain two hand-written, already-divergent hook lists).
 *
 * **On a network, booking is per blog for every job here — deduplication belongs to
 * the body, not to the booking.** WP-Cron has no network scope (the `cron` option
 * lives in `wp_{n}_options`), so a network-active plugin books N schedules, and a job
 * whose subject the whole network shares would then do the same work N times: N passes
 * over the one shared log tree, N drains of the one outbox, N fetches of the one
 * webserver's proxy presets. The fix is {@see NetworkJobGuard::run_once()} inside those
 * jobs — a network-wide fail-fast `NamedLock` plus a network-scoped `last_run` marker —
 * and `Heartbeat`'s own {@see Heartbeat::LEASE_TRANSIENT} window for the hourly ping.
 *
 * **Booking is deliberately *not* pinned to the main site.** That was tried and
 * rejected: WP-Cron is traffic-spawned per blog, so a network whose main site sees no
 * traffic would simply stop running those jobs — and for the heartbeat that means
 * entitlements freeze at whatever they were, with a lapsed subscription keeping its
 * premium screens and a restored one keeping the upsell, and no symptom pointing at
 * cron. The guard removes the duplicates without introducing that dependency, so every
 * blog books everything and the *body* decides whether this tick is the network's turn.
 *
 * One consequence worth knowing: a job left unguarded is not necessarily wasteful — the
 * four file installers download into the *shared* private tree, invalidate per-blog
 * caches, and their `NamedLock` + freshness window already collapse N ticks into one
 * download. Where each keeps its own bookkeeping follows what reads it: the three
 * siblings' conditional-request validators are private to the installer and stay per
 * blog, while `DomainBlocklistInstaller`'s pair is network-scoped — see its class
 * doc-block for why a per-blog prefix width silently disables the domain engine.
 */
class CronRegistry {

	/** @var CdnAutoSync */
	private $cdn_auto_sync;

	/**
	 * Interval auto-sync tick is booked/cleared through {@see CdnAutoSync}, whose
	 * scheduling depends on the live CDN config — so it is injected rather than
	 * driven by a static helper like the other jobs.
	 */
	public function __construct( CdnAutoSync $cdn_auto_sync ) {
		$this->cdn_auto_sync = $cdn_auto_sync;
	}

	/**
	 * Scan hooks. Booked as single events with a run_id argument by
	 * {@see \Durabl\Plugin\Service\ScanRunService} and
	 * {@see ScanScheduler}; cleared here on teardown. Values are frozen — they
	 * match events already queued on installed sites, so existing schedules
	 * keep firing across the upgrade.
	 */
	public const SCAN_STEP     = DURABL_PREFIX . 'scan_step';
	public const SCAN_WATCHDOG = DURABL_PREFIX . 'scan_watchdog';
	public const SCAN_RUN      = DURABL_PREFIX . 'scan_scheduled_run';

	/** Background CDN-sync step ({@see \Durabl\Plugin\Service\CdnSyncService}). */
	public const CDN_SYNC_STEP = DURABL_PREFIX . 'cdn_sync_step';

	/** Background CDN-scan step coordinated by {@see \Durabl\Plugin\Service\CdnBackgroundScanService}. */
	public const CDN_SCAN_STEP = DURABL_PREFIX . 'cdn_scan_step';

	/**
	 * CDN-scan watchdog: re-sends a lost step and fails a run no step has advanced
	 * for hours, so a lost loopback dispatch (or a cached loopback broken by a newly
	 * added edge WAF) can't strand the scan on "running" forever. Booked/cleared by
	 * {@see \Durabl\Plugin\Service\CdnBackgroundScanService} behind the compatible
	 * {@see \Durabl\Plugin\Service\CdnFileTrackingService} callback facade.
	 * No args — the CDN scan is a singleton keyed by its checkpoint/status transient.
	 */
	public const CDN_SCAN_WATCHDOG = DURABL_PREFIX . 'cdn_scan_watchdog';

	/**
	 * CDN-sync watchdog: the push's twin of {@see self::CDN_SCAN_WATCHDOG}, booked and
	 * cleared by {@see \Durabl\Plugin\Service\CdnSyncService}. No args.
	 */
	public const CDN_SYNC_WATCHDOG = DURABL_PREFIX . 'cdn_sync_watchdog';

	/**
	 * One-shot check that moves pushed CDN files to `synced` once every data center has
	 * refreshed ({@see \Durabl\Plugin\Service\CdnEdgeConfirmation}). Booked when a push
	 * finishes and re-booked while files still wait. No args.
	 */
	public const CDN_CONFIRM = DURABL_PREFIX . 'cdn_confirm';

	/**
	 * Server-side deletion of CDN objects the scanner quarantined
	 * ({@see \Durabl\Plugin\Service\CdnPurgeTaskService}). `CDN_PURGE_STEP` is the immediate run
	 * where no loopback works; `CDN_PURGE_TASKS` re-books itself every 5 minutes while a task is
	 * open. No args.
	 */
	public const CDN_PURGE_STEP  = DURABL_PREFIX . 'cdn_purge_step';
	public const CDN_PURGE_TASKS = DURABL_PREFIX . 'cdn_purge_tasks';

	/**
	 * Reading the CDN storage's changes feed ({@see \Durabl\Plugin\Service\CdnRemoteChangesService}).
	 * `CDN_REMOTE_PULL` is a run booked about 15 seconds out, where no better way to run one exists
	 * or a run left changes unread; `CDN_REMOTE_PULL_TAIL` is the run 90 seconds after the last
	 * webhook hint, which catches what the panel's 60-second window held back;
	 * `CDN_REMOTE_RECONCILE` is the daily walk of the whole storage. No args.
	 */
	public const CDN_REMOTE_PULL      = DURABL_PREFIX . 'cdn_remote_changes_pull';
	public const CDN_REMOTE_PULL_TAIL = DURABL_PREFIX . 'cdn_remote_changes_tail';
	public const CDN_REMOTE_RECONCILE = DURABL_PREFIX . 'cdn_remote_reconcile';

	/**
	 * Incremental scan: the delta walk and targeted worker tick chains (one-shot,
	 * self-rebooking) and their hourly watchdog — see
	 * {@see \Durabl\Plugin\Scanner\IncrementalScanCron}.
	 */
	public const SCAN_DELTA_TICK           = DURABL_PREFIX . 'scan_delta_tick';
	public const SCAN_TARGETED_TICK        = DURABL_PREFIX . 'scan_targeted_tick';
	public const SCAN_INCREMENTAL_WATCHDOG = DURABL_PREFIX . 'scan_incremental_watchdog';

	/**
	 * Book every recurring job for the blog the request is switched to. Called from
	 * {@see \Durabl\Plugin\Lifecycle\SiteProvisioner} (per blog on a network)
	 * and from {@see \Durabl\Plugin\Lifecycle\Upgrader} on a version bump.
	 *
	 * Every job is booked on every blog — see the class docblock for why the
	 * network-wide ones are deduplicated in their bodies rather than pinned to one
	 * blog. Re-booking them here is also what converges an install that *did* pin them:
	 * a subsite that had them cleared gets them back on the next activation or version
	 * bump ({@see \Durabl\Plugin\Lifecycle\Upgrader}), and the heartbeat sooner
	 * still, through {@see self::ensure_scheduled()}.
	 *
	 * @param bool|null $network_active Whether the plugin is active for the whole
	 *                                  network. No booking is gated on it today; the
	 *                                  parameter stays because the activation hook is
	 *                                  the only caller that *can* know — WordPress
	 *                                  records `active_sitewide_plugins` only after
	 *                                  firing that hook, so
	 *                                  {@see NetworkSites::plugin_network_active()}
	 *                                  answers `false` there — and a scope decision
	 *                                  added later must not have to re-derive it.
	 *                                  Null means "detect".
	 */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the activation-time seam; see the docblock.
	public function schedule_all( ?bool $network_active = null ): void {
		$this->schedule_blog_jobs();
		self::schedule_shared_jobs();
	}

	/**
	 * Jobs that read or write **per-blog** state: the blog's own rows (request logs,
	 * traffic aggregates), its per-blog settings (CDN delivery) or per-blog
	 * bookkeeping around a shared file (the installers — see the class docblock).
	 */
	private function schedule_blog_jobs(): void {
		GeoIpDatabaseInstaller::schedule();
		AsnDatabaseInstaller::schedule();
		CrawlerIpDatabaseInstaller::schedule();
		RequestLogsPurger::schedule();

		// Daily re-answer of "does a plain /tm-assets/ URL reach PHP on this server?",
		// booked whether or not the static proxy is on — see StaticProxyCalibration.
		StaticProxyCalibration::schedule();

		// Traffic rollup tick chain + hourly watchdog + daily aggregate purge. The
		// analytics reports read the aggregates, so this must be booked wherever the
		// request-log purger is.
		TrafficRollupCron::schedule();
		RobotsSnapshotService::schedule();
		IpBlacklistInstaller::schedule();

		// Daily renewal of this blog's performance host verification, which the panel
		// needs to keep testing its tracked URLs. A local check on most days; it calls
		// the panel only for a connected blog with tracked URLs whose verification nears
		// its expiry (PerformanceHostVerification::renew_if_due()).
		PerformanceHostVerification::schedule();
		DomainBlocklistInstaller::schedule();

		// Re-book the CDN interval auto-sync tick (a no-op unless delivery +
		// auto-sync are on), so a reactivation with CDN already configured keeps
		// auto-uploading without a settings save.
		$this->cdn_auto_sync->reschedule();
	}

	/**
	 * Jobs whose subject the whole network shares: the one log tree under
	 * `wp-content/durabl/`, the one shipping outbox, the shared metric-log table,
	 * the one webserver's proxy topology and the one installation identity.
	 *
	 * Booked on **every** blog, exactly like the per-blog jobs — each of these bodies
	 * carries its own network-wide deduplication ({@see NetworkJobGuard::run_once()},
	 * or {@see Heartbeat::LEASE_TRANSIENT} for the ping), so a duplicate tick costs a
	 * refused lock rather than duplicate work. Booking them here rather than on the
	 * main site is what keeps them running on a network whose main site sees no
	 * traffic — see the class docblock.
	 */
	private static function schedule_shared_jobs(): void {
		// Hourly age and balanced-cap retention over the shared RUM metric table.
		MetricLogsPurger::schedule();
		LoginAttemptsService::schedule();
		CustomRulesLogsRetentionService::schedule();
		ActionLogsService::schedule();
		ActionLogsShipper::schedule();
		ScanFileBackupService::schedule();
		LoginFailuresReporter::schedule();
		RecaptchaStatsService::schedule();

		// The queued-email sender: one network lock, so a single sender runs at a time.
		MessageSender::schedule();

		// Weekly file-log retention and the hourly outbox drain over the shared
		// `wp-content/durabl` tree — NetworkJobGuard::JOB_LOGS_PRUNE and
		// JOB_LOG_SHIPPING.
		LogsPurger::schedule();
		LogShipper::schedule();

		// Daily sync of the panel-delivered trusted-proxy presets and platform user
		// agents. Public endpoint, so it works on a disconnected site; activation
		// also refreshes once synchronously. The handler forces past the service's own
		// cooldown, so the network turn is taken by NetworkJobGuard::JOB_PRESETS_REFRESH.
		DetectProxyService::schedule_presets_refresh();

		// The scheduled scan. One filesystem and one findings set per installation, so
		// the body takes the network turn (NetworkJobGuard::JOB_SCAN_RUN) while every
		// blog keeps booking the slot — all of them deriving the same second for it from
		// the network's URL, see ScanScheduler::slot_offset().
		ScanScheduler::reschedule();

		// Background file monitoring: the hourly watchdog always, the two tick chains
		// while monitoring is on. Each body takes a fail-fast network lock, and the
		// delta cadence is the network checkpoint's, so every blog may book them.
		IncrementalScanCron::schedule();

		// Daily report of which blogs the network has — NetworkJobGuard::JOB_NETWORK_SITES_SYNC.
		// A no-op on single-site and while disconnected; the run itself is resumable,
		// so a network too large for one tick continues on the next.
		NetworkSitesSyncService::schedule();

		// Hourly check behind the daily recalculation of Tools → Database's Files on
		// disk and Database storage — NetworkJobGuard::JOB_STORAGE_REFRESH and
		// JOB_DB_STORAGE_REFRESH. Each measurement runs in self-rebooking single steps
		// under its own network lock.
		DiskUsageService::schedule();

		// Hourly database backup check — NetworkJobGuard::JOB_DB_BACKUP: the scheduled
		// backup when due, the retention sweep, and a lost step of a running operation.
		DatabaseBackupService::schedule();

		// Daily certificate check behind `site.ssl_expiring` — NetworkJobGuard::JOB_SSL_CHECK. The
		// body asks the platform's public route, so it needs no account, and returns at once while
		// the event is off.
		SslExpiryWatch::schedule();

		// Hourly tick of the scheduled reports — NetworkJobGuard::JOB_REPORTS. The body decides what
		// is due and returns after one option read while both reports are off.
		ReportSender::schedule();

		// Daily walk of the CDN storage's file list, for a change the feed missed. The body
		// takes a network lock, so every blog may book it.
		CdnRemoteChangesService::schedule();

		// Hourly alive-ping plus network metadata to the platform; no-op while
		// disconnected. Every blog reports the *network's* identity
		// (`InstallationMetadataService::gather()` sends `network_site_url()` and pins
		// `webhook_url` to the main site's REST root), so the payload is identical
		// whichever blog pings and the shared send window is a load guard, not a
		// correctness one.
		Heartbeat::schedule();
	}

	/**
	 * Re-book the heartbeat if its event has gone missing — the one job whose
	 * absence is silent and open-ended.
	 *
	 * {@see schedule_all()} already re-books anything missing, but it only runs on
	 * activation and on a version bump ({@see \Durabl\Plugin\Lifecycle\Upgrader}),
	 * so an event lost *between* releases stays lost until the next update. That
	 * happens for mundane reasons: a DB imported from another environment, another
	 * plugin clearing `cron`, a manual `wp cron event delete`, a request that died
	 * mid-write.
	 *
	 * The heartbeat is singled out because it carries the **hourly entitlement
	 * reconciliation** (`Plugin::handle_heartbeat()`) and the only unattended
	 * domain-assignment recompute. Lose it and the plugin silently stops noticing
	 * plan changes: entitlements freeze at whatever they were, so a lapsed
	 * subscription keeps its premium screens unlocked and a restored one keeps
	 * showing the upsell — with no symptom that points at cron.
	 * Every other recurring job here degrades visibly (logs stop rotating, a
	 * database ages) or is re-armed by the action that needs it, so none of them
	 * justifies a check on the hot path.
	 *
	 * Cheap enough for `init` on every request: {@see Heartbeat::schedule()} guards
	 * with `wp_next_scheduled()`, which reads the autoloaded `cron` option
	 * WordPress has already loaded, and only writes on the one request that finds
	 * the event missing. Add a job here only if its absence is likewise silent.
	 *
	 * **Unconditional on a network, and that is the point.** The tick is booked on
	 * every blog, because WP-Cron only fires on requests a blog actually receives:
	 * pinning it to the main site would freeze an unvisited network's entitlements,
	 * which is the exact failure this watchdog exists to prevent. Duplicate pings are
	 * harmless — every blog reports the same network identity, and
	 * {@see Heartbeat::LEASE_TRANSIENT} collapses the send window anyway — so there is
	 * nothing here for an ownership check to protect. It also makes this the fastest
	 * converging path for an install that once had the tick unbooked on its subsites.
	 */
	public function ensure_scheduled(): void {
		Heartbeat::schedule();
	}

	/**
	 * Clear every plugin cron event. Called from both
	 * {@see \Durabl\Plugin\Lifecycle\Deactivator} and
	 * {@see \Durabl\Plugin\Lifecycle\Uninstaller}, so the two paths can
	 * never disagree about what gets unscheduled.
	 */
	public function unschedule_all(): void {
		GeoIpDatabaseInstaller::unschedule();
		AsnDatabaseInstaller::unschedule();
		CrawlerIpDatabaseInstaller::unschedule();
		LogsPurger::unschedule();
		LogShipper::unschedule();
		RequestLogsPurger::unschedule();
		MetricLogsPurger::unschedule();
		LoginAttemptsService::unschedule();
		CustomRulesLogsRetentionService::unschedule();
		ActionLogsService::unschedule();
		ActionLogsShipper::unschedule();
		ScanFileBackupService::unschedule();
		LoginFailuresReporter::unschedule();
		RecaptchaStatsService::unschedule();
		MessageSender::unschedule();
		StaticProxyCalibration::unschedule();
		TrafficRollupCron::unschedule();
		RobotsSnapshotService::unschedule();
		PerformanceHostVerification::unschedule();
		SignatureDescriptions::unschedule();
		IpBlacklistInstaller::unschedule();
		DomainBlocklistInstaller::unschedule();
		ScanNotificationDispatcher::unschedule();
		IncrementalScanCron::unschedule();
		Heartbeat::unschedule();
		Cron::unschedule_hook( DomainSettingsService::ASSIGNMENT_RECHECK_HOOK );
		DetectProxyService::unschedule_presets_refresh();
		PublicSuffixListUpdater::unschedule();
		Cron::unschedule_hook( IpResolver::DETECTION_HOOK );
		NetworkSitesSyncService::unschedule();
		EdgeCoverageBackfill::unschedule();
		DiskUsageService::unschedule();
		DatabaseStorageService::unschedule();
		DatabaseBackupService::unschedule();
		DatabaseOperationsService::unschedule();
		SslExpiryWatch::unschedule();
		ReportSender::unschedule();
		AlertDigest::unschedule();
		RecipientKeyRegistration::unschedule();
		ActivationSweep::unschedule();

		// Scan events carry a run_id argument, so clear by hook name to catch
		// every pending per-run event regardless of its args.
		Cron::unschedule_hook( self::SCAN_RUN );
		Cron::unschedule_hook( self::SCAN_STEP );
		Cron::unschedule_hook( self::SCAN_WATCHDOG );

		// CDN-sync / CDN-scan steps carry a unique-token argument; clear by hook name.
		Cron::unschedule_hook( self::CDN_SYNC_STEP );
		Cron::unschedule_hook( self::CDN_SCAN_STEP );
		Cron::unschedule_hook( self::CDN_SCAN_WATCHDOG );
		Cron::unschedule_hook( self::CDN_SYNC_WATCHDOG );
		Cron::unschedule_hook( self::CDN_CONFIRM );
		Cron::unschedule_hook( self::CDN_PURGE_STEP );
		Cron::unschedule_hook( self::CDN_PURGE_TASKS );
		Cron::unschedule_hook( self::CDN_REMOTE_PULL );
		Cron::unschedule_hook( self::CDN_REMOTE_PULL_TAIL );
		Cron::unschedule_hook( self::CDN_REMOTE_RECONCILE );

		// CDN interval auto-sync tick (and its pending-push handshake).
		$this->cdn_auto_sync->unschedule();

		// Retry tick for a cache-purge batch whose upstream call failed. Only
		// ever booked on failure, so usually a no-op.
		Cron::unschedule_hook( CacheInvalidationService::RETRY_HOOK );
		// And the one-off flush a visitor's comment or order hands to cron.
		Cron::unschedule_hook( CacheInvalidationService::DEFERRED_HOOK );

		Cron::unschedule_hook( RemoteAnalysisTierService::UPGRADE_HOOK );
		Cron::unschedule_hook( RemoteAnalysisTierService::COLLAPSE_HOOK );
		Cron::unschedule_hook( RemoteAnalysisTierService::SETTLE_HOOK );
	}

	/**
	 * Clear every plugin cron event of the blog the request is switched to, for a walk
	 * over a network. Where nothing replaces WP-Cron, one write of the blog's `cron`
	 * option drops them all: hook by hook is a write per hook, ~25 times slower, which
	 * on 2,000 blogs is past any request's time limit. A replacement (one that keeps
	 * events out of the option) hooks `pre_unschedule_hook`, and there the hooks go one
	 * by one through {@see self::unschedule_all()}, which it intercepts.
	 */
	public function unschedule_blog(): void {
		if ( has_filter( 'pre_unschedule_hook' ) ) {
			$this->unschedule_all();
			self::unschedule_by_prefix();

			return;
		}

		$cron = _get_cron_array();
		if ( ! is_array( $cron ) ) {
			return;
		}

		$kept    = $cron;
		$dropped = false;
		foreach ( $cron as $timestamp => $events ) {
			if ( ! is_array( $events ) ) {
				continue;
			}

			foreach ( array_keys( $events ) as $hook ) {
				if ( is_string( $hook ) && Str::starts_with( $hook, DURABL_PREFIX ) ) {
					unset( $kept[ $timestamp ][ $hook ] );
					$dropped = true;
				}
			}

			if ( array() === $kept[ $timestamp ] ) {
				unset( $kept[ $timestamp ] );
			}
		}

		if ( $dropped ) {
			_set_cron_array( $kept );
		}

		// The one step of unschedule_all() that is not a cron event.
		$this->cdn_auto_sync->unschedule();
	}

	/**
	 * Drop every remaining `DURABL_PREFIX` cron event, by hook name so args and
	 * timestamps do not matter. Catches what {@see self::unschedule_all()} cannot: a
	 * hook booked outside this registry, one left behind by a version that no longer
	 * ships it, or a booking made *after* teardown — `RequestRecorder` books the
	 * deferred log trim from a shutdown function, in the very request that
	 * deactivated the plugin.
	 *
	 * A net, not a replacement: `_get_cron_array()` carries no filter, so this is
	 * blind wherever a cron replacement keeps events out of the `cron` option, while
	 * unschedule_all() never has to enumerate.
	 */
	public static function unschedule_by_prefix(): void {
		$cron = _get_cron_array();
		if ( ! is_array( $cron ) ) {
			return;
		}

		$hooks = array();
		foreach ( $cron as $events ) {
			// Timestamp => hook map; anything else is not a cron bucket.
			if ( ! is_array( $events ) ) {
				continue;
			}

			foreach ( array_keys( $events ) as $hook ) {
				if ( is_string( $hook ) && Str::starts_with( $hook, DURABL_PREFIX ) ) {
					$hooks[ $hook ] = true;
				}
			}
		}

		foreach ( array_keys( $hooks ) as $hook ) {
			Cron::unschedule_hook( $hook );
		}
	}
}
