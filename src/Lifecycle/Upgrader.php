<?php

namespace Durabl\Plugin\Lifecycle;

use Durabl\Plugin\Waf\FirewallOverride;
use Durabl\Plugin\Waf\OriginLock;
use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\CacheHeaders\CacheHeaderSettings;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Cron\Heartbeat;
use Durabl\Plugin\Hardening\FolderProtection;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\VisitorLockout\LockoutSettings;
use Durabl\Plugin\Hardening\SecurityHeaderSettings;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Logging\LogsDirectory;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaPolicy;
use Durabl\Plugin\Repository\Query\BlogDataPurger;
use Durabl\Plugin\Repository\ScanIncrementalFindingsRepository;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Scanner\MalwareSignaturesProvider;
use Durabl\Plugin\Scanner\SignatureDescriptions;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Service\BlockedCrawlersService;
use Durabl\Plugin\Service\CdnSettingsService;
use Durabl\Plugin\Service\DetectProxyService;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Service\WafHandoverService;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Waf\BlockMessage;
use Durabl\Plugin\Waf\BlockPageBranding;
use Durabl\Plugin\Service\CrawlerBlockResponse;
use Durabl\Plugin\Waf\Challenge\ChallengeService;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the once-per-version catch-up that {@see Activator} cannot, because
 * WordPress fires the activation hook only on (re)activation — never on a plain
 * plugin update (auto-update, "Update now", or overwriting the files). Without
 * this, an update that adds or renames a recurring job leaves the new job
 * unscheduled until someone manually reactivates the plugin.
 *
 * Hooked on `init` (see {@see \Durabl\Plugin\Plugin::init()}). It compares
 * the stored plugin version against DURABL_PLUGIN_VERSION and, on a mismatch,
 * re-books every recurring job via CronRegistry::schedule_all() — which is
 * idempotent (each installer guards with wp_next_scheduled), so it both
 * schedules anything new and re-books anything missing — seeds any option a later
 * release added (same reason: `Activator` does not run on an update), then stamps
 * the current version.
 *
 * **On a version match it is not a no-op any more.** That sweep only runs once per
 * release, so an event lost *between* releases (a DB imported from another
 * environment, another plugin clearing `cron`, a manual `wp cron event delete`)
 * used to stay lost until the next update — silently, for the heartbeat, which
 * carries the hourly entitlement refresh. The hot path now ends in
 * {@see CronRegistry::ensure_scheduled()}, which re-books that one job if it is
 * gone; see there for why the rest are deliberately left out and why the check is
 * cheap enough to run on every request.
 *
 * It is also where a blog that **never ran activation** is caught up — the case a
 * network creates: past `wp_is_large_network()` activation provisions only the blog
 * it runs on, and a blog added while the plugin was inactive is never handed to
 * `wp_initialize_site`. An absent version stamp is the marker for it, and
 * {@see SiteProvisioner::provision()} the repair.
 *
 * This is the home for any future per-version upgrade step that is NOT a DB
 * schema change (those belong to numbered migrations via
 * {@see \Durabl\Plugin\Migration\Migrator}).
 */
class Upgrader {

	/**
	 * Single source of truth for the stored plugin-version option. {@see Activator}
	 * stamps it on activation; this class stamps it after an update-time upgrade.
	 *
	 * **Network-scoped**, because what it gates is: the plugin files are one copy for
	 * the whole network, so "this build's upgrade work has been done" is a fact about the
	 * network. Its per-blog half is {@see self::OPTION_VERSION_BLOG}.
	 */
	public const OPTION_VERSION = DURABL_PREFIX . 'version';

