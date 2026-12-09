<?php

namespace Durabl\Plugin\Lifecycle;

defined( 'ABSPATH' ) || exit;

use Durabl\Plugin\Admin\WooCommerceIntegrationNotice;
use Durabl\Plugin\Api\DetectProxyController;
use Durabl\Plugin\Compat\Cache;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Cron\Heartbeat;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Hardening\FolderProtection;
use Durabl\Plugin\Installer\CrawlerIpDatabaseInstaller;
use Durabl\Plugin\Installer\IpBlacklistInstaller;
use Durabl\Plugin\LoginSecurity\CompromisedPasswordSignInGuard;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaGate;
use Durabl\Plugin\LoginSecurity\WooCommerce\AccountEndpoints;
use Durabl\Plugin\Migration\Migrator;
use Durabl\Plugin\Notifications\RecipientKeyRegistration;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\Service\AddonCatalogService;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Service\ActionLogsShipper;
use Durabl\Plugin\Service\DetectProxyService;
use Durabl\Plugin\Service\BlockedCrawlersService;
use Durabl\Plugin\Service\CdnCssOrigins;
use Durabl\Plugin\Service\CdnService;
use Durabl\Plugin\Service\CdnSettingsService;
use Durabl\Plugin\Service\CrawlerBlockResponse;
use Durabl\Plugin\Service\DomainSettingsService;
use Durabl\Plugin\Service\DomainVerificationService;
use Durabl\Plugin\Service\IncrementalFindingsService;
use Durabl\Plugin\Service\LicenseService;
use Durabl\Plugin\Service\LoginSecurityReminderService;
use Durabl\Plugin\Service\ManagedRobotsTxt;
use Durabl\Plugin\Service\OnboardingService;
use Durabl\Plugin\Service\PerformanceHostVerification;
use Durabl\Plugin\Service\RestrictedKeyRegistration;
use Durabl\Plugin\Service\ScanBlockAccessService;
use Durabl\Plugin\Service\SiteLatencyService;
use Durabl\Plugin\Service\SecurityTasksService;
use Durabl\Plugin\Scanner\AdminUserMonitor;
use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\EdgeCoverage;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\IpBlacklistKeyLink;
use Durabl\Plugin\Access\PendingRevoke;
use Durabl\Plugin\Access\SubscriptionStanding;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\CacheHeaders\EdgeRule;
use Durabl\Plugin\Service\TrafficmindService;
use Durabl\Plugin\Service\OWASPSettingsService;
use Durabl\Plugin\Service\WafEnforcementService;
use Durabl\Plugin\Service\WafHandoverService;
use Durabl\Plugin\Service\WafLocalMirror;
use Durabl\Plugin\Service\UploadValidationService;
use Durabl\Plugin\Tools\BackgroundStep;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;
use Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall;
use Durabl\Plugin\Waf\LoginLimit\LockoutIndex;
use Durabl\Plugin\VisitorLockout\LockoutSettings;
use Durabl\Plugin\Waf\LoginLimit\UndeclaredProxySignal;
use Durabl\Plugin\Service\PublicSuffixListService;
use Durabl\Plugin\Service\PublicSuffixListUpdater;
use Durabl\Plugin\Scanner\RemoteAnalysisPreview;
use Durabl\Plugin\Scanner\ScanLockGuard;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\Reputation\ProviderCatalogue;
use Durabl\Plugin\Service\SslLabsService;
use Durabl\Plugin\Service\DatabaseBackupService;
use Durabl\Plugin\Tools\Database\BackupDirectory;
use Durabl\Plugin\Tools\Database\RestoreRunner;
use Durabl\Plugin\Service\DatabaseStorageService;
use Durabl\Plugin\Service\DiskUsageService;
use Durabl\Plugin\Scanner\ContentRulesets;

