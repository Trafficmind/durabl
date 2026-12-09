<?php

namespace Durabl\Plugin\Lifecycle;

// Placed before the imports: Plugin Check looks for the guard in the first 50 lines only.
defined( 'ABSPATH' ) || exit;

use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\IpBlacklistKeyLink;
use Durabl\Plugin\Access\IpBlacklistKeyRefusal;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\OriginAuthKeys;
use Durabl\Plugin\Access\PlanSnapshot;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Access\SubscriptionState;
use Durabl\Plugin\Access\SubsiteAccessPolicy;
use Durabl\Plugin\Access\WebhookSecretState;
use Durabl\Plugin\CacheHeaders\CacheHeaderSettings;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Cron\CdnAutoSync;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\Hardening\SecurityHeaderSettings;
use Durabl\Plugin\Installer\DomainBlocklistInstaller;
use Durabl\Plugin\Logging\LogsDirectory;
use Durabl\Plugin\LoginSecurity\CustomLogin\CustomLoginSettings;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaPolicy;
use Durabl\Plugin\Migration\Migrator;
use Durabl\Plugin\Notifications\DeliveryStatus;
use Durabl\Plugin\Notifications\Events\Firewall\IpBlockMemory;
use Durabl\Plugin\Notifications\Events\AlertDigest;
use Durabl\Plugin\Notifications\Events\AlertLimiter;
use Durabl\Plugin\Notifications\Events\Reports\ReportSender;
use Durabl\Plugin\Notifications\Events\Site\SslExpiryWatch;
use Durabl\Plugin\Scanner\Notifications\ScanEventNotifier;
use Durabl\Plugin\Scanner\Notifications\NewFindings;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\Firewall\FirewallWatch;
use Durabl\Plugin\Service\BlockedCrawlersService;
use Durabl\Plugin\Service\CdnBackgroundScanService;
use Durabl\Plugin\Service\CdnRemoteChangesService;
use Durabl\Plugin\Service\CdnSettingsService;
use Durabl\Plugin\Service\CdnSyncService;
use Durabl\Plugin\RequestLog\IgnoreRules;
use Durabl\Plugin\RequestLog\StaticAssetProxy;
use Durabl\Plugin\Scanner\AdminUserMonitor;
use Durabl\Plugin\Scanner\MalwareSignaturesProvider;
use Durabl\Plugin\Scanner\Reputation\ReputationStore;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\SignatureDescriptions;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Service\DbMaintenanceService;
use Durabl\Plugin\Service\DetectProxyService;
use Durabl\Plugin\Service\DomainSettingsService;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Service\OWASPSettingsService;
use Durabl\Plugin\Service\TrafficmindService;
use Durabl\Plugin\Service\WebAnalyticsService;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\TrafficmindProbe;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;
use Durabl\Plugin\VisitorLockout\LockoutSettings;
use Durabl\Plugin\Waf\BlockMessage;
use Durabl\Plugin\Waf\BlockPageBranding;
use Durabl\Plugin\Service\CrawlerBlockResponse;
use Durabl\Plugin\Waf\Challenge\ChallengeService;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;
use Durabl\Plugin\Waf\FirewallOverride;
use Durabl\Plugin\Waf\OriginLock;

/**
 * Lifts the options that became network-scoped ({@see NetworkOptions}) out of the
 * main site's `wp_options` and into the network, once per network.
 *
 * The case it exists for is the site that was **already connected before multisite
 * was switched on** (`WP_ALLOW_MULTISITE` flipped later): there is no activation
 * event at all — the old `wp_options` simply becomes blog 1's table — so the
 * identity would read empty from network scope and the plugin would offer a second
 * OAuth connect and mint a second `plugin_instance_id`, which is a genuine orphan
 * installation on the panel. Driven from {@see Upgrader::run()} (hooked on `init`,
 * and unlike the rest of that method it must run on a version *match* too: a
 * multisite conversion bumps no version) and from {@see Activator::run()}.
 *
 * Rules, all three load-bearing:
 *
 *  - **Idempotent.** A key that already holds a network value is never touched, so
 *    a second run — or an activation racing the `init` pass — changes nothing.
 *  - **Copy up, never move.** The per-blog rows are deliberately left in place. A
 *    failed copy followed by a delete is unrecoverable, while dead rows cost
 *    nothing, and uninstall sweeps them — the network rows once and every blog's
 *    `wp_options` in its own pass ({@see Uninstaller}). The one thing that leftover
 *    source row costs is a key a user action can *clear* while the plugin stays
 *    installed: {@see self::migrate()} re-runs on every version bump, so such a key
 *    must be cleared through {@see NetworkOptions::purge()}, which takes the main
 *    site's row with it, or the next update copies the cleared value back up.
 *  - **Multisite-only.** On single-site the network option *is* the per-blog option,
 *    so there is nothing to copy — which is why autoload, the one thing the two
 *    scopes do not share ({@see NetworkOptions::update()}), is never this class's
 *    concern; it is stated at each owner's own write instead.
 */
final class NetworkOptionsMigrator {

	/**
	 * One-time marker, itself network-scoped. A dedicated marker rather than the
	 * version stamp, for the same reason {@see Upgrader::OPTION_LOOPBACK_ROTATED} is
	 * one: this happens once in a network's life, not once per release.
	 */
	public const OPTION_MIGRATED = DURABL_PREFIX . 'network_options_migrated';