	/**
	 * Per-blog echo of {@see self::OPTION_VERSION}: "this blog has done its own share of
	 * this build's upgrade work."
	 *
	 * Needed because the upgrade sweep is not one job but two. Booking cron events
	 * touches the *blog's* `cron` option, repairing an autoload flag touches the blog's
	 * `wp_options`, and seeding a newly added default writes a per-blog row — none of
	 * which the first blog to notice the new version can do on behalf of the others. With
	 * only a network stamp, blog 1 would sweep and blogs 2..n would never book a cron
	 * again. Autoloaded, and read on every request, so the steady state costs nothing.
	 */
	public const OPTION_VERSION_BLOG = DURABL_PREFIX . 'version_blog';

	/**
	 * Marks the one-time loopback-secret rotation as done. A dedicated marker, not
	 * the version stamp: this must happen once in the plugin's life, not on every
	 * update — rotating routinely would cost an in-flight scan a step for nothing.
	 *
	 * **Network-scoped** ({@see NetworkOptions}), like the secret it guards: per-blog
	 * markers on a network would each retire the one shared key in turn, so every
	 * blog's first upgrade would kill an in-flight scan.
	 */
	public const OPTION_LOOPBACK_ROTATED = DURABL_PREFIX . 'loopback_secret_rotated';

	/**
	 * Marks the one-time removal of rows stamped with owner `0` as done.
	 *
	 * **Network-scoped**, and claimed only once the sweep reports it finished: the rows it
	 * removes are what a build that wrote before `BlogScope::assert_owner()` existed left in
	 * the blog-scoped tables, and retiring the repair half-done would leave the rest for good.
	 */
	public const OPTION_UNOWNED_PURGED = DURABL_PREFIX . 'unowned_rows_purged';

	/**
	 * Marks the one-time removal of the signature descriptions an earlier build stored, in the
	 * catalogue cache and in the findings, as done. Network-scoped and claimed only once both
	 * writes held, like {@see self::OPTION_UNOWNED_PURGED}.
	 */
	public const OPTION_SIGNATURE_DESCRIPTIONS_PURGED = DURABL_PREFIX . 'signature_descriptions_purged';

	/**
	 * Serialises {@see self::upgrade_network()} network-wide. Taken fail-fast: every request
	 * arriving between the file swap and the version stamp reaches it on `init`, and making
	 * each of them wait on a holder that is sweeping six tables would stall the site instead.
	 */
	private const NETWORK_LOCK_NAME = 'network_upgrade';

	/** @var CronRegistry */
	private $cron;
	/** @var SiteProvisioner */
	private $provisioner;
	/** @var ScanIssuesRepository */
	private $issues;
	/** @var ScanIncrementalFindingsRepository */
	private $incremental_findings;

	public function __construct(
		CronRegistry $cron,
		SiteProvisioner $provisioner,
		ScanIssuesRepository $issues,
		ScanIncrementalFindingsRepository $incremental_findings
	) {
		$this->cron                 = $cron;
		$this->provisioner          = $provisioner;
		$this->issues               = $issues;
		$this->incremental_findings = $incremental_findings;
	}

	public function run(): void {
		// Ahead of the version check on purpose. A single site converted to multisite
		// after it was already connected raises no activation event and bumps no
		// version, so the copy-up into network scope cannot live in the mismatch
		// branch below — it would never run. Guarded by its own one-time network
		// marker; on single-site it is a bare `is_multisite()` call.
		NetworkOptionsMigrator::run_once();

		$network_pending = NetworkOptions::get( self::OPTION_VERSION ) !== DURABL_PLUGIN_VERSION;
		$stored_blog     = get_option( self::OPTION_VERSION_BLOG );
		$blog_pending    = DURABL_PLUGIN_VERSION !== $stored_blog;

		// Another request holds the network half: stop before the blog half, whose
		// defaults seeding would otherwise claim network keys ahead of that holder's
		// copy-up and stamp this blog as done. The next request finds the build stamped.
		if ( $network_pending && ! $this->upgrade_network() ) {
			return;
		}

		// No blog stamp at all means this blog never completed activation. On a network
		// that is a normal state, not a corruption: a network too large to walk
		// ({@see NetworkSites::each_blog()}) activates only the blog the request runs
		// on, and a blog created while the plugin was inactive gets no
		// `wp_initialize_site` provisioning either. Without this the blog would get its
		// schema (`Migrator::maybe_upgrade_db()` runs on `init`) but none of the seeded
		// defaults, so it is the catch-all — once per blog, since
		// {@see SiteProvisioner::provision()} stamps the blog's version. The upgrade
		// sweep below would be the wrong repair: it re-books cron and seeds one screen's
		// options, on a blog that has neither.
		if ( false === $stored_blog || '' === $stored_blog ) {
			$this->provisioner->provision();

			return;
		}

		if ( $blog_pending ) {
			$this->upgrade_blog();
		}

		if ( $network_pending || $blog_pending ) {
			// A full sweep just ran, so there is nothing left for the watchdog.
			return;
		}

		$this->cron->ensure_scheduled();
	}