/**
 * Orchestrates full plugin removal. Resolved once through the container at the
 * uninstall boundary ({@see uninstall.php}) — that file is a bare WordPress
 * entry point with no bootstrapped object graph, which is exactly why the
 * container is touched there and the dependencies are injected here.
 *
 * Order matters, and on a network it is what forces three passes rather than one:
 * the upstream releases have to happen while the installation token is still
 * stored, and that token is network-scoped, so it cannot be wiped until the last
 * blog has used it. The schema is delegated to {@see Migrator} and dropped once,
 * since there is one table set per network. Option teardown is the inverse of the
 * seeding {@see SiteProvisioner} performs on activation.
 *
 * Every per-blog step runs once per blog of the network
 * ({@see self::each_blog()}) — the options, the transients and the cron array all
 * live in that blog's own `wp_{n}_options`, so a single-pass uninstall would leave a
 * live cron schedule and a screen's worth of settings behind on every subsite. The
 * walk stops at the request's step budget; that is logged, and the blogs left are
 * inert rows rather than running code (the plugin's files are gone).
 */
class Uninstaller {

	/** Seconds each panel call may take: they share the host's time limit with the teardown. */
	private const PANEL_TIMEOUT_SECONDS = 5;

	/** Tries of the disconnect at uninstall: nothing remains on the site to repeat it afterwards. */
	private const REVOKE_ATTEMPTS = 3;

	/** @var CronRegistry */
	private $cron;
	/** @var TrafficmindService */
	private $trafficmind;
	/** @var CdnService */
	private $cdn;

	public function __construct(
		CronRegistry $cron,
		TrafficmindService $trafficmind,
		CdnService $cdn
	) {
		$this->cron        = $cron;
		$this->trafficmind = $trafficmind;
		$this->cdn         = $cdn;
	}

	public function run(): void {
		// The per-blog pass below has what is left of one step budget from here.
		$deadline = microtime( true ) + $this->budget();
		ApiClient::cap_timeout( self::PANEL_TIMEOUT_SECONDS );

		// 1. Upstream, once: the CDN storage. One storage per installation
		// ({@see \Durabl\Plugin\Service\CdnSettingsService::OPTION_STORAGE} is a
		// network option, and the scan
		// that fills it walks the whole install), so this is not a per-blog pass. It
		// has to precede the disconnect below, which revokes the token the delete needs.
		//
		// Neither runs on what may be a copy of the site (a staging clone of the
		// database, {@see InstallationTokenState::may_be_copy()}): the token, the
		// storage and the seat belong to the original installation, which would go
		// offline with them. The copy only cleans up locally.
		$may_be_copy = InstallationTokenState::may_be_copy();
		if ( $may_be_copy && AccessGate::connected() ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logger would recreate the private tree being removed
			error_log( 'Durabl: uninstall left the Trafficmind connection and the CDN storage in place: this site may be a copy of the installation they belong to.' );
		}

		if ( ! $may_be_copy ) {
			$this->delete_cdn_storage();

			// 2. Upstream, once: the installation is one per network.
			$this->disconnect_from_panel( $deadline );
		}

		// 3. Local, once: the schema. Outside the per-blog pass because there is one
		// table set per network — names resolve through `$wpdb->base_prefix`, so a drop
		// inside a switched blog would take every blog's data with it, the shape that
		// made blog deletion destructive ({@see SiteProvisioner::deprovision_site()}).
		//
		// The by-name sweep and **not** {@see Migrator::rollback()}, which used to stand
		// here: the descending chain reverses only what `schema_version` claims, so it
		// left the tables of a pre-network database or of a run abandoned by a throwing
		// `down()` behind — and the option sweep below then deleted the markers that
		// described them, leaving the next activation to run the chain over whatever
		// survived. Every `down()` it did reach rebuilt the columns and keys of a table
		// the next statement drops anyway, which on a large install is minutes of DDL
		// (`Migration0010` re-adds `blog_id` to `rate_limit_hits` and fills it with an
		// unbounded `UPDATE`) inside the `delete-plugin` request — a timeout there is the
		// "Deletion failed" this teardown exists to avoid. The sweep reads no
		// option, so its placement relative to the option sweep is free.
		Migrator::drop_all_tables();

		// 4. Local, per blog: cron, transients and options — everything in
		// `wp_{n}_options`.
		$this->each_blog(
			function () {
				$this->purge_blog();
			},
			'uninstall',
			$deadline
		);

		// 5. Local, once per network / install.
		$this->purge_site_transients();
		$this->purge_network_options();
		$this->purge_user_meta();
		ScanBlockAccessService::remove_rules();
		// Backups kept outside the private tree (DURABL_BACKUP_DIR) are the plugin's files
		// too; the directory itself is the site's and stays.
		BackupDirectory::purge_custom();
		// Best-effort: a restore's work tables are left only by a crash in the middle of one.
		try {
			RestoreRunner::drop_leftovers();
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logger would recreate the private tree being removed
			error_log( 'Durabl: could not drop leftover restore tables: ' . $e->getMessage() );
		}
		PrivateStorage::purge();

		// Outside the plugin's own tree: the Site Hardening rules in `wp-includes` and
		// the uploads folders. Best-effort, like the rest of the sweep.
		FolderProtection::remove();
	}