	/**
	 * Per-blog echo of {@see self::OPTION_MIGRATED}, autoloaded, and the only thing
	 * {@see self::run_once()} reads on the hot path. The network marker cannot be
	 * autoloaded — `sitemeta` has no such column and `wp_load_core_site_options()`
	 * primes a fixed core list only — so consulting it per request costs every
	 * front-end request on every network an uncached `SELECT`. This one rides along
	 * in `alloptions`, and each blog stamps its own once the network copy-up is known
	 * to be done.
	 */
	public const OPTION_MIGRATED_BLOG = DURABL_PREFIX . 'network_options_migrated_blog';

	/**
	 * {@see NamedLock} name serialising the copy-up itself. Taken **network-wide**
	 * ({@see NamedLock::with_network()}): the requests that duplicate `sitemeta` rows
	 * here are concurrent first-conversion requests *from different blogs*, and
	 * {@see NamedLock::with()} folds in the current blog's prefix — so on a
	 * subfolder/subdomain network each blog would take a lock of its own and the
	 * serialisation this exists for would never happen.
	 */
	private const COPY_LOCK_NAME = 'network_options_migrate';

	/**
	 * Seconds a waiting request gives the holder to finish the copy. Generous next to
	 * the ~26 cheap queries the loop runs, because falling back early is what this
	 * lock exists to avoid.
	 */
	private const COPY_LOCK_TIMEOUT_SECONDS = 10;

	/**
	 * Network transient set when an attempt copied nothing, suppressing the next one
	 * until it expires. See {@see self::RETRY_BACKOFF_SECONDS} for why. Public so
	 * {@see Uninstaller::purge_transients()} can delete it by key — on single-site it
	 * is an `_site_transient_*` row in `wp_options`, under an object cache a cache
	 * entry, and neither is reached by the plain-transient teardown.
	 */
	public const RETRY_TRANSIENT = DURABL_PREFIX . 'network_options_migrate_retry';

	/**
	 * How long a failed attempt is allowed to suppress the retry.
	 *
	 * Unthrottled, the retry is a permanent per-request tax on the one case it was
	 * added for: a network that cannot be resolved at all (corrupt `wp_site` row,
	 * misconfigured `SITE_ID_CURRENT_SITE`) fails identically on every request, and the
	 * block it retries costs an uncached `sitemeta` SELECT plus a `GET_LOCK()` round
	 * trip — on which two overlapping requests serialise, one of them blocking up to
	 * {@see self::COPY_LOCK_TIMEOUT_SECONDS}. A minute is far shorter than any plausible
	 * repair, so nothing is lost by waiting it out.
	 */
	private const RETRY_BACKOFF_SECONDS = MINUTE_IN_SECONDS;