	/**
	 * The half that must happen exactly once for the whole network: anything writing
	 * network-scoped state or touching the shared filesystem.
	 *
	 * Serialised, because the gate is the version stamp and the stamp goes last (so a
	 * failure leaves the work pending rather than recording it as done): every request
	 * between the file swap and that write reads "pending", and unserialised they would all
	 * run the copy-up — which `NetworkOptionsMigrator::run_once()` takes a lock for, since
	 * an absent key makes `update_site_option()` a read-then-insert into `wp_sitemeta` with
	 * no unique index — and all sweep for unowned rows, each a scan of six tables the
	 * request path writes to, holding next-key locks on them.
	 *
	 * The lock is fail-fast, the {@see \Durabl\Plugin\Cron\NetworkJobGuard} shape: a
	 * request that finds it held skips the network half, and the holder's stamp retires it
	 * for everyone. Only when the lock is refused **with no holder** — a server without
	 * usable advisory locks — does the request run it unserialised, as before: the loopback
	 * rotation inside must not be lost on such a host (see
	 * {@see self::rotate_loopback_secret_once()}), and repeating the rest is the old cost.
	 *
	 * @return bool False only when another request holds the network half right now.
	 */
	private function upgrade_network(): bool {
		if ( null !== NamedLock::with_network(
			self::NETWORK_LOCK_NAME,
			0,
			function (): bool {
				return $this->upgrade_network_once();
			}
		) ) {
			return true;
		}

		if ( NamedLock::held_network( self::NETWORK_LOCK_NAME ) ) {
			return false;
		}

		$this->upgrade_network_once();

		return true;
	}