	/**
	 * The per-blog half of the teardown, for the blog the request is switched to: its
	 * cron events, its rewrite rules where they may carry the My Account endpoints, its
	 * transients and its options — everything that lives in `wp_{n}_options`. The schema
	 * is **not** here; it is one table set for the whole network and is dropped once, in
	 * {@see self::run()}.
	 */
	private function purge_blog(): void {
		// No shutdown pass, unlike deactivation: the plugin is not bootstrapped here,
		// so nothing can re-book behind us.
		$this->cron->unschedule_blog();
		// Before the option sweep, which takes the stamp this reads.
		AccountEndpoints::soft_flush();
		$this->purge_transients();
		$this->purge_options();
	}

	/**
	 * Run one per-blog pass until `$deadline` ({@see NetworkSites::each_blog_until()}): the
	 * delete request has the host's time limit like any other. On single-site this is the
	 * callback, called once.
	 *
	 * {@see NetworkSites::INSTALL} reach, unlike activation and deactivation: deleting
	 * the plugin removes its files for every network at once, and everything else this
	 * class does is installation-wide — one table set under `$wpdb->base_prefix`, one
	 * `wp_usermeta`, one private tree. A network-scoped sweep here would drop another
	 * network's tables and leave its blogs holding options and a cron array for code
	 * that no longer exists.
	 *
	 * @param callable(int): void $callback Receives the blog id it is switched to.
	 */
	private function each_blog( callable $callback, string $context, float $deadline ): void {
		if ( ! is_multisite() ) {
			$callback( get_current_blog_id() );

			return;
		}

		// The panel calls may have used the whole budget, and an unreachable panel is a
		// common reason to uninstall: the walk still gets its minimum.
		$deadline = max( $deadline, microtime( true ) + BackgroundStep::MIN_SECONDS );

		$last = NetworkSites::each_blog_until( $deadline, $callback, $context, NetworkSites::INSTALL );
		if ( 0 !== $last ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logger would recreate the private tree being removed
			error_log( 'Durabl: uninstall ran out of time; the blogs after ' . $last . ' keep their Durabl options.' );
		}
	}

	/** Wall-clock budget of the request, in seconds; a test seam. */
	protected function budget(): float {
		return BackgroundStep::budget();
	}

	/**
	 * Release the installation's CDN storage on the panel before the account is
	 * disconnected (`DELETE /cdn/storage`, idempotent upstream). The panel also
	 * releases it when the installation is revoked, so this is belt and braces, and
	 * best-effort ({@see CdnService::delete_storage_for_uninstall()}). There is one
	 * storage for the whole installation, so this runs once rather than inside the
	 * per-blog pass. Must run before {@see self::disconnect_from_panel()}, which
	 * revokes the connection token the delete needs.
	 */
	private function delete_cdn_storage(): void {
		if ( ! AccessGate::connected() ) {
			return;
		}

		$this->cdn->delete_storage_for_uninstall();
	}