	/**
	 * Every key that moved to network scope — the canonical inventory, with two
	 * consumers: the copy-up loop below and the `sitemeta` sweep in
	 * {@see Uninstaller::purge_network_options()}. A new network-scoped key that is not
	 * added here still resolves; it is simply never copied up on a multisite conversion.
	 *
	 * **The request-path prime reads {@see self::prime_keys()}, not this list.** Adding a
	 * key here does not put it in that query, and is not meant to: half of what follows is
	 * only ever read from an admin screen or a cron body, and some of it is large.
	 *
	 * A flat list, deliberately carrying no per-key autoload flag: this only ever runs
	 * under multisite (see {@see self::migrate()}), where `sitemeta` has no autoload
	 * column and {@see NetworkOptions::update()} ignores the flag — so a flag here
	 * would be unreachable and untestable, and could be wrong without anything
	 * noticing. Autoload is stated where it is honoured: at each owner's own write.
	 *
	 * @return string[]
	 */
	public static function keys(): array {
		return array_merge(
			array(
				// Schema and build state. Both describe the installation, not a blog: there is
				// one set of tables per network and one copy of the plugin files. Listed here
				// for the prime above as much as for the copy-up — `Migrator` reads the schema
				// version on `init` on every request, and `Upgrader` reads the build stamp.
				Migrator::OPTION_SCHEMA_VERSION,
				Upgrader::OPTION_VERSION,
				// Identity and deployment config.
				InstallationTokenState::OPTION_TOKEN,
				InstallationTokenState::OPTION_RECONNECT_REQUIRED,
				// With the token, or a converted site would read every uninstall as a copy's.
				InstallationTokenState::OPTION_HOME_HASH,
				TrafficmindService::OPTION_PLUGIN_INSTANCE_ID,
				ApiClient::OPTION_BASE_URL,
				WebhookSecretState::OPTION_SECRET,
				ConsentService::OPTION_CONSENTS,
				// The restricted key travels with its registration: on a network born as
				// one the copy-up finds no per-blog row, but a single site converted into
				// a network carries them up together. The state alone would read
				// "registered" with no key to send — every request refused, and no
				// registration ever booked again. The IP blacklist's link names that
				// registration, and its refusal the key, so both go with them. Only the
				// state and the refusal are primed (below).
				RestrictedKey::OPTION_KEY,
				RestrictedKey::OPTION_REGISTRATION,
				IpBlacklistKeyLink::OPTION_LINKED,
				IpBlacklistKeyRefusal::OPTION,
				// The bound zone. One network binds one zone (the panel hangs the binding
				// off the installation too), so a converted single site must carry its
				// binding up with its token — without it every blog, main site included,
				// would read "no domain registered" and offer to connect one again. The
				// per-blog assignment *status* is not here: it stays each blog's own
				// ({@see \Durabl\Plugin\Access\DomainState::OPTION_STATUS}).
				DomainState::OPTION_DOMAIN_ID,
				// When that zone was linked; it travels with the binding.
				DomainState::OPTION_LINKED_AT,
				// Entitlements and installation flags — all fed by the heartbeat.
				FeaturesState::OPTION_FEATURES,
				PlanSnapshot::OPTION_PLAN_FEATURES,
				SubscriptionState::OPTION_SUBSCRIPTION,
				InstallationState::OPTION_SUSPICIOUS,
				InstallationState::OPTION_DOMAIN_CONFLICT,
				InstallationState::OPTION_LAST_SYNC,
				// How much of the plugin a subsite administrator is offered. One network, one
				// answer, chosen on a page only the network admin gets — and read on every
				// admin page build (the menu) and every REST dispatch (the routes), which is
				// why it must be in this list rather than pay a SELECT past the prime.
				SubsiteAccessPolicy::OPTION_ACCESS,
				// Caching → Configuration → Page caching: one answer for every blog, chosen on a page only
				// the network admin gets. Read on every front-end request to decide whether
				// the `Cache-Control` hooks register.
				CacheHeaderSettings::OPTION,
				// Site Hardening: one code base and one uploads tree, so one answer. Read on
				// every request to register the hooks of the switches that are on.
				HardeningSettings::OPTION,
				// Tools → Visitor Lockout: the switch is read on every front-end request,
				// the message only while the site is locked.
				LockoutSettings::OPTION_ENABLED,
				LockoutSettings::OPTION_MESSAGE,
				// Settings → Security headers: one set of header policies answers for every
				// blog. Read on every request to decide whether their hooks register.
				SecurityHeaderSettings::OPTION,
				// Whether the login form offers passkeys at all. One login policy for the
				// installation — one credential table, one `wp_users` — chosen on a tab only
				// the network admin is served, and read on every render of `wp-login.php`.
				PasskeyPolicy::OPTION_ENABLED,
				// And whether it asks for a second factor at all, for the same reason and from
				// the same tab: the factor lives in `wp_usermeta`, which is the installation's.
				TwoFactorPolicy::OPTION_ENABLED,
				// The rest of that tab: which roles may or must use each method, and the
				// options beside them. One login form and one `wp_users`, so one policy —
				// and the role maps in particular cannot be per blog, since the account a
				// role is attached to is the installation's. Out of `prime_keys()`: they are
				// read on a login *attempt* and on the settings screen, never on the request
				// path, like the login-limit keys above.
				PasskeyPolicy::OPTION_ROLES,
				PasskeyPolicy::OPTION_RP_ID_OVERRIDE,
				PasskeyPolicy::OPTION_ALLOWED_HOSTNAMES,
				PasskeyPolicy::OPTION_SIGN_COUNT_MODE,
				TwoFactorPolicy::OPTION_ROLES,
				TwoFactorPolicy::OPTION_REMEMBER_DEVICE,
				TwoFactorPolicy::OPTION_XMLRPC_REQUIRED,
				// General: what belongs to no single method. `xmlrpc_auth_disabled` is read
				// through core's `xmlrpc_enabled` filter, which only fires on `xmlrpc.php`,
				// so none of these four reaches the request path either.
				GeneralPolicy::OPTION_GRACE_DAYS,
				GeneralPolicy::OPTION_ALLOWLIST,
				GeneralPolicy::OPTION_XMLRPC_AUTH_DISABLED,
				GeneralPolicy::OPTION_LAST_LOGIN_COLUMN,
				// WooCommerce & custom pages: whether the shop's forms are protected and where
				// accounts manage their own methods outside wp-admin. Same tab, same scope; the
				// effect is per blog, the decision is the installation's.
				IntegrationPolicy::OPTION_WOOCOMMERCE,
				IntegrationPolicy::OPTION_ACCOUNT_MENUS,
				IntegrationPolicy::OPTION_STACKED_LAYOUT,
				IntegrationPolicy::OPTION_SHORTCODES,
				IntegrationPolicy::OPTION_ENDPOINTS_GENERATION,
				// Custom login URL: where the sign-in page is served, for every blog at its own
				// address. Same tab, same scope; the first four are read on every request.
				CustomLoginSettings::OPTION_ENABLED,
				CustomLoginSettings::OPTION_LOGIN_PATH,
				CustomLoginSettings::OPTION_REGISTRATION_PATH,
				CustomLoginSettings::OPTION_OLD_ADDRESS,
				CustomLoginSettings::OPTION_REDIRECT_URL,
				// The login form's reCAPTCHA check: one key pair, one threshold, one switch for
				// the installation, set on the same network-admin-only tab. The switch and the
				// site key are read on every render of a protected form (`renders()`), the rest
				// only on a submission or on the settings screen.
				RecaptchaPolicy::OPTION_ENABLED,
				RecaptchaPolicy::OPTION_SITE_KEY,
				RecaptchaPolicy::OPTION_SECRET_KEY,
				RecaptchaPolicy::OPTION_THRESHOLD,
				RecaptchaPolicy::OPTION_TEST_MODE,
				// WAF policy. One firewall protects the whole network — the rule tables carry no
				// owner and only the network admin gets the page — so these seven configure it
				// once. A per-blog copy would be a setting the layers serving every other blog
				// never read, with no screen able to correct it. The two challenge secrets are
				// here for a second reason: a subfolder network is one host, so a cookie solved
				// under one blog has to validate under the next. The AI-crawler blocklist is the
				// seventh: its only writers are the two `/ai-crawlers/status*` routes, served
				// from the network admin, while `AiCrawlerFirewall` enforces it in whichever
				// blog answers the request.
				OWASPSettingsService::OPTION_OWASP_MODE,
				OWASPSettingsService::OPTION_OWASP_PARANOIA_LEVEL,
				OWASPSettingsService::OPTION_OWASP_ANOMALY_THRESHOLD,
				ChallengeService::OPTION_CHALLENGE_ENABLED,
				ChallengeService::OPTION_CHALLENGE_SECRET,
				ChallengeService::OPTION_CHALLENGE_ALTCHA_KEY,
				BlockedCrawlersService::OPTION,
				// Born network-scoped (nothing to copy up), listed for the prime: core asks
				// `wp_is_application_passwords_available` on nearly every anonymous request.
				// The other login-hardening and login-limit keys are read only on a login
				// attempt and stay out, like `network_auto_bind`.
				LoginHardening::OPTION_DISABLE_APPLICATION_PASSWORDS,
				// Born network-scoped too, listed for the prime: read on every POST carrying
				// neither a User-Agent nor a Referer, the request a flood repeats.
				LoginHardening::OPTION_BLOCK_MISSING_HEADERS,
				// Born network-scoped too, listed for the prime: read on every block page the
				// WAF serves, which is exactly the path that runs at flood rate. The branding
				// switch beside it is read on the same pages.
				BlockMessage::OPTION,
				BlockPageBranding::OPTION,
				CrawlerBlockResponse::OPTION,
				// The whole Live Traffic settings screen. One shared `request_logs` table, so
				// one row budget, one age limit, one answer to what is written into it — and the
				// static-file prefix is a property of the server in front of the install. All
				// seven of the first group are read on the request path, which is why the bulk
				// prime this list drives matters as much as the copy-up.
				LiveTrafficSettingsService::OPTION_LOGGING_MODE,
				LiveTrafficSettingsService::OPTION_CRAWL_COLLECTION,
				LiveTrafficSettingsService::OPTION_MAX_ROWS,
				LiveTrafficSettingsService::OPTION_MAX_AGE_DAYS,
				LiveTrafficSettingsService::OPTION_ANONYMIZE_IP,
				LiveTrafficSettingsService::OPTION_EXCLUDE_PERSONAL,
				LiveTrafficSettingsService::OPTION_LOG_ADMIN,
				LiveTrafficSettingsService::OPTION_IGNORE_LOCAL_CRON,
				LiveTrafficSettingsService::OPTION_IGNORE_PUBLISHERS,
				IgnoreRules::OPTION,
				StaticAssetProxy::OPTION_ENABLED,
				StaticAssetProxy::OPTION_ADMIN_ENABLED,
				StaticAssetProxy::OPTION_COMPAT_SUFFIX,
				// The nightly rebuild's own state over that same shared table — density
				// baseline, attempt floor, in-flight mark, failure backoff. Its body is
				// network-guarded and runs in whichever blog wins the window, so per blog every
				// gate was narrower than the job enforcing it and each night's winner read state
				// the previous one never wrote: two full `OPTIMIZE`s a day apart, and a backoff
				// that never applied. Out of `prime_keys()` — only the nightly cron reads it.
				DbMaintenanceService::OPTION_STATE,
				// Server and proxy topology.
				IpResolver::OPTION_HOW_GET_IPS,
				IpResolver::OPTION_TRUSTED,
				IpResolver::OPTION_TRUSTED_PRESET,
				IpResolver::OPTION_PRESET_RANGES,
				IpResolver::OPTION_RECOMMENDATION,
				TrafficmindProbe::OPTION_USER_AGENTS,
				// The origin lock: the zone's signing keys and the switch, both read on
				// every request of a proxied site.
				OriginAuthKeys::OPTION,
				OriginLock::OPTION_ENABLED,
				// The emergency firewall switch, read on every request.
				FirewallOverride::OPTION_DISABLED,
				// Whether the two blocked-request notification events are on: read per blocked request.
				FirewallWatch::OPTION,
				DetectProxyService::OPTION_PRESET_RANGES_CHECK,
				DetectProxyService::OPTION_NONCE,
				DetectProxyService::OPTION_NEXT_CHECK,
				// The zone binding and everything the edge is addressed by. There is one zone
				// per installation, so one cache domain, and one CDN storage per installation,
				// and every blog's rewriter emits them: `CdnUrlRewriter::rewrite_target()` reads
				// the storage's delivery host from the storage descriptor, and
				// `CacheUrlRewriter` / `StaticProxyUrlRewriter` read the cache host. Per blog
				// they would be set on the site that registered and empty everywhere else, so
				// every other blog would silently serve from the origin. The storage descriptor
				// carries the SFTP credentials beside that host, which is why it moves whole
				// rather than being split. The zone id itself
				// is listed above ({@see DomainState::OPTION_DOMAIN_ID}, the same constant
				// {@see DomainSettingsService::OPTION_DOMAIN_ID} aliases).
				//
				// `cache_enabled` moves with them: the Caching screen is the network admin's
				// alone (`Admin::pages()` declares the page `NETWORK`), so a per-blog toggle
				// had no control left that could reach it, and a network administrator's
				// `get_option()` write would only ever have landed on the main site. The CDN's
				// two toggles are the same shape.
				DomainSettingsService::OPTION_DOMAIN,
				// The host inside that zone this installation connected under. It travels
				// with the binding for the same reason and is the one value here that is
				// not a cache: the panel binds the registrable domain, so nothing upstream
				// can answer it a second time.
				DomainSettingsService::OPTION_SITE_HOST,
				DomainSettingsService::OPTION_CACHE_DOMAIN,
				DomainSettingsService::OPTION_CACHE_ENABLED,
				CdnSettingsService::OPTION_STORAGE,
				CdnSettingsService::OPTION_SFTP_PASSWORD,
				CdnSettingsService::OPTION_ENABLED,
				CdnSettingsService::OPTION_REPLACE_LINKS,
				CdnSettingsService::OPTION_CONFIG,
				// Run state of the one network-wide scan: it walks the shared tree and every
				// blog's uploads, so a per-blog checkpoint would have each blog resuming its
				// own copy of the same run over the same shared table.
				CdnBackgroundScanService::OPTION_SCAN_CHECKPOINT,
				// The push's resume cursor and the marker that arms it after a scan. One
				// storage for the installation means one push, so both are the network's.
				CdnSyncService::OPTION_CHECKPOINT,
				CdnAutoSync::OPTION_SYNC_PENDING,
				CdnAutoSync::OPTION_PUSH_PENDING,
				// Where the changes feed of the one storage is read up to, the marker of a hint not
				// yet read, and when the whole storage was last reconciled.
				CdnRemoteChangesService::OPTION_CURSOR,
				CdnRemoteChangesService::OPTION_PULL_REQUESTED,
				CdnRemoteChangesService::OPTION_RECONCILED_AT,
				// Built from the prefix rather than DURABL_LOOPBACK_SECRET_OPTION for the
				// same reason Uninstaller::purge_user_meta() spells its key out: that constant
				// is defined in the bootstrapped plugin file, and the cache prime calls this
				// list from the uninstall entry point too, which never loads it.
				DURABL_PREFIX . 'loopback_secret',
				Upgrader::OPTION_LOOPBACK_ROTATED,
				LoopbackDetector::OPTION_KEY,
				LoopbackDetector::OPTION_KEY_V4,
				// The log tree's directory name. Never per blog on a network, but a single site
				// that logged before it became one holds it in its own `wp_options`; copied up,
				// the converted network keeps writing to — and shipping from — that tree instead
				// of minting a second name and stranding the first with its unshipped outbox.
				LogsDirectory::OPTION,
			),
			// ── The scanner ──────────────────────────────────────────────────────
			// One filesystem, one scan, one network-admin-only page, so its settings,
			// report preferences, reputation snapshots and admin baseline all describe
			// the installation. The run's own state is network-scoped too but absent
			// here: those names carry a run id, and the step lock is a mutex whose
			// correctness comes from *not* being cached.
			ScanSettings::option_names(),
			// ── Notifications ────────────────────────────────────────────────────
			// Which events are sent and their parameters, and the last delivery's result:
			// one set of each per installation, like the scan and the firewall they report
			// on. Recipients, delivery switches and the alert limit stay per blog and are
			// read on the main site (`NotificationSettingsService`).
			EventSettings::option_names(),
			DeliveryStatus::option_names(),
			ReputationStore::option_names(),
			array(
				// Whether the server address was listed at the last answering scan, and the
				// addresses `firewall.ip_blocked` announced in the last day: one of each per installation.
				ScanEventNotifier::OPTION_LISTING,
				IpBlockMemory::OPTION,
				// The scan findings the report and the core files alert announced last (spec D20).
				NewFindings::OPTION,
				// The certificate expiry `site.ssl_expiring` last announced: one per installation.
				SslExpiryWatch::OPTION,
				// The end of the last period each scheduled report handled: one per installation.
				ReportSender::OPTION,
				// The alert limit's counts per event type, and the summary of batched alerts it held back.
				AlertLimiter::OPTION,
				AlertDigest::OPTION,
				ScanStatus::OPTION_KEY,
				MalwareSignaturesProvider::OPTION_CACHE,
				SignatureDescriptions::OPTION,
				AdminUserMonitor::OPTION_ADMIN_USER_LIST,
				AdminUserMonitor::OPTION_MONITOR_SINCE,
				// The domain engine's two: they describe the one shared snapshot file, and the
				// scan reads the prefix width on whichever blog it runs on. The sibling
				// installers' validators stay per blog — nothing outside them reads those.
				DomainBlocklistInstaller::OPTION_ETAG,
				DomainBlocklistInstaller::OPTION_PREFIX_BYTES,
				// The visitor data-collection consent. Two controls, both the network
				// administrator's — the checkbox on Settings → General → Privacy and data (a
				// page only the network admin gets) and the `canManageNetwork()`-gated toggle in
				// Visitor Analytics' Visitor Sessions header — while every blog's request path
				// reads it: `MetricLogService::collection_active()` gates both the beacon's
				// injection and its ingestion, so the prime this list drives matters as much as
				// the copy-up.
				WebAnalyticsService::OPTION_METRIC_STATUS,
			)
		);
	}