	/**
	 * One pass of the network half. Returns whether it ran (never `null`, so a refused lock
	 * cannot be mistaken for a pass that returned nothing).
	 */
	private function upgrade_network_once(): bool {
		// `run()` decided "pending" from this request's snapshot, primed at `plugins_loaded`;
		// the lock may be free only because a holder has just stamped the build and released
		// it. Re-read before redoing its work.
		NetworkOptions::unprime( self::OPTION_VERSION );
		if ( NetworkOptions::get( self::OPTION_VERSION ) === DURABL_PLUGIN_VERSION ) {
			return false;
		}

		$this->rotate_loopback_secret_once();
		$this->purge_unowned_rows_once();
		$this->purge_signature_descriptions_once();

		// The log tree is one directory under `wp-content`, shared by the network. A build
		// that wrote it at the guessable `logs/` left files there; idempotent, so every
		// later release pays one `is_dir()`.
		LogsDirectory::adopt_legacy();

		// A build that moved another option into network scope has to copy its value up,
		// and `NetworkOptionsMigrator::run_once()` cannot: its one-time marker was stamped
		// by an earlier build that knew fewer keys. Re-running the copy here is what makes
		// "a release added keys" self-healing — it is idempotent and only ever fills a key
		// the network does not have yet, so an install that is already complete pays one
		// cheap read per key, once per release. Single-site returns immediately.
		NetworkOptionsMigrator::migrate();

		// After the copy-up, so a network reads the list it now owns.
		BlockedCrawlersService::migrate_stored_codes();

		// An earlier build recorded the blocklist as moved on a plan without Crawl
		// Control without pushing it: book the push before the mirror may follow the zone.
		WafHandoverService::reopen_unpushed_crawlers();

		// A release adding a network option seeds it here: Activator does not run on
		// an update. The switch is read on every request of a proxied site.
		OriginLock::create_defaults();
		FirewallOverride::create_defaults();
		ScanGeneral::seed_hardening_options();
		CdnSettingsService::seed_content_scope();
		CdnSettingsService::seed_auto_sync();
		LiveTrafficSettingsService::raise_legacy_max_rows();

		// A release may change the folder protection rules or the folders they cover;
		// the scanner accepts `wp-includes/.htaccess` only while it holds the current
		// rules. A file that already holds them is not rewritten.
		if ( HardeningSettings::enabled( HardeningSettings::PROTECT_SYSTEM_FOLDERS )
			&& FolderProtection::supported()
			&& ! FolderProtection::apply() ) {
			Logger::log_warning(
				'The folder protection rules could not be updated to this release. A file that was not rewritten keeps the rules it had.',
				array( 'reason' => FolderProtection::refusal() ?? 'not_written' )
			);
		}

		// The heartbeat booked in upgrade_blog() must not be swallowed by the
		// network's hourly window: the new build may ask for something new.
		Heartbeat::release_network_lease();

		NetworkOptions::update( self::OPTION_VERSION, DURABL_PLUGIN_VERSION, true );

		return true;
	}

	/**
	 * The half every blog has to do for itself, because every step of it writes
	 * per-blog state: the blog's `cron` option, the blog's autoload flags, the blog's
	 * option rows.
	 */
	private function upgrade_blog(): void {
		// Idempotent: books anything new (e.g. a newly added recurring job) and
		// re-books anything missing, without duplicating events already scheduled.
		$this->cron->schedule_all();

		// The trusted-proxy presets would otherwise wait for the daily tick booked a
		// day ahead: an update never runs Activator, whose due-now fetch is the only
		// other early one. After schedule_all() and on its own arguments, so the daily
		// booking above is unaffected. No cron nudge: this runs on `init`, and the
		// request spawns the cron runner at `wp_loaded`. On a network every blog books
		// it and NetworkJobGuard collapses them into one fetch.
		DetectProxyService::schedule_presets_refresh_soon();

		// Same for the heartbeat: what a new build asks the panel for (origin auth
		// keys, for one) would otherwise wait for the next hourly tick.
		wp_schedule_single_event( time(), Heartbeat::HEARTBEAT_HOOK );

		// Idempotent too: repairs the autoload flag on options whose read frequency
		// the stored value no longer matches.
		ChallengeService::ensure_enabled_autoloaded();

		// Seeds any switch on this screen that a *later* release added — an
		// update never runs Activator, so a new option's row simply does not
		// exist. That is not merely cosmetic: `StaticAssetProxy` reads two of
		// them at `plugins_loaded` on every request, and a missing row is absent
		// from `alloptions`, so without a persistent object cache each request
		// pays its own SELECT for it. `add_option()` never overwrites an existing
		// value, so a site that has configured these keeps its settings.
		LiveTrafficSettingsService::create_defaults();

		// The same shape for the application-password switch, which core's
		// `determine_current_user` path asks about on nearly every request, and
		// for the block message and the branding switch every block page reads.
		LoginHardening::create_defaults();
		BlockMessage::create_defaults();
		BlockPageBranding::create_defaults();
		CrawlerBlockResponse::create_defaults();

		// And for the two reCAPTCHA keys a protected form reads on render, the Cache
		// headers settings, the Site Hardening switches and the security header
		// policies every request reads.
		RecaptchaPolicy::create_defaults();
		CacheHeaderSettings::create_defaults();
		HardeningSettings::create_defaults();
		LockoutSettings::create_defaults();
		SecurityHeaderSettings::create_defaults();

		update_option( self::OPTION_VERSION_BLOG, DURABL_PLUGIN_VERSION, true );
	}