	/**
	 * Best-effort account-level teardown on the panel before local state is
	 * wiped. Runs while the site is still connected — an installation token is
	 * what the panel needs to identify what to release — or holds the token of a
	 * disconnect the panel never confirmed ({@see PendingRevoke}).
	 *
	 * {@see TrafficmindService::revoke()} owns the full disconnect: it frees the
	 * seat this install claimed and revokes the connection (deleting the token +
	 * clearing the connected-domain link), all best-effort and identical to the
	 * user-driven disconnect. The domain registration is left intact upstream —
	 * its status is subscription-governed and the plugin never touches it.
	 */
	private function disconnect_from_panel( float $deadline ): void {
		// Tried more than once: this is the only call that ever tells the panel the
		// site is gone, and the token it needs is deleted with the options a moment
		// later, so a connection reset on a single attempt would leave the installation
		// connected on the panel for good. No attempt starts that could not finish
		// before the step budget.
		$give_up_at = $deadline - self::PANEL_TIMEOUT_SECONDS;

		if ( AccessGate::connected() ) {
			$this->trafficmind->revoke( self::REVOKE_ATTEMPTS, $give_up_at );
			return;
		}

		// A disconnect the panel never confirmed: the token kept to repeat it goes with
		// the options too, so this is the last chance to end the panel's connection.
		if ( PendingRevoke::can_retry() ) {
			$this->trafficmind->retry_revoke( self::REVOKE_ATTEMPTS, $give_up_at );
		}
	}

	/**
	 * Delete the statically-keyed plugin transients through {@see delete_transient()}
	 * so removal is backend-agnostic. Under a persistent object cache
	 * (Redis/Memcached — common on the hosts this plugin targets) these live in
	 * the cache rather than `wp_options`, so the raw DB sweep in
	 * {@see self::purge_options()} would never reach them.
	 *
	 * Covered here: every transient the plugin writes under a fixed key. Five are
	 * per-blog and go through `delete_transient()` — the three windows pacing the
	 * domain-assignment recompute each blog does for itself
	 * ({@see DomainSettingsService::ASSIGNMENT_REFRESH_TRANSIENT},
	 * {@see DomainSettingsService::ASSIGNMENT_CATCH_UP_TRANSIENT} and
	 * {@see DomainSettingsService::ASSIGNMENT_RECHECK_TRANSIENT}) and the blog's
	 * memory of its verified performance host
	 * ({@see PerformanceHostVerification::CACHE_TRANSIENT}) and of the host the panel
	 * refused to measure ({@see SiteLatencyService::HOST_REFUSED_TRANSIENT}).
	 *
	 * Everything else is **site**-scoped and needs `delete_site_transient()`, once for the
	 * network rather than per blog ({@see self::purge_site_transients()}): the OAuth
	 * handshake ({@see TrafficmindService::TRANSIENT_CONNECTION_STATE} and siblings —
	 * network-scoped because the connection they authenticate is), the domain-verify
	 * token ({@see DomainVerificationService::TOKEN_TRANSIENT} — one blog mints it and
	 * another answers with it, see that class), the migration retry back-off
	 * ({@see NetworkOptionsMigrator::RETRY_TRANSIENT}), the network
	 * heartbeat window ({@see Heartbeat::LEASE_TRANSIENT}), the out-of-band key fetch
	 * throttle ({@see DetectProxyController::KEYS_FETCH_THROTTLE}), the licence-sync throttle
	 * ({@see LicenseService::TRANSIENT_SYNC_GUARD}) and the two zone-level
	 * assignment signals the blogs share
	 * ({@see DomainSettingsService::ZONE_SNAPSHOT_TRANSIENT},
	 * {@see DomainSettingsService::PROXY_SIGNAL_TRANSIENT}) with the window throttling
	 * how often a refused request drops the snapshot
	 * ({@see DomainSettingsService::ZONE_RECHECK_TRANSIENT}), and the
	 * count of blogs the local WAF pipeline still filters for
	 * ({@see WafEnforcementService::SITES_TRANSIENT}), and the bound zone's cached OWASP
	 * mode ({@see OWASPSettingsService::CONFIGURED_MODE_TRANSIENT}), the background-detection
	 * notice's cached count ({@see IncrementalFindingsService::NOTICE_TRANSIENT}), and the reCAPTCHA
	 * verification-error counter and notice flag
	 * ({@see RecaptchaGate::ERROR_BURST_TRANSIENT}, {@see RecaptchaGate::UNAVAILABLE_TRANSIENT}), the IP-blacklist
	 * panel back-off ({@see IpBlacklistFirewall::PANEL_BACKOFF_TRANSIENT}) and download-quota pause
	 * ({@see IpBlacklistInstaller::QUOTA_BACKOFF_TRANSIENT}), the restricted key's registration pause
	 * and attempt throttle ({@see RestrictedKeyRegistration::PAUSE_TRANSIENT},
	 * {@see RestrictedKeyRegistration::ATTEMPT_TRANSIENT}), the sign-in breach check's pause
	 * ({@see CompromisedPasswordSignInGuard::PAUSE_TRANSIENT}), and whether
	 * WooCommerce is active anywhere on the network
	 * ({@see WooCommerceIntegrationNotice::NETWORK_PRESENCE_TRANSIENT}), and the panel's
	 * unavailability window ({@see ApiClient::UNAVAILABLE_TRANSIENT}), and the network's
	 * previous-window Users estimate ({@see TrafficAggregateQueries::SKETCH_UNION_TRANSIENT}). Those live under a
	 * `_site_transient_*` key on single-site, in `sitemeta` on multisite, and in the
	 * cache under an object cache — the plain deletion reaches none of those, and
	 * neither does the `durabl_%` option sweep, which the prefix puts them
	 * outside of.
	 *
	 * The dynamically-keyed checksum transients have no enumerable key list, so
	 * they fall to the DB sweep; under an object cache they are left to
	 * TTL-expire on their own.
	 */
	private function purge_transients(): void {
		delete_transient( DomainSettingsService::ASSIGNMENT_REFRESH_TRANSIENT );
		delete_transient( DomainSettingsService::ASSIGNMENT_CATCH_UP_TRANSIENT );
		delete_transient( DomainSettingsService::ASSIGNMENT_RECHECK_TRANSIENT );
		delete_transient( PerformanceHostVerification::CACHE_TRANSIENT );
		delete_transient( SiteLatencyService::HOST_REFUSED_TRANSIENT );
	}