	/**
	 * The keys the request path reads — and the **only** ones
	 * {@see NetworkOptions} names in its bulk prime.
	 *
	 * A strict subset of {@see self::keys()}, which stays the canonical inventory for the
	 * copy-up and the uninstall sweep. The two lists exist because they answer different
	 * questions: `keys()` is *what is network-scoped*, this is *what is worth a row on
	 * every front-end request*. Roughly half of `keys()` is the scanner's, the CDN's
	 * scan/push state and the reputation snapshots — none of which the request path ever
	 * reads, and some of which are large: `scan_wp_signatures_cache` holds the whole
	 * malware catalogue, pattern and description per signature.
	 *
	 * That matters because the prime does not merely fetch: it `maybe_unserialize()`s
	 * every row it caches. Priming on the inventory meant unpacking that catalogue into a
	 * PHP array on every hit of every blog of every network without a persistent object
	 * cache — the shared-hosting default, and precisely the installations this layer was
	 * added to make cheaper.
	 *
	 * **Both directions fail safe, so keep this honest rather than defensive.** A key
	 * missing here still resolves; it pays the one uncached `SELECT` the prime exists to
	 * avoid, on a path where that is nothing. A cold key listed here costs one row. Only
	 * a key missing from `keys()` changes behaviour, and that is unchanged.
	 *
	 * @return string[]
	 */
	public static function prime_keys(): array {
		return array(
			// Read on `init` on every request.
			Migrator::OPTION_SCHEMA_VERSION,
			Upgrader::OPTION_VERSION,
			// The access ladder every gated path resolves.
			InstallationTokenState::OPTION_TOKEN,
			InstallationTokenState::OPTION_RECONNECT_REQUIRED,
			FeaturesState::OPTION_FEATURES,
			PlanSnapshot::OPTION_PLAN_FEATURES,
			SubscriptionState::OPTION_SUBSCRIPTION,
			InstallationState::OPTION_SUSPICIOUS,
			InstallationState::OPTION_DOMAIN_CONFLICT,
			InstallationState::OPTION_LAST_SYNC,
			DomainState::OPTION_DOMAIN_ID,
			// Verified before the firewalls run — `WafExemptions::is_webhook_request()`.
			WebhookSecretState::OPTION_SECRET,
			// Read by both the menu build and every REST dispatch.
			SubsiteAccessPolicy::OPTION_ACCESS,
			// Whether the `Cache-Control` hooks register, on every front-end request.
			CacheHeaderSettings::OPTION,
			// Which Site Hardening hooks register.
			HardeningSettings::OPTION,
			// Whether the Visitor Lockout gate registers.
			LockoutSettings::OPTION_ENABLED,
			// Whether the security header hooks register.
			SecurityHeaderSettings::OPTION,
			// Read on every render of the login form.
			PasskeyPolicy::OPTION_ENABLED,
			// Read on every render of a protected form (`RecaptchaPolicy::renders()`), to
			// decide whether the field and Google's script load; the secret is not.
			RecaptchaPolicy::OPTION_ENABLED,
			RecaptchaPolicy::OPTION_SITE_KEY,
			// Read on every request of every blog: whether the sign-in page moved, and where
			// to, decides how the request is routed. The redirect target is read only when
			// an old address is hit.
			CustomLoginSettings::OPTION_ENABLED,
			CustomLoginSettings::OPTION_LOGIN_PATH,
			CustomLoginSettings::OPTION_REGISTRATION_PATH,
			CustomLoginSettings::OPTION_OLD_ADDRESS,
			// Read on the front-end request path of every blog: which shop and shortcode
			// hooks register, and whether the blog's rewrite rules are current.
			IntegrationPolicy::OPTION_WOOCOMMERCE,
			IntegrationPolicy::OPTION_ACCOUNT_MENUS,
			IntegrationPolicy::OPTION_SHORTCODES,
			IntegrationPolicy::OPTION_ENDPOINTS_GENERATION,
			// Read by both sign-in gates — the password one and the session one, which
			// every sign-in of the installation passes through.
			TwoFactorPolicy::OPTION_ENABLED,
			// WAF policy, resolved by layers running on the request path.
			OWASPSettingsService::OPTION_OWASP_MODE,
			OWASPSettingsService::OPTION_OWASP_PARANOIA_LEVEL,
			OWASPSettingsService::OPTION_OWASP_ANOMALY_THRESHOLD,
			ChallengeService::OPTION_CHALLENGE_ENABLED,
			ChallengeService::OPTION_CHALLENGE_SECRET,
			ChallengeService::OPTION_CHALLENGE_ALTCHA_KEY,
			BlockedCrawlersService::OPTION,
			// `wp_is_application_passwords_available`, asked on nearly every request.
			LoginHardening::OPTION_DISABLE_APPLICATION_PASSWORDS,
			// Every headerless POST, which is what a flood of them repeats.
			LoginHardening::OPTION_BLOCK_MISSING_HEADERS,
			// Every block page; a flood of blocked requests must not cost a SELECT each.
			BlockMessage::OPTION,
			BlockPageBranding::OPTION,
			CrawlerBlockResponse::OPTION,
			// What the recorder writes, and what the static proxy rewrites.
			LiveTrafficSettingsService::OPTION_LOGGING_MODE,
			LiveTrafficSettingsService::OPTION_CRAWL_COLLECTION,
			LiveTrafficSettingsService::OPTION_MAX_ROWS,
			LiveTrafficSettingsService::OPTION_MAX_AGE_DAYS,
			LiveTrafficSettingsService::OPTION_ANONYMIZE_IP,
			LiveTrafficSettingsService::OPTION_EXCLUDE_PERSONAL,
			LiveTrafficSettingsService::OPTION_LOG_ADMIN,
			LiveTrafficSettingsService::OPTION_IGNORE_LOCAL_CRON,
			LiveTrafficSettingsService::OPTION_IGNORE_PUBLISHERS,
			IgnoreRules::OPTION,
			StaticAssetProxy::OPTION_ENABLED,
			StaticAssetProxy::OPTION_ADMIN_ENABLED,
			StaticAssetProxy::OPTION_COMPAT_SUFFIX,
			// Client-IP resolution: five reads before the first firewall sees an address.
			IpResolver::OPTION_HOW_GET_IPS,
			IpResolver::OPTION_TRUSTED,
			IpResolver::OPTION_TRUSTED_PRESET,
			IpResolver::OPTION_PRESET_RANGES,
			IpResolver::OPTION_RECOMMENDATION,
			TrafficmindProbe::OPTION_USER_AGENTS,
			OriginAuthKeys::OPTION,
			OriginLock::OPTION_ENABLED,
			FirewallOverride::OPTION_DISABLED,
			// Read per blocked request by the notification events' watcher.
			FirewallWatch::OPTION,
			// The connected host the lock checks a signature against.
			DomainSettingsService::OPTION_SITE_HOST,
			// Loopback and cron token validation.
			DURABL_PREFIX . 'loopback_secret',
			LoopbackDetector::OPTION_KEY,
			LoopbackDetector::OPTION_KEY_V4,
			// The cache host the cache and static-proxy rewriters emit, plus the CDN toggles
			// and the storage descriptor `CdnUrlRewriter::rewrite_target()` takes its host from.
			DomainSettingsService::OPTION_CACHE_DOMAIN,
			DomainSettingsService::OPTION_CACHE_ENABLED,
			CdnSettingsService::OPTION_ENABLED,
			CdnSettingsService::OPTION_REPLACE_LINKS,
			CdnSettingsService::OPTION_STORAGE,
			// Gates the RUM beacon's injection and its ingestion, on every blog.
			WebAnalyticsService::OPTION_METRIC_STATUS,
			// The consent gates the request path reads: the visitor country (GeoIP) and
			// the IP blacklist layer, with the enforcement of the block rows it wrote.
			ConsentService::OPTION_CONSENTS,
			// Whether the restricted key is registered, and whether the IP blacklist
			// routes refused it for good: `IpBlacklistFirewall::is_enabled()` reads both
			// before every firewall run without an account.
			RestrictedKey::OPTION_REGISTRATION,
			IpBlacklistKeyRefusal::OPTION,
		);
	}