	/**
	 * Retires a loopback secret that may have leaked, exactly once per install: the
	 * raw secret used to be the `X-TM-Loopback` header value, so an edge/CDN that
	 * fronted this domain may hold a copy — and that copy is an eight-layer WAF
	 * bypass until the key changes. Deriving tokens stops new leaks; only new key
	 * material kills an old one.
	 *
	 * The marker is guard and stamp in one, but on a network it cannot carry
	 * exclusivity by itself, so the claim goes through {@see NetworkOptions::claim()} —
	 * two requests both stamping it would rotate twice, and the second rotation retires
	 * the *fresh* key the first one minted.
	 *
	 * Its un-serialised fallback can still let both report `claimed`, and that is the
	 * right trade: never retiring a key that may have leaked to an edge/CDN — a
	 * standing eight-layer WAF bypass — is far worse than a double rotation, which
	 * costs an in-flight scan one step.
	 */
	private function rotate_loopback_secret_once(): void {
		if ( NetworkOptions::claim( self::OPTION_LOOPBACK_ROTATED, 1, false )['claimed'] ) {
			LoopbackDetector::rotate_secret();
		}
	}

	/**
	 * Clear out rows nobody owns, once per installation.
	 *
	 * The marker is checked *and* stamped after the fact, the opposite way round from the
	 * secret rotation above: claiming first would retire a repair that then failed half-way
	 * for good. Exclusivity comes from the network lock around {@see self::upgrade_network()}
	 * instead, not from the marker — so the check un-primes first, like every decision taken
	 * after a lock wait.
	 */
	private function purge_unowned_rows_once(): void {
		NetworkOptions::unprime( self::OPTION_UNOWNED_PURGED );
		if ( '' !== (string) NetworkOptions::get( self::OPTION_UNOWNED_PURGED, '' ) ) {
			return;
		}

		if ( array() === BlogDataPurger::purge_unowned()['failed'] ) {
			NetworkOptions::update( self::OPTION_UNOWNED_PURGED, 1, false );
		}
	}

	/**
	 * Remove the signature descriptions an earlier build stored, once per installation.
	 *
	 * They are part of Deep File Inspection and are no longer stored: the catalogue cache
	 * keeps none and a finding's text is rebuilt on output
	 * ({@see \Durabl\Plugin\Scanner\SignatureDetailsGate}), so a site without the
	 * capability must not keep the copies that build wrote. Stamped after the fact, like
	 * {@see self::purge_unowned_rows_once()}, so a failed write is retried on the next update.
	 *
	 * A site that holds the capability gets its descriptions from their own route
	 * ({@see SignatureDescriptions}), which nothing has downloaded yet on this update. The
	 * refresh is booked, never run here, so the findings show their descriptions again with the
	 * next cron run instead of the next hourly heartbeat, and the update makes no panel request.
	 */
	private function purge_signature_descriptions_once(): void {
		NetworkOptions::unprime( self::OPTION_SIGNATURE_DESCRIPTIONS_PURGED );
		if ( '' !== (string) NetworkOptions::get( self::OPTION_SIGNATURE_DESCRIPTIONS_PURGED, '' ) ) {
			return;
		}

		MalwareSignaturesProvider::forget_cached_descriptions();

		$issues     = $this->issues->clear_catalogue_signature_messages();
		$monitoring = $this->incremental_findings->clear_catalogue_signature_messages();
		if ( $issues && $monitoring ) {
			NetworkOptions::update( self::OPTION_SIGNATURE_DESCRIPTIONS_PURGED, 1, false );
		}

		if ( AccessGate::feature( FeaturesState::FILE_INSPECTION ) ) {
			SignatureDescriptions::schedule_refresh();
		}
	}
}