	/**
	 * The plugin's **site** transients ({@see self::purge_transients()} lists them). Network
	 * state, so deleted once, not per blog: switching blogs does not switch the network,
	 * so a per-blog pass deleted the same keys on every blog.
	 */
	private function purge_site_transients(): void {
		$site_transients = array(
			TrafficmindService::TRANSIENT_CONNECTION_STATE,
			TrafficmindService::TRANSIENT_REDIRECT_URL,
			TrafficmindService::TRANSIENT_CODE_VERIFIER,
			TrafficmindService::TRANSIENT_CONNECT_NONCE,
			TrafficmindService::TRANSIENT_REQUEST_URI,
			TrafficmindService::TRANSIENT_TERMS_VERSION,
			TrafficmindService::TRANSIENT_HANDSHAKE_EXPIRES,
			TrafficmindService::TRANSIENT_CONNECT_EMAIL,
			DomainVerificationService::TOKEN_TRANSIENT,
			NetworkOptionsMigrator::RETRY_TRANSIENT,
			Heartbeat::LEASE_TRANSIENT,
			DetectProxyController::KEYS_FETCH_THROTTLE,
			DomainSettingsService::ZONE_SNAPSHOT_TRANSIENT,
			DomainSettingsService::PROXY_SIGNAL_TRANSIENT,
			DomainSettingsService::ZONE_RECHECK_TRANSIENT,
			WafEnforcementService::SITES_TRANSIENT,
			OWASPSettingsService::CONFIGURED_MODE_TRANSIENT,
			LicenseService::TRANSIENT_SYNC_GUARD,
			AddonCatalogService::TRANSIENT,
			IncrementalFindingsService::NOTICE_TRANSIENT,
			RecaptchaGate::ERROR_BURST_TRANSIENT,
			RecaptchaGate::UNAVAILABLE_TRANSIENT,
			IpBlacklistFirewall::PANEL_BACKOFF_TRANSIENT,
			IpBlacklistInstaller::QUOTA_BACKOFF_TRANSIENT,
			RestrictedKeyRegistration::PAUSE_TRANSIENT,
			RestrictedKeyRegistration::ATTEMPT_TRANSIENT,
			RecipientKeyRegistration::RECENT_TRANSIENT,
			CompromisedPasswordSignInGuard::PAUSE_TRANSIENT,
			PublicSuffixListUpdater::AUTO_TRANSIENT,
			PublicSuffixListUpdater::PENDING_TRANSIENT,
			WooCommerceIntegrationNotice::NETWORK_PRESENCE_TRANSIENT,
			SslLabsService::INFO_TRANSIENT,
			SslLabsService::INFO_FAILED_TRANSIENT,
			SecurityTasksService::ZONE_SECURITY_TRANSIENT,
			AdminUserMonitor::NAMED_TRANSIENT,
			ProviderCatalogue::TRANSIENT,
			ApiClient::UNAVAILABLE_TRANSIENT,
			TrafficAggregateQueries::SKETCH_UNION_TRANSIENT,
		);

		foreach ( $site_transients as $transient ) {
			delete_site_transient( $transient );
		}
	}