	/**
	 * Run the copy-up at most once per network.
	 *
	 * Cheap enough for the `init` hot path: on single-site it is one function call,
	 * on multisite one autoloaded per-blog read ({@see self::OPTION_MIGRATED_BLOG}).
	 *
	 * Both markers are stamped **after** {@see self::migrate()} reports success, never
	 * before. Claiming first would strand the network on a fatal, a DB error, a request
	 * killed mid-loop, or either of the bail-outs `migrate()` reports `false` for: the
	 * marker would say "done", nothing would retry, and the identity would stay
	 * un-copied — the network would read an empty token and offer a second OAuth
	 * connect, which is the orphan installation this class exists to prevent.
	 *
	 * Stamping late means the copy is no longer gated by the marker, so it is gated by
	 * a {@see NamedLock} instead: without one, every request arriving before the holder
	 * finishes would run the whole loop too, and `update_site_option()` falls through to
	 * `add_network_option()` for an absent key — a read-then-insert against `wp_sitemeta`,
	 * whose `meta_key` index is not unique, so the duplicates would be real rows. A
	 * request that cannot take the lock still copies rather than skipping (same
	 * trade-off as {@see Upgrader::rotate_loopback_secret_once()}); the copy is
	 * idempotent per key, so the cost is repeated work, never a wrong value.
	 *
	 * The retry that late stamping buys is throttled by a short network transient
	 * ({@see self::RETRY_BACKOFF_SECONDS}), so a network that can never resolve pays for
	 * an attempt once a minute rather than on every request.
	 */
	public static function run_once(): void {
		// On single-site the network option *is* the per-blog option (the
		// `*_site_option` family falls through to `wp_options`), so there is nothing
		// to copy — and `get_blog_option()` does not even exist here, it ships in
		// the multisite-only `wp-includes/ms-blogs.php`. Deliberately does not claim
		// the marker: a site converted to multisite later must still get its one
		// migration, and that conversion raises no event of its own.
		if ( ! is_multisite() ) {
			return;
		}

		// Autoloaded, so the steady state costs no query at all.
		if ( '' !== (string) get_option( self::OPTION_MIGRATED_BLOG, '' ) ) {
			return;
		}

		// Ahead of the network read on purpose: the point is to skip the whole block,
		// including the uncached `sitemeta` SELECT below and the lock wait inside it.
		// Returns rather than falling through — falling through would stamp the blog
		// breadcrumb and retire the retry for good.
		if ( false !== get_site_transient( self::RETRY_TRANSIENT ) ) {
			return;
		}

		if ( '' === (string) NetworkOptions::get( self::OPTION_MIGRATED, '' ) ) {
			// `migrate()` returns bool, never null, so `??` can only mean "could not
			// take the lock" — see {@see NamedLock::with_network()}.
			$copied = NamedLock::with_network(
				self::COPY_LOCK_NAME,
				self::COPY_LOCK_TIMEOUT_SECONDS,
				static function (): bool {
					return self::migrate();
				}
			) ?? self::migrate();

			if ( ! $copied ) {
				// Nothing was copied and we cannot tell whether anything needed to be.
				// Leave both markers unstamped so the next request tries again — but back
				// off first, so a network that never resolves does not charge every
				// front-end request for the attempt ({@see self::RETRY_BACKOFF_SECONDS}).
				set_site_transient( self::RETRY_TRANSIENT, 1, self::RETRY_BACKOFF_SECONDS );

				return;
			}

			// `claim()` rather than `update()`: a request that raced ahead has already
			// stamped it, and its value must not be rewritten. It also un-primes, which
			// the gate read above needs — that ran before the lock wait. Taken after the
			// copy lock is released, so the two never nest.
			NetworkOptions::claim( self::OPTION_MIGRATED, '1', false );
		}

		// Stamped whether this request did the copy-up or found it already done —
		// either way this blog never has to read the network marker again. Last, so a
		// failure above leaves this blog retrying too.
		add_option( self::OPTION_MIGRATED_BLOG, '1', '', true );
	}

	/**
	 * Copy every unset network value up from the main site. Public so the
	 * `$network_wide` activation path can drive it directly, and so it can be re-run by
	 * hand on a network whose marker was stamped by a build that missed a key. Safe to
	 * call repeatedly.
	 *
	 * The multisite check is this method's own precondition, not a duplicate of
	 * {@see self::run_once()}'s: `get_blog_option()` ships in the multisite-only
	 * `wp-includes/ms-blogs.php`, and on single-site every write would land back on the
	 * row it just read — with autoload forced off, since no flag is carried
	 * ({@see self::keys()}).
	 *
	 * Returns whether the walk reached the end, so {@see self::run_once()} can hold the
	 * one-time markers back on the two bail-outs below — both of which copy nothing
	 * while raising nothing, which would otherwise strand the network exactly as an
	 * early claim does.
	 *
	 * **`false` means "nothing was copied", not "something went wrong."** It covers both
	 * bail-outs, and only one of them is a fault: `! is_multisite()` is the ordinary
	 * single-site case, where there is nothing to copy and nothing is amiss, while a
	 * `get_main_site_id()` of 0 is a network that could not be resolved. The two are
	 * deliberately not distinguished — the caller's decision (do not stamp the markers)
	 * is the same for both — so a caller must not log or alert on `false`, or every
	 * single-site activation would report a failure. Anything raising an alarm has to
	 * re-check `is_multisite()` itself.
	 *
	 * `true` means the loop completed, **not** that every key that
	 * existed was copied: `get_blog_option()` answers a failed read with the default,
	 * which WP gives no way to tell from genuine absence, so a key lost to a transient
	 * error is indistinguishable from one that was never set. Re-running `migrate()`
	 * by hand is the remedy there.
	 */
	public static function migrate(): bool {
		if ( ! is_multisite() ) {
			return false;
		}

		// A sentinel rather than `false`/`''`: several of these keys store falsy
		// values legitimately, and "absent" is the only condition that may be
		// overwritten.
		$missing = new \stdClass();
		$source  = Network::main_site_id();

		// 0 means `get_network()` could not resolve the network — there is no source
		// site to read, so this is a failure to report, not a completed no-op.
		if ( 0 === $source ) {
			return false;
		}

		// Drop this request's primed view of every decision key first. Concurrent
		// first-conversion requests all primed at `plugins_loaded`, so the request
		// that takes the copy lock *after* the holder committed would otherwise
		// answer every read below from its stale `notoptions` (absent), re-copy the
		// lot — and `add_network_option()` also trusts `notoptions` and skips its
		// existence check, so each re-copy would be a duplicate `sitemeta` row, the
		// exact race the lock exists to prevent ({@see NetworkOptions::unprime()}).
		foreach ( self::keys() as $key ) {
			NetworkOptions::unprime( $key );
		}

		foreach ( self::keys() as $key ) {
			$stored = NetworkOptions::get( $key, $missing );
			if ( $missing !== $stored ) {
				continue;
			}

			$value = get_blog_option( $source, $key, $missing );
			if ( $missing === $value ) {
				continue;
			}

			NetworkOptions::update( $key, $value );
		}

		return true;
	}
}