	/**
	 * Drop every `durabl_`-prefixed option of the blog the request is switched
	 * to — the teardown counterpart to
	 * {@see SiteProvisioner::seed_default_options()}. This sweep also covers the local
	 * domain binding (zone id) and cache options written by
	 * {@see \Durabl\Plugin\Service\DomainSettingsService}, so there is no
	 * separate clear step; the domain registration is left intact upstream.
	 *
	 * DB-backed transients are stored in `wp_options` under `_transient_durabl_%`
	 * / `_transient_timeout_durabl_%`, and site transients on single-site under
	 * `_site_transient_durabl_%` / `_site_transient_timeout_durabl_%` (each
	 * WP prefix sits before our own), so the anchored `durabl_%` pattern alone
	 * would miss them — the four extra patterns sweep them in the same statement.
	 * Each pattern stays anchored (no leading `%`) so the `option_name` index is
	 * usable and nothing outside our prefix is ever matched.
	 *
	 * This sweep only reaches transients that live in the DB. The statically-keyed
	 * transients are already removed backend-agnostically by
	 * {@see self::purge_transients()}; what remains for the sweep is the
	 * dynamically-keyed checksum and original-file transients, which under a persistent object cache
	 * are left to TTL-expire since they have no enumerable key list.
	 */
	private function purge_options(): void {
		global $wpdb;

		$prefix_like                 = $wpdb->esc_like( DURABL_PREFIX ) . '%';
		$transient_like              = $wpdb->esc_like( '_transient_' . DURABL_PREFIX ) . '%';
		$transient_timeout_like      = $wpdb->esc_like( '_transient_timeout_' . DURABL_PREFIX ) . '%';
		$site_transient_like         = $wpdb->esc_like( '_site_transient_' . DURABL_PREFIX ) . '%';
		$site_transient_timeout_like = $wpdb->esc_like( '_site_transient_timeout_' . DURABL_PREFIX ) . '%';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$prefix_like,
				$transient_like,
				$transient_timeout_like,
				$site_transient_like,
				$site_transient_timeout_like
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * The multisite counterpart to {@see self::purge_options()}: drop every
	 * `durabl_`-prefixed `wp_sitemeta` row — where every network-scoped value
	 * lives ({@see NetworkOptions}): the installation token and webhook secret (when
	 * the best-effort panel disconnect failed and left them stored),
	 * `plugin_instance_id`, the entitlement snapshots, the proxy topology, and the
	 * `network_options_migrated` marker, whose survival would suppress the fresh
	 * copy-up a reinstall depends on. No-op on single-site, where all of these live in
	 * `wp_options` and the sweep above already removed them.
	 *
	 * **Not scoped by `site_id`**, and that matches the reach of everything else here:
	 * deleting the plugin removes its files for every network at once, so every
	 * network's rows are dead rows, and the blog walk is {@see NetworkSites::INSTALL}
	 * for the same reason. Scoping this to the current network would strand another
	 * network's token and `network_options_migrated` marker in `sitemeta` — the marker
	 * being exactly what suppresses a reinstall's copy-up. The `meta_key` patterns are
	 * anchored and `esc_like()`-escaped, so nothing outside the plugin's own prefix is
	 * ever matched.
	 *
	 * Network state only, so it runs once — the per-blog `wp_{n}_options` rows are
	 * swept by {@see self::purge_blog()}, once per blog, with no overlap.
	 *
	 * The cache eviction afterwards matters under a persistent object cache:
	 * the `site-options` group holds copies of everything this request primed or
	 * read (token included), and rows deleted straight from the DB would live on
	 * there — {@see NetworkOptions::unprime()} is the coherent primitive for
	 * exactly that eviction.
	 */
	private function purge_network_options(): void {
		if ( ! is_multisite() ) {
			return;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `meta_key` LIKE %s OR `meta_key` LIKE %s OR `meta_key` LIKE %s',
				$wpdb->sitemeta,
				$wpdb->esc_like( DURABL_PREFIX ) . '%',
				$wpdb->esc_like( '_site_transient_' . DURABL_PREFIX ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_' . DURABL_PREFIX ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( NetworkOptionsMigrator::keys() as $key ) {
			NetworkOptions::unprime( $key );
		}
		NetworkOptions::unprime( NetworkOptionsMigrator::OPTION_MIGRATED );

		// The `last_run` markers are swept by the prefix `LIKE` above but are not in
		// `keys()` (they never lived per blog — see NetworkJobGuard::marker_keys()), so
		// their cache entries need evicting here or a reinstall would read "just ran".
		foreach ( NetworkJobGuard::marker_keys() as $key ) {
			NetworkOptions::unprime( $key );
		}

		// Born network-scoped, so absent from `keys()` too. A surviving `built` marker
		// would tell a reinstall its edge index is complete; the others would hand it
		// a previous installation's unlink, first-run, WAF fallback, WAF move or
		// local-copy state or account email, and a surviving
		// upload-check switch would arm the gate before any signature catalogue exists,
		// refusing every script upload. The lockout list and the undeclared-proxy record
		// would show a reinstall lockouts and a proxy warning
		// it never had, the new-device alert switch would email administrators on a
		// reinstall where nobody turned it on, and the reminder record would hide the To
		// do card's reminder task for a week. The crawler IP codes would describe a
		// database the private-tree purge has just deleted, a surviving disk-usage
		// or database-storage checkpoint would read as a calculation still running,
		// the Cache headers edge rule record would name a rule of a zone the
		// reinstall never bound, the full content pass date would spare a
		// reinstall's first scan the read of every file, the CDN file-table binding
		// would name a table the schema drop has just removed, and the SFTP host-key
		// pin a server a reinstall must trust afresh, the migration failure
		// would report a failed database update the reinstall never had, and the
		// subscription standing would hand a fresh install the previous one's partner
		// key (no purchase offers) or scheduled end (no Plugins warning).
		$born_network = array(
			EdgeCoverage::OPTION,
			EdgeCoverage::OPTION_BUILT,
			InstallationState::OPTION_CONNECTED_AT,
			InstallationState::OPTION_ACCOUNT_EMAIL,
			InstallationState::OPTION_MIN_VERSION,
			DomainState::OPTION_UNLINKED,
			OnboardingService::OPTION_STATE,
			WafEnforcementService::OPTION_LAPSED_SINCE,
			WafHandoverService::OPTION_STATE,
			WafLocalMirror::OPTION_STATE,
			WafLocalMirror::OPTION_RESYNC,
			UploadValidationService::OPTION_ENABLED,
			ScanBlockAccessService::OPTION_BLOCKED,
			LockoutIndex::OPTION,
			PublicSuffixListService::OPTION_LIST,
			UndeclaredProxySignal::OPTION,
			GeneralPolicy::OPTION_NEW_DEVICE_ALERT,
			Heartbeat::OPTION_LAST_ATTEMPT,
			IpBlacklistKeyLink::OPTION_UNLINK_UNCONFIRMED,
			PendingRevoke::OPTION,
			CrawlerIpDatabaseInstaller::OPTION_CODES,
			BlockedCrawlersService::OPTION_SYNCED,
			CrawlerBlockResponse::OPTION_SYNCED,
			ManagedRobotsTxt::OPTION,
			ManagedRobotsTxt::OPTION_SYNCED,
			LoginSecurityReminderService::OPTION_REMINDED,
			SslLabsService::OPTION_ASSESSMENT,
			SslLabsService::OPTION_REPORT,
			SecurityTasksService::OPTION_COVERAGE,
			SecurityTasksService::OPTION_DISMISSED,
			SecurityTasksService::OPTION_SUPPRESSED,
			CdnSettingsService::OPTION_FILES_STORAGE,
			CdnSettingsService::OPTION_HOST_KEY,
			CdnSettingsService::OPTION_SFTP_PASSWORD,
			CdnSettingsService::OPTION_LINKS_READY,
			CdnSettingsService::OPTION_LINKS_PENDING,
			CdnCssOrigins::OPTION,
			RemoteAnalysisPreview::OPTION,
			ScanStatus::OPTION_RETAINED,
			ScanLockGuard::OPTION_STOPPED_STEP,
			ActionLogsService::OPTION_MODE,
			ActionLogsService::OPTION_RETENTION_DAYS,
			ActionLogsShipper::OPTION_LOG_CURSOR,
			ActionLogsShipper::OPTION_LOGIN_CURSOR,
			DiskUsageService::OPTION_RESULT,
			DiskUsageService::OPTION_STATE,
			DiskUsageService::OPTION_CHANGED,
			DatabaseStorageService::OPTION_RESULT,
			DatabaseStorageService::OPTION_STATE,
			BackupDirectory::OPTION,
			DatabaseBackupService::OPTION_SCHEDULE,
			EdgeRule::OPTION,
			ContentRulesets::OPTION_FULL_PASS_AT,
			LockoutSettings::OPTION_MESSAGE_UPDATED_AT,
			DetectProxyService::OPTION_LAST_CHECK,
			Migrator::OPTION_FAILURE,
			SubscriptionStanding::OPTION,
		);
		foreach ( $born_network as $key ) {
			NetworkOptions::unprime( $key );
		}
	}

	/**
	 * Drop every `durabl_`-prefixed user meta row — the login stamp
	 * (`durabl_last_login`, written in {@see \Durabl\Plugin\Plugin::record_user_login()},
	 * read by the suspicious-admin scan check), the two an account's passkeys need
	 * ({@see \Durabl\Plugin\LoginSecurity\PasskeyPolicy}: its user handle and
	 * whether it still accepts a password) and the per-administrator notice
	 * dismissals ({@see \Durabl\Plugin\Admin\CriticalFindingsNotice::META_DISMISSED_RUN},
	 * {@see \Durabl\Plugin\Admin\CriticalFindingsNotice::META_DISMISSED_INCREMENTAL},
	 * {@see \Durabl\Plugin\Service\WafEnforcementService::META_DISMISSED}). The
	 * anchored `LIKE` sweep covers any plugin meta added later too, which is why a
	 * new key needs nothing here. This lives in `wp_usermeta`, which the
	 * {@see self::purge_options()} sweep over `wp_options` does not reach, so it
	 * needs its own statement or the meta would survive uninstall on every user.
	 *
	 * The meta key is built from `DURABL_PREFIX` rather than
	 * `DURABL_LAST_LOGIN_META_KEY` because that constant is defined in the
	 * bootstrapped plugin file, which the uninstall entry point never loads.
	 */
	private function purge_user_meta(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- prepared by Sql::prepare().
		$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $wpdb->usermeta, $wpdb->esc_like( DURABL_PREFIX ) . '%' ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Core asks for the support check first: an object cache without group
		// flushing (every one before WordPress 6.1, and some persistent drop-ins
		// since) answers wp_cache_flush_group() with a _doing_it_wrong() notice,
		// which under WP_DEBUG_DISPLAY lands in the delete-plugin AJAX body.
		if ( Cache::supports( 'flush_group' ) ) {
			Cache::flush_group( 'user_meta' );
		}
	}
}
