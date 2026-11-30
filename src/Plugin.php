<?php
namespace Durabl\Plugin;

defined( 'ABSPATH' ) || exit;

use Durabl\Plugin\Admin\Admin;
use Durabl\Plugin\Admin\DeferredScript;
use Durabl\Plugin\Admin\CdnStorageLapseNotice;
use Durabl\Plugin\Admin\CriticalFindingsNotice;
use Durabl\Plugin\Admin\LoginAttemptsPersonalData;
use Durabl\Plugin\Admin\SessionActivityPersonalData;
use Durabl\Plugin\Admin\PersonalDataRequests;
use Durabl\Plugin\Admin\PluginUnsupportedNotice;
use Durabl\Plugin\Admin\PrivacyPolicyContent;
use Durabl\Plugin\Admin\ActionLogsPersonalData;
use Durabl\Plugin\Admin\ConnectionAddressHealthCheck;
use Durabl\Plugin\Admin\DiagnosticsSiteHealth;
use Durabl\Plugin\Admin\FirewallCoverageHealthCheck;
use Durabl\Plugin\Admin\FirstRunSetup;
use Durabl\Plugin\Admin\PrivateStorageHealthCheck;
use Durabl\Plugin\Admin\RecaptchaNotice;
use Durabl\Plugin\Admin\MigrationHealthCheck;
use Durabl\Plugin\Admin\UndeclaredProxyHealthCheck;
use Durabl\Plugin\Admin\UndeclaredProxyNotice;
use Durabl\Plugin\Admin\WooCommerceIntegrationNotice;
use Durabl\Plugin\Admin\BackupDownloadHandler;
use Durabl\Plugin\Admin\ConfigFileExportHandler;
use Durabl\Plugin\Admin\ConfigFileRestoreHandler;
use Durabl\Plugin\Admin\LogsDownloadHandler;
use Durabl\Plugin\Admin\PhpInfoHandler;
use Durabl\Plugin\Admin\SiteReportDownloadHandler;
use Durabl\Plugin\Admin\ReplacePreviewCsvHandler;
use Durabl\Plugin\Admin\DiffViewHandler;
use Durabl\Plugin\Admin\FileViewHandler;
use Durabl\Plugin\Admin\ScanLogViewHandler;
use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\LicenseSnapshot;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\OriginAuthKeys;
use Durabl\Plugin\Access\WebhookSecretState;
use Durabl\Plugin\Admin\ScannerCredentialsHandler;
use Durabl\Plugin\Ajax\AjaxDispatcher;
use Durabl\Plugin\Api\RestRouter;
use Durabl\Plugin\CacheHeaders\CacheHeaders;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\VisitorLockout\VisitorLockout;
use Durabl\Plugin\Cron\CdnAutoSync;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Cron\EdgeCoverageBackfill;
use Durabl\Plugin\Service\DatabaseBackupService;
use Durabl\Plugin\Service\DatabaseOperationsService;
use Durabl\Plugin\Service\DatabaseStorageService;
use Durabl\Plugin\Service\DiskUsageService;
use Durabl\Plugin\Cron\Heartbeat;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\Installer\AsnDatabaseInstaller;
use Durabl\Plugin\Installer\CrawlerIpDatabaseInstaller;
use Durabl\Plugin\Installer\DomainBlocklistInstaller;
use Durabl\Plugin\Installer\GeoIpDatabaseInstaller;
use Durabl\Plugin\Installer\IpBlacklistInstaller;
use Durabl\Plugin\Installer\IpBlacklistRegistration;
use Durabl\Plugin\Lifecycle\ActivationSweep;
use Durabl\Plugin\Lifecycle\Activator;
use Durabl\Plugin\Lifecycle\Deactivator;
use Durabl\Plugin\Lifecycle\DeletedAccountData;
use Durabl\Plugin\Lifecycle\LegacySiteEvents;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Lifecycle\SiteProvisioner;
use Durabl\Plugin\Lifecycle\Upgrader;
use Durabl\Plugin\Migration\Migrator;
use Durabl\Plugin\Model\LoginAttempt;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\MetricLog\MetricLogsPurger;
use Durabl\Plugin\RequestLog\RequestLogsPurger;
use Durabl\Plugin\RequestLog\StaticAssetProxy;
use Durabl\Plugin\RequestLog\StaticProxyCalibration;
use Durabl\Plugin\Tools\Analytics\Rollup\TrafficRollupCron;
use Durabl\Plugin\Service\RemoteAnalysisTierService;
use Durabl\Plugin\Service\RobotsSnapshotService;
use Durabl\Plugin\Service\RobotsReportsService;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Tools\Ip\IpResolver;
use Durabl\Plugin\Scanner\AdminUserMonitor;
use Durabl\Plugin\Notifications\Events\Firewall\FirewallModeNotifier;
use Durabl\Plugin\Notifications\Events\Login\LoginNotifications;
use Durabl\Plugin\Notifications\Events\Reports\LocalReportDataProvider;
use Durabl\Plugin\Notifications\Events\Reports\ReportDataProvider;
use Durabl\Plugin\Notifications\Events\Reports\ReportSender;
use Durabl\Plugin\Notifications\Events\NotificationDispatcher;
use Durabl\Plugin\Notifications\Events\AlertDigest;
use Durabl\Plugin\Notifications\Events\Site\SiteNotifications;
use Durabl\Plugin\Notifications\Events\Site\SslExpiryWatch;
use Durabl\Plugin\Scanner\Notifications\ScanEventNotifier;
use Durabl\Plugin\Scanner\Notifications\ScanNotificationDispatcher;
use Durabl\Plugin\Scanner\ScanScheduler;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Service\CacheInvalidationService;
use Durabl\Plugin\Service\CdnCssOrigins;
use Durabl\Plugin\Service\CdnFileTrackingService;
use Durabl\Plugin\Service\FileChangeTrackingService;
use Durabl\Plugin\Service\UploadValidationService;
use Durabl\Plugin\Scanner\IncrementalScanCron;
use Durabl\Plugin\Scanner\MalwareSignaturesProvider;
use Durabl\Plugin\Service\IncrementalFindingsService;
use Durabl\Plugin\Service\CompromisedPasswordService;
use Durabl\Plugin\Service\WeakPasswordFindingService;
use Durabl\Plugin\Service\CdnSettingsService;
use Durabl\Plugin\Service\CdnService;
use Durabl\Plugin\Service\CdnEdgeConfirmation;
use Durabl\Plugin\Service\CdnSyncService;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Service\CustomRulesLogsRetentionService;
use Durabl\Plugin\Service\DetectProxyService;
use Durabl\Plugin\Service\DnsService;
use Durabl\Plugin\Service\DomainSettingsService;
use Durabl\Plugin\Access\CdnStorageLapseState;
use Durabl\Plugin\Service\CdnLapseService;
use Durabl\Plugin\Service\CdnPurgeTaskService;
use Durabl\Plugin\Service\ScanFileBackupService;
use Durabl\Plugin\Service\CdnRemoteChangesService;
use Durabl\Plugin\Service\CdnScannerBridge;
use Durabl\Plugin\Service\ScanIssueFileService;
use Durabl\Plugin\Service\FeatureTransitionService;
use Durabl\Plugin\Service\LicenseService;
use Durabl\Plugin\Service\LoginAttemptsService;
use Durabl\Plugin\Service\LoginSessionsService;
use Durabl\Plugin\Service\LoginFailuresReporter;
use Durabl\Plugin\Service\ManagedRobotsTxt;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\Graphics\EmailGraphics;
use Durabl\Plugin\Notifications\MessageSender;
use Durabl\Plugin\Service\NetworkSitesInventory;
use Durabl\Plugin\Service\NetworkSitesService;
use Durabl\Plugin\Service\NetworkSitesSyncService;
use Durabl\Plugin\Service\RecaptchaStatsService;
use Durabl\Plugin\Service\ScanIgnoreRuleService;
use Durabl\Plugin\Service\ScanRunService;
use Durabl\Plugin\Service\SecurityTasksService;
use Durabl\Plugin\Service\WafEnforcementService;
use Durabl\Plugin\Service\WafHandoverService;
use Durabl\Plugin\Service\WafLocalMirror;
use Durabl\Plugin\Service\WebAnalyticsService;
use Durabl\Plugin\Service\AICrawlersService;
use Durabl\Plugin\Service\AddonCatalogService;
use Durabl\Plugin\Service\MetricLogService;
use Durabl\Plugin\Tools\UrlRewriting\CacheUrlRewriter;
use Durabl\Plugin\Service\PasskeyService;
use Durabl\Plugin\Service\PerformanceHostVerification;
use Durabl\Plugin\Service\PublicSuffixListUpdater;
use Durabl\Plugin\Service\TrafficmindService;
use Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter;
use Durabl\Plugin\Tools\StaticProxyProbe;
use Durabl\Plugin\Tools\UrlRewriting\StaticProxyUrlRewriter;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;
use Durabl\Plugin\Hardening\CorsHeaders;
use Durabl\Plugin\Hardening\CspHeaders;
use Durabl\Plugin\Hardening\CspLearningScript;
use Durabl\Plugin\Hardening\SiteHardening;
use Durabl\Plugin\Hardening\StandardHeaders;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Waf\LoginLimit\LockoutIndex;
use Durabl\Plugin\Waf\LoginLimit\LockoutUnlock;
use Durabl\Plugin\Waf\LoginLimit\LoginFailureError;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;
use Durabl\Plugin\Waf\LoginLimit\UndeclaredProxySignal;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\LoginSecurity\AccountLifecycle;
use Durabl\Plugin\Admin\GracePeriodControl;
use Durabl\Plugin\Admin\TwoFactorResetControl;
use Durabl\Plugin\Cli\FirewallCommand;
use Durabl\Plugin\Cli\TwoFactorCommand;
use Durabl\Plugin\Admin\LastLoginColumn;
use Durabl\Plugin\Admin\LoginSecurityStatusColumn;
use Durabl\Plugin\Admin\MethodRequirementNotice;
use Durabl\Plugin\LoginSecurity\LoginPage;
use Durabl\Plugin\LoginSecurity\NewDeviceAlert;
use Durabl\Plugin\LoginSecurity\PasskeyRegisteredNotice;
use Durabl\Plugin\LoginSecurity\PasswordAuthGate;
use Durabl\Plugin\LoginSecurity\CompromisedPasswordGuard;
use Durabl\Plugin\LoginSecurity\CompromisedPasswordSignInGuard;
use Durabl\Plugin\LoginSecurity\PasswordUpdateMonitor;
use Durabl\Plugin\LoginSecurity\StrongPasswordGuard;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaForms;
use Durabl\Plugin\LoginSecurity\ScriptOptimizerExclusions;
use Durabl\Plugin\LoginSecurity\SignInContext;
use Durabl\Plugin\LoginSecurity\AccountShortcodes;
use Durabl\Plugin\LoginSecurity\CustomLogin\CustomLoginRouter;
use Durabl\Plugin\LoginSecurity\IntegrationPolicy;
use Durabl\Plugin\LoginSecurity\XmlrpcPolicy;
use Durabl\Plugin\LoginSecurity\WooCommerce\AccountEndpoints;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopGraceNotice;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopLoginScript;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopPasskeyButton;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopRecaptcha;
use Durabl\Plugin\LoginSecurity\WooCommerce\ShopSessionFlows;
use Durabl\Plugin\TwoFactor\EmailAddressNotices;
use Durabl\Plugin\TwoFactor\LockedNotice;
use Durabl\Plugin\TwoFactor\LoginChallenge;
use Durabl\Plugin\TwoFactor\TwoFactorService;
use Durabl\Plugin\LoginSecurity\LoginMethod;
use Durabl\Plugin\LoginSecurity\SessionActivity;
use Durabl\Plugin\ActionLog\AuthEvents;
use Durabl\Plugin\ActionLog\ContentEvents;
use Durabl\Plugin\ActionLog\MultisiteEvents;
use Durabl\Plugin\ActionLog\SettingsEvents;
use Durabl\Plugin\ActionLog\UpdateEvents;
use Durabl\Plugin\ActionLog\UserEvents;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Service\ActionLogsShipper;
use Durabl\Plugin\QuickActions\PasswordResetGate;
use Durabl\Plugin\Logging\LogsPurger;
use Durabl\Plugin\Logging\LogShipper;

class Plugin {

	/** @var self|null */
	private static $instance;

	/**
	 * Set while {@see self::handle_legacy_site_cache_cleaned()} hands a row to the
	 * rename path, so a cache clean that path causes is not read as another update.
	 *
	 * @var bool
	 */
	private static $legacy_site_update_running = false;

	/** @var Container */
	private $container;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * `plugins_loaded`: start the runtime. The action callback registered in durabl.php;
	 * it returns nothing because WordPress discards an action callback's return value.
	 */
	public static function on_plugins_loaded(): void {
		self::get_instance();
	}

	private function __construct() {
		$this->container = new Container();
		// The figures of the scheduled reports (`report.firewall`, `report.traffic`).
		$this->container->singleton(
			ReportDataProvider::class,
			static function ( Container $container ): ReportDataProvider {
				return $container->make( LocalReportDataProvider::class );
			}
		);
		// The passkey-added email draws its map only when one is sent, so the notice takes a
		// provider: registering its hook on every request builds no graphics engine.
		$this->container->singleton(
			PasskeyRegisteredNotice::class,
			static function ( Container $container ): PasskeyRegisteredNotice {
				return new PasskeyRegisteredNotice(
					$container->make( AccountMail::class ),
					$container->make( TwoFactorService::class ),
					$container->make( PasskeyRepository::class ),
					static function () use ( $container ): EmailGraphics {
						return $container->make( EmailGraphics::class );
					}
				);
			}
		);
		$this->init();
	}

	private function init(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		add_action( 'init', array( $this, 'upgrade_schema' ) );
		add_action( 'init', array( $this->container->make( Upgrader::class ), 'run' ) );

		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_RUN_CHECK, array( $this, 'handle_ajax_run_check' ) );
		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_PING, array( $this, 'handle_ping' ) );
		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_CDN_SCAN_STEP, array( $this, 'handle_ajax_cdn_scan_step' ) );
		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_CDN_SYNC_STEP, array( $this, 'handle_ajax_cdn_sync_step' ) );
		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_CDN_PURGE_STEP, array( $this, 'handle_ajax_cdn_purge_step' ) );
		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_CDN_REMOTE_PULL, array( $this, 'handle_ajax_cdn_remote_pull' ) );
		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_DISK_USAGE_STEP, array( $this, 'handle_ajax_disk_usage_step' ) );
		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_DB_STORAGE_STEP, array( $this, 'handle_ajax_db_storage_step' ) );
		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_DB_TOOLS_STEP, array( $this, 'handle_ajax_db_tools_step' ) );
		add_action( 'wp_ajax_nopriv_' . DURABL_AJAX_ACTIVATION_STEP, array( $this, 'handle_ajax_activation_step' ) );
		add_action( ActivationSweep::STEP_HOOK, array( $this, 'handle_activation_step' ) );
		add_action( ActivationSweep::WATCHDOG_HOOK, array( $this, 'handle_activation_step' ) );
		add_action( CronRegistry::SCAN_STEP, array( $this, 'handle_scan_step' ), 10, 1 );
		add_action( CronRegistry::SCAN_WATCHDOG, array( $this, 'handle_scan_watchdog' ), 10, 1 );
		add_action( CronRegistry::SCAN_RUN, array( $this, 'handle_scheduled_scan' ) );
		add_action( CronRegistry::CDN_SYNC_STEP, array( $this, 'handle_cdn_sync_step' ) );
		add_action( CronRegistry::CDN_SYNC_WATCHDOG, array( $this, 'handle_cdn_sync_watchdog' ) );
		add_action( CronRegistry::CDN_CONFIRM, array( $this, 'handle_cdn_confirm' ) );
		add_action( CronRegistry::CDN_SCAN_STEP, array( $this, 'handle_cdn_scan_step' ) );
		// A file the scanner deleted or repaired leaves the CDN: its row is quarantined and its
		// objects are deleted server-side, whatever the delivery flag or capability say.
		add_action( ScanIssueFileService::FILE_CHANGED_HOOK, array( $this, 'handle_scan_file_changed' ), 10, 2 );
		// An open malware finding takes a file already on the storage back out of it.
		add_action( ScanNotificationDispatcher::SCAN_COMPLETE_HOOK, array( $this, 'handle_cdn_malware_scan_complete' ), 30, 2 );
		add_action( IncrementalFindingsService::FINDING_ACTIVATED_HOOK, array( $this, 'handle_cdn_malware_finding' ) );
		add_action( CronRegistry::CDN_PURGE_STEP, array( $this, 'handle_cdn_purge_tasks' ) );
		add_action( CronRegistry::CDN_PURGE_TASKS, array( $this, 'handle_cdn_purge_tasks' ) );
		// Files changed on the storage outside the plugin: the panel's hint, the runs that follow it,
		// a batch continued, and the daily walk of the whole storage.
		add_action( CdnRemoteChangesService::HINT_HOOK, array( $this, 'handle_cdn_remote_hint' ) );
		add_action( CronRegistry::CDN_REMOTE_PULL, array( $this, 'handle_cdn_remote_pull' ) );
		add_action( CronRegistry::CDN_REMOTE_PULL_TAIL, array( $this, 'handle_cdn_remote_pull' ) );
		add_action( CronRegistry::CDN_REMOTE_RECONCILE, array( $this, 'handle_cdn_remote_reconcile' ), 10, 1 );
		add_action( CronRegistry::CDN_SCAN_WATCHDOG, array( $this, 'handle_cdn_scan_watchdog' ) );

		// CDN interval auto-sync: the tick arms a scan, the scan-complete hook
		// chains the push, the sync-complete hook wakes the re-transfer cycle when a
		// push left files failed, and a config/delivery change re-books the tick.
		// All resolve CdnAutoSync lazily so the graph is only built when one fires.
		add_action( CdnAutoSync::TICK_HOOK, array( $this, 'handle_cdn_auto_sync_tick' ) );
		add_action( CdnAutoSync::RETRANSFER_HOOK, array( $this, 'handle_cdn_retransfer_tick' ) );
		add_action( CdnFileTrackingService::SCAN_COMPLETE_HOOK, array( $this, 'handle_cdn_scan_complete' ) );
		add_action( CdnFileTrackingService::SCAN_FAILED_HOOK, array( $this, 'handle_cdn_scan_failed' ) );
		add_action( CdnSyncService::SYNC_COMPLETE_HOOK, array( $this, 'handle_cdn_sync_complete' ) );
		add_action( CdnSettingsService::CONFIG_CHANGED_HOOK, array( $this, 'handle_cdn_config_changed' ) );
		// An install/update already invalidated the rows it touched; this is only what
		// brings the push that refreshes them forward off the hourly cadence.
		add_action( CdnFileTrackingService::FILES_INVALIDATED_HOOK, array( $this, 'handle_cdn_files_invalidated' ) );
		// A stylesheet goes up with its references rewritten against the owner's address
		// (CdnCssOrigins), so a new address re-sends what was rewritten against the old one.
		add_action( 'update_option_home', array( $this, 'handle_site_address_changed' ), 10, 0 );
		add_action( 'update_option_siteurl', array( $this, 'handle_site_address_changed' ), 10, 0 );
		$this->register_site_lifecycle_hooks();

		add_action( 'wp_login', array( $this, 'record_user_login' ), 10, 2 );
		// After LoginLimiter's own `wp_login_failed` callback (priority 10), so the row
		// can carry the reason of the lock that failure installed.
		add_action( 'wp_login_failed', array( $this, 'record_login_failure' ), 20, 2 );
		SignInContext::register_hooks();
		\Durabl\Plugin\Api\ShopLoginController::register_ajax( $this->container );
		// WooCommerce's own sign-ins (reset, registration, checkout account creation),
		// whose refused session the gate below withholds instead of ending the request.
		// Not behind the integration settings: without it the shop answers a 403 page.
		ShopSessionFlows::register_hooks();
		// Before the second factor's gate, on the same session filter.
		LoginMethod::register_hooks();
		// When each session was last used, for Login Security → Activity → Logged-in users.
		SessionActivity::register_hooks();
		$action_log = function (): ActionLogsService {
			return $this->container->make( ActionLogsService::class );
		};
		UserEvents::register_hooks( $action_log );
		UpdateEvents::register_hooks( $action_log );
		AuthEvents::register_hooks( $action_log );
		SettingsEvents::register_hooks( $action_log );
		MultisiteEvents::register_hooks( $action_log );
		ContentEvents::register_hooks( $action_log );
		// `firewall.disabled`: the firewall mode was switched to Off (the WAF page, the CLI command).
		FirewallModeNotifier::register();
		// The six `login.*` events: sign-in, lockout, 2FA budget, breached password, new administrator, reset request.
		LoginNotifications::register(
			/**
			 * A service resolved through the container.
			 *
			 * @param class-string $class_name
			 */
			function ( string $class_name ) {
				return $this->container->make( $class_name );
			}
		);
		// #18's personal half: the account holder is told their sign-ins were paused by wrong codes.
		LockedNotice::register(
			/**
			 * A service resolved through the container.
			 *
			 * @param class-string $class_name
			 */
			function ( string $class_name ) {
				return $this->container->make( $class_name );
			}
		);
		// The push-driven `site.*` events: Durabl deactivated, Durabl updated, a scheduled backup that failed.
		SiteNotifications::register();
		// The custom sign-in address, ahead of everything that asks whether this request is
		// the login page: on the custom path it sets `$pagenow` to `wp-login.php`.
		CustomLoginRouter::register();
		// Before the second factor: both sit on `authenticate` at 100, and an account that
		// must set a new password is emailed its link instead of being asked for a code.
		PasswordResetGate::register_hooks(
			/**
			 * The gate's service, resolved through the container.
			 *
			 * @param class-string $class_name
			 */
			function ( string $class_name ) {
				return $this->container->make( $class_name );
			}
		);
		$this->container->make( LoginChallenge::class )->register();
		// Not admin-only: an account's email changes on the front end too (WooCommerce, a
		// membership plugin's profile form), and `profile_update` fires wherever it does.
		$this->container->make( EmailAddressNotices::class )->register();
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_rum_beacon' ) );

		// Both halves of the passkey sign-in, and both cheap on the request path: the
		// button's hooks only fire on `wp-login.php`, and the gate's filter only inside
		// core's username/password callbacks.
		$this->container->make( LoginPage::class )->register();
		$this->container->make( PasswordAuthGate::class )->register();
		$this->container->make( AccountLifecycle::class )->register();
		$this->container->make( DeletedAccountData::class )->register();
		$this->container->make( PasskeyRegisteredNotice::class )->register();
		// "Check passwords on update": static registration, gated on its option before
		// anything is kept; the scanner graph is built only when a verdict is recorded.
		PasswordUpdateMonitor::register_hooks(
			function (): WeakPasswordFindingService {
				return $this->container->make( WeakPasswordFindingService::class );
			}
		);
		// "Block compromised passwords": static registration, gated on its option and the
		// account before the lookup (and its panel call) is resolved.
		CompromisedPasswordGuard::register_hooks(
			function (): CompromisedPasswordService {
				return $this->container->make( CompromisedPasswordService::class );
			}
		);
		// "Check passwords at sign-in": on `authenticate` at 95, between core's password check
		// and the reset gate registered above; neither graph is built for an account not due
		// a lookup.
		CompromisedPasswordSignInGuard::register_hooks(
			function (): CompromisedPasswordService {
				return $this->container->make( CompromisedPasswordService::class );
			},
			$action_log
		);
		// "Enforce strong passwords": a local check, run before the breach lookup.
		StrongPasswordGuard::register_hooks();
		// reCAPTCHA on the sign-in and registration forms. Outside the WAF's edge
		// short-circuit like the rest of the login layer: a proxied host still serves
		// wp-login.php from origin.
		$this->container->make( RecaptchaForms::class )->register();
		// The sign-in scripts out of reach of JavaScript optimisers that delay, defer or
		// combine: four filters on the tags of four handles, and the optimisers' own lists.
		$this->container->make( ScriptOptimizerExclusions::class )->register();
		// The shop's login and registration forms — reCAPTCHA, the second-factor script,
		// the passkey button and the grace-period notice after a shop sign-in — only while
		// the WooCommerce integration is on and WooCommerce runs on this blog: the plugin
		// loads before WooCommerce, but this runs on `plugins_loaded`, after every plugin
		// file. The enrolment steps ride LoginChallenge above, which registers its shop
		// half under the same condition.
		if ( ShopRecaptcha::applies() ) {
			$this->container->make( ShopRecaptcha::class )->register();
			$this->container->make( ShopLoginScript::class )->register();
			$this->container->make( ShopPasskeyButton::class )->register();
			$this->container->make( ShopGraceNotice::class )->register();
		}

		// The account's own Passkeys and Two-factor authentication sections outside
		// wp-admin. The shortcode tags are registered whatever the settings say, so a page
		// never shows a raw tag; the rest only while My Account entries or shortcodes are on.
		$this->container->make( AccountShortcodes::class )->register();
		if ( IntegrationPolicy::customer_surface() && AccountEndpoints::applies() ) {
			$this->container->make( AccountEndpoints::class )->register();
		}
		// Every blog running WooCommerce follows the endpoints setting on its own, the
		// switch going off included: a static option comparison per request.
		if ( IntegrationPolicy::woocommerce_active() ) {
			add_action( 'wp_loaded', array( AccountEndpoints::class, 'refresh_rewrite_rules' ), 10, 0 );
		}

		// Login Security's four admin surfaces: the two Users columns, the grace-period
		// warning and the control that moves one account's deadline. Behind `is_admin()`
		// because every one of them hooks an admin-only filter, and resolving them
		// unconditionally would build four object graphs — a repository, the two-factor
		// service and its meta swap — on every front-end request to register hooks
		// nothing out there fires.
		if ( is_admin() ) {
			$this->container->make( LastLoginColumn::class )->register();
			$this->container->make( LoginSecurityStatusColumn::class )->register();
			$this->container->make( MethodRequirementNotice::class )->register();
			$this->container->make( GracePeriodControl::class )->register();
			// Recovery for an account that lost its authenticator and backup codes: a reset on
			// another account's edit screen. Same `is_admin()` reasoning as the four above.
			$this->container->make( TwoFactorResetControl::class )->register();
		}

		// The same reset for the server operator. Only under WP-CLI, so no other request
		// builds the command's graph.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'durabl two-factor', $this->container->make( TwoFactorCommand::class ) );
			\WP_CLI::add_command( 'durabl firewall', $this->container->make( FirewallCommand::class ) );
		}

		// Not admin-only: core asks this on `xmlrpc.php`.
		add_filter( 'xmlrpc_enabled', array( $this, 'filter_xmlrpc_enabled' ), 20 );

		$this->container->make( AjaxDispatcher::class )->register();
		$this->container->make( FileViewHandler::class )->register();
		$this->container->make( DiffViewHandler::class )->register();
		$this->container->make( ScanLogViewHandler::class )->register();
		$this->container->make( ScannerCredentialsHandler::class )->register();
		$this->container->make( RecaptchaNotice::class )->register();
		$this->container->make( WooCommerceIntegrationNotice::class )->register();
		$this->container->make( UndeclaredProxyNotice::class )->register();
		$this->container->make( PluginUnsupportedNotice::class )->register();
		// Neither of these carries a Scope gate: Settings → Privacy and the
		// Export/Erase Personal Data tools are site-admin screens with no Network
		// Admin counterpart, so a NETWORK gate would unregister them on the only
		// screens that render them. (Who may open them is core's business — on
		// multisite it maps those caps to `manage_network`.)
		$this->container->make( PrivacyPolicyContent::class )->register();
		$this->container->make( PersonalDataRequests::class )->register();
		$this->container->make( LoginAttemptsPersonalData::class )->register();
		$this->container->make( ActionLogsPersonalData::class )->register();
		$this->container->make( SessionActivityPersonalData::class )->register();
		// No Scope gate for the same reason: Site Health is a site-admin screen.
		$this->container->make( PrivateStorageHealthCheck::class )->register();
		$this->container->make( FirewallCoverageHealthCheck::class )->register();
		$this->container->make( UndeclaredProxyHealthCheck::class )->register();
		$this->container->make( MigrationHealthCheck::class )->register();
		$this->container->make( ConnectionAddressHealthCheck::class )->register();
		// Resolved only when Site Health → Info asks, so no other screen builds the graph.
		add_filter(
			'debug_information',
			function ( $info ) {
				return $this->container->make( DiagnosticsSiteHealth::class )->add_section( $info );
			}
		);
		$this->container->make( CacheUrlRewriter::class )->register();
		$this->container->make( CdnUrlRewriter::class )->register();
		$this->container->make( StaticProxyUrlRewriter::class )->register();
		$this->container->make( CdnFileTrackingService::class )->register_hooks();
		// Incremental scan: WordPress file events → the pending-path queue. Static
		// registration; the service graph is built only when an event fires with
		// background monitoring on.
		FileChangeTrackingService::register_hooks(
			function (): FileChangeTrackingService {
				return $this->container->make( FileChangeTrackingService::class );
			}
		);
		// Upload gate: its own switch (UploadValidationService::OPTION_ENABLED),
		// independent of background monitoring, checked synchronously before
		// WordPress accepts a file. Static registration; resolved only while on.
		UploadValidationService::register_hooks(
			function (): UploadValidationService {
				return $this->container->make( UploadValidationService::class );
			}
		);

		// Automatic edge-cache invalidation. Gated before the service is resolved
		// so a site without page caching never builds the caching graph on an
		// ordinary request.
		if ( CacheInvalidationService::is_active() ) {
			$this->container->make( CacheInvalidationService::class )->register();
		}

		// Caching → Configuration → Page caching: `Cache-Control` on anonymous front-end pages when
		// the switch is on, the Caching feature is available, and a zone is linked. On a linked site,
		// the signed-in response scope remains active when the switch is off.
		CacheHeaders::register_hooks();

		// Tools → Visitor Lockout: a 503 for visitors. Not behind the edge short-circuit
		// in WafKernel: a proxied site is closed too.
		VisitorLockout::register_hooks();

		AdminUserMonitor::register_hooks();
		// Not behind the edge short-circuit in WafKernel: the edge cannot see a wrong password.
		LoginLimiter::register_hooks();
		LockoutUnlock::register_hooks(
			function (): LockoutUnlock {
				return $this->container->make( LockoutUnlock::class );
			}
		);
		// The error behind a failed sign-in, which `wp_login_failed` carries only from 5.4.
		LoginFailureError::register_hooks();
		// The admin screen's list of active lockouts, and the record of a failed sign-in
		// through an undeclared proxy; both write only on a lockout or on the first such failure.
		LockoutIndex::register_hooks();
		UndeclaredProxySignal::register_hooks();
		LoginHardening::register_hooks();
		// Site Hardening: hooks only for the switches that are on.
		SiteHardening::register_hooks();
		// Settings → Security headers: each sender's hooks, only while a policy it sends
		// is on. `StandardHeaders` sends the essential, HSTS, Permissions Policy and
		// cross-origin policies. The CSP learning collector prints only while a session runs.
		CorsHeaders::register_hooks();
		CspHeaders::register_hooks();
		CspLearningScript::register_hooks();
		StandardHeaders::register_hooks();
		ScanGeneral::register_hooks();
		GeoIpDatabaseInstaller::register_hooks();
		AsnDatabaseInstaller::register_hooks();
		CrawlerIpDatabaseInstaller::register_hooks();
		IpBlacklistInstaller::register_hooks();
		// Its cron job and its listeners on the restricted key's registration and refusal.
		IpBlacklistRegistration::register_hooks();
		DomainBlocklistInstaller::register_hooks();
		RequestLogsPurger::register_hooks();
		TrafficRollupCron::register_hooks();
		RobotsSnapshotService::register_hooks();
		RobotsReportsService::register_hooks();
		ManagedRobotsTxt::register_hooks();
		LogsPurger::register_hooks();
		LoopbackDetector::register_hooks();
		EdgeCoverageBackfill::register_hooks();

		// Tools → Database's Files on disk and Database storage: each job's WP-Cron
		// fallback step (the loopback steps are the admin-ajax actions above) and the
		// hourly check behind both daily refreshes, plus the deferred Files on disk
		// recalculation after a plugin, theme or media change. Lazy: a service is only
		// built when one of them fires.
		add_action( DiskUsageService::STEP_HOOK, array( $this, 'handle_disk_usage_step' ) );
		add_action( DatabaseStorageService::STEP_HOOK, array( $this, 'handle_db_storage_step' ) );
		add_action( DiskUsageService::REFRESH_HOOK, array( $this, 'handle_storage_refresh' ) );
		add_action( DiskUsageService::CHANGE_HOOK, array( $this, 'handle_disk_usage_change' ) );
		DiskUsageService::register_change_hooks();

		// Tools → Database's backups and restores: the WP-Cron fallback of a step, the
		// hourly check (scheduled backups, retention, lost steps) with its one-off booking
		// for the moment a scheduled backup is due, the download, and Find and replace's
		// preview CSV. Lazy, as above.
		add_action( DatabaseOperationsService::STEP_HOOK, array( $this, 'handle_db_tools_step' ) );
		add_action( DatabaseBackupService::TICK_HOOK, array( $this, 'handle_db_backup_tick' ) );
		add_action( DatabaseBackupService::DUE_HOOK, array( $this, 'handle_db_backup_due' ) );
		BackupDownloadHandler::register_hooks( array( $this, 'handle_backup_download' ) );
		PhpInfoHandler::register_hooks( array( $this, 'handle_phpinfo' ) );
		LogsDownloadHandler::register_hooks( array( $this, 'handle_logs_download' ) );
		SiteReportDownloadHandler::register_hooks( array( $this, 'handle_site_report_download' ) );
		ConfigFileExportHandler::register_hooks( array( $this, 'handle_config_file_export' ) );
		ConfigFileRestoreHandler::register_hooks( array( $this, 'handle_config_file_check' ), array( $this, 'handle_config_file_restore' ) );
		ReplacePreviewCsvHandler::register_hooks( array( $this, 'handle_replace_preview_csv' ) );

		// Performance: the daily renewal of this blog's host verification while it has
		// tracked URLs. Lazy, as above.
		add_action( PerformanceHostVerification::RENEWAL_HOOK, array( $this, 'handle_performance_host_renewal' ) );

		// Wire the scan-notification hooks to lazy handlers: the dispatcher's
		// dependency graph is only built when a scan actually completes or the
		// out-of-scan report tick fires, never on an ordinary front-end request.
		// Ahead of the report at 10: verdicts on passwords set during the scan join the
		// run before its summary is built.
		add_action( ScanNotificationDispatcher::SCAN_COMPLETE_HOOK, array( $this, 'handle_weak_password_scan_complete' ), 5, 2 );
		add_action( ScanNotificationDispatcher::SCAN_COMPLETE_HOOK, array( $this, 'handle_scan_complete' ), 10, 2 );
		// `scan.failed`, `scan.core_files`, `scan.ip_blocklisted`: after the report, ahead of the re-queue.
		add_action( ScanNotificationDispatcher::SCAN_COMPLETE_HOOK, array( $this, 'handle_scan_events' ), 12, 2 );
		add_action( ScanNotificationDispatcher::SCAN_COMPLETE_HOOK, array( $this, 'handle_incremental_scan_complete' ), 20, 2 );
		add_action( ScanNotificationDispatcher::SCAN_COMPLETE_HOOK, array( $this, 'handle_security_tasks_scan_complete' ), 5 );
		add_action( ScanNotificationDispatcher::SCAN_COMPLETE_HOOK, array( $this, 'handle_ignore_rules_scan_complete' ), 20, 0 );
		add_action( ScanIgnoreRuleService::SUPPRESSED_HOOK, array( SecurityTasksService::class, 'note_suppressed' ) );
		add_action( MalwareSignaturesProvider::SIGNATURES_CACHED_HOOK, array( $this, 'handle_signatures_cached' ) );
		add_action( ScanNotificationDispatcher::OUT_OF_SCAN_REPORT_HOOK, array( $this, 'handle_out_of_scan_report' ) );
		add_action( CronRegistry::SCAN_DELTA_TICK, array( $this, 'handle_scan_delta_tick' ) );
		add_action( CronRegistry::SCAN_TARGETED_TICK, array( $this, 'handle_scan_targeted_tick' ) );
		add_action( CronRegistry::SCAN_INCREMENTAL_WATCHDOG, array( $this, 'handle_scan_incremental_watchdog' ) );
		add_action( Heartbeat::HEARTBEAT_HOOK, array( $this, 'handle_heartbeat' ) );
		add_action( DomainSettingsService::ASSIGNMENT_RECHECK_HOOK, array( $this, 'handle_assignment_recheck' ) );

		// The retention graph is only built when the hourly RUM cleanup actually fires.
		add_action( MetricLogsPurger::CRON_HOOK, array( $this, 'handle_metric_logs_purge' ) );
		add_action( LoginAttemptsService::PURGE_HOOK, array( $this, 'handle_login_attempts_purge' ) );
		add_action( CustomRulesLogsRetentionService::PURGE_HOOK, array( $this, 'handle_custom_rules_logs_purge' ) );
		add_action( ActionLogsService::PURGE_HOOK, array( $this, 'handle_action_logs_purge' ) );
		add_action( ActionLogsShipper::SHIP_HOOK, array( $this, 'handle_action_logs_ship' ) );
		add_action( ScanFileBackupService::PURGE_HOOK, array( $this, 'handle_scan_file_backups_purge' ) );
		add_action( LoginFailuresReporter::REPORT_HOOK, array( $this, 'handle_login_failures_report' ) );
		add_action( MessageSender::TICK_HOOK, array( $this, 'handle_message_sender' ) );
		add_action( RecaptchaStatsService::PURGE_HOOK, array( $this, 'handle_recaptcha_scores_purge' ) );

		// Daily recalibration of the static proxy's URL shape. Lazy like the two above.
		add_action( StaticProxyCalibration::CRON_HOOK, array( $this, 'handle_static_proxy_calibration' ) );

		// A local DNS-records mutation can add/remove the domain's proxied
		// record — refresh the domain-assignment status so the Domain settings
		// tab reflects it before the next hourly heartbeat. Lazy: the service
		// is only built when a mutation actually fires.
		add_action( DnsService::RECORDS_CHANGED_HOOK, array( $this, 'handle_dns_records_changed' ) );

		// Compute domain-assignment status right after connect (mirrors DNS handler above),
		// so the Domain settings tab shows a real state instead of "checking" until the next heartbeat.
		add_action( DomainSettingsService::DOMAIN_CONNECTED_HOOK, array( $this, 'handle_domain_connected' ) );
		add_action( WafHandoverService::RUN_HOOK, array( $this, 'handle_waf_handover' ) );

		// Same recompute when a license/subscription becomes active: a domain still
		// bound across a lapsed subscription would otherwise sit on "checking" until
		// the next hourly heartbeat, since activation itself never refreshed it.
		add_action( LicenseService::LICENSE_ACTIVATED_HOOK, array( $this, 'handle_license_activated' ) );

		// The other direction: an entitlement disappearing has to switch off the
		// local state it left running (CDN / cache URL rewriting), not just close
		// the gate — and one coming *back* has to make sure a flag that survived the
		// lapse doesn't resume rewriting against storage that went unsynced. Lazy —
		// the handler's graph is only built when the feature set actually changes.
		add_action( FeaturesState::FEATURES_REVOKED_HOOK, array( $this, 'handle_features_revoked' ) );
		add_action( FeaturesState::FEATURES_GRANTED_HOOK, array( $this, 'handle_features_granted' ) );
		add_action( CdnStorageLapseState::CHANGED_HOOK, array( $this, 'handle_cdn_storage_lapse_changed' ), 10, 2 );
		add_action( CdnStorageLapseState::SILENT_HOOK, array( $this, 'handle_cdn_panel_silent' ) );
		add_action( RemoteAnalysisTierService::UPGRADE_HOOK, array( $this, 'handle_remote_analysis_upgrade' ) );
		add_action( RemoteAnalysisTierService::COLLAPSE_HOOK, array( $this, 'handle_remote_analysis_collapse' ) );
		add_action( RemoteAnalysisTierService::SETTLE_HOOK, array( $this, 'handle_remote_analysis_settle' ) );

		// Recurring log shipping. Lazy: the shipper's HTTP dependency graph is
		// only built when the cron actually fires, never on an ordinary request.
		add_action( LogShipper::SHIP_HOOK, array( $this, 'handle_ship_logs' ) );
		add_action( NetworkSitesSyncService::SYNC_HOOK, array( $this, 'handle_network_sites_sync' ) );
		add_action( SslExpiryWatch::HOOK, array( $this, 'handle_site_ssl_check' ) );
		add_action( ReportSender::HOOK, array( $this, 'handle_report_tick' ) );
		add_action( AlertDigest::HOOK, array( $this, 'handle_alert_digest' ) );

		// Daily sync of the panel-delivered trusted-proxy presets and platform user
		// agents. Lazy for the same reason as the shipper above.
		add_action( DetectProxyService::PRESETS_REFRESH_HOOK, array( $this, 'handle_trusted_proxy_presets_refresh' ) );

		// The detection round-trip the IP resolver books when a declared proxy's
		// X-Real-IP and X-Forwarded-For disagree. Lazy like the two above.
		add_action( IpResolver::DETECTION_HOOK, array( $this, 'handle_booked_proxy_detection' ) );

		// The passkey policy's Public Suffix List: the activation fetch and the refresh
		// before a first registration. Lazy — the download's graph is built only when
		// one of them fires.
		add_action( PublicSuffixListUpdater::FETCH_HOOK, array( $this, 'handle_public_suffix_list_fetch' ) );
		add_action( PasskeyService::REGISTRATION_STARTING_HOOK, array( $this, 'handle_passkey_registration_starting' ) );

		if ( is_admin() ) {
			Admin::get_instance();

			// Catch-up for a blog that is bound but has never computed its own
			// domain-assignment status — a subsite created mid-window, or one whose
			// heartbeat tick has not fired yet. Admin-only and static: it books the
			// existing heartbeat event rather than doing upstream work in the request.
			//
			// Never on `admin-ajax.php`, which fires `admin_init` itself *before* any
			// auth check — a logged-out visitor hitting a `nopriv` action would otherwise
			// drive the booking. The capability is checked in the handler, at
			// `admin_init`, where the current user is resolved for certain.
			if ( ! wp_doing_ajax() ) {
				$this->container->make( FirstRunSetup::class )->register();
				add_action( 'admin_init', array( $this, 'schedule_domain_assignment_catch_up' ) );
				add_action( 'admin_init', array( $this, 'schedule_presets_catch_up' ) );
				// A network activation's lost step, from a Network Admin page.
				add_action( 'admin_init', array( ActivationSweep::class, 'keep_running' ) );

				// The scan notices belong to admin screens alone — `*admin_notices` renders
				// them and their dismissal is a GET to a screen URL — so neither a visitor's
				// request nor the admin UI's `admin-ajax.php` calls builds their service graph.
				$this->container->make( CriticalFindingsNotice::class )->register();
				$this->container->make( CdnStorageLapseNotice::class )->register();
			}
		}
	}

	/**
	 * Network lifecycle. Registered unconditionally — every one of these hooks exists
	 * only on multisite, so a single-site install never reaches the handlers. See each
	 * handler for why the priorities frame core's own (which runs at 10).
	 *
	 * WordPress 5.1 introduced the three events the handlers are written for; before it
	 * the nearest older events stand in ({@see LegacySiteEvents}). The two sets are
	 * exclusive: on 5.1+ `wpmu_new_blog` and `delete_blog` are deprecated and fire a
	 * notice for every subscriber, and `clean_site_cache` would only repeat what
	 * `wp_update_site` already reported.
	 */
	private function register_site_lifecycle_hooks(): void {
		if ( WpVersion::at_least( '5.1' ) ) {
			// `wp_update_site` is the third host-lifecycle event, and the one core fires for
			// reasons that have nothing to do with hosts — `wpmu_update_blogs_date()` reaches
			// it on every post publication of every blog. Priority 20 puts it behind
			// `forget_digest` at 10 below, so the cached digest is already gone by the time
			// the handler runs; nothing depends on that order, but it should stay readable.
			add_action( 'wp_initialize_site', array( $this, 'handle_site_initialized' ), 20, 1 );
			add_action( 'wp_uninitialize_site', array( $this, 'handle_site_uninitialized' ), 5, 1 );
			add_action( 'wp_update_site', array( $this, 'handle_site_updated' ), 20, 2 );
			// The network's composition changed: creation and deletion are covered by the
			// two handlers above, `wp_update_site` by the third — a subsite moved to
			// another host keeps its blog id, so nothing else would notice. All three drop
			// the cached digest statically, without building a service graph.
			add_action( 'wp_initialize_site', array( NetworkSitesInventory::class, 'forget_digest' ), 20, 0 );
			add_action( 'wp_uninitialize_site', array( NetworkSitesInventory::class, 'forget_digest' ), 5, 0 );
			add_action( 'wp_update_site', array( NetworkSitesInventory::class, 'forget_digest' ), 10, 0 );

			return;
		}

		// WordPress < 5.1. `wpmu_new_blog` fires after `wpmu_create_blog()` has installed
		// the blog's tables — core's own subscribers run at 10 and create nothing, so 20
		// only keeps the reading "after core". `delete_blog` fires before anything is
		// dropped, switched into the blog, which is what priority 5 buys on 5.1+.
		// `clean_site_cache` carries the row before a write and is the only event a
		// rename reaches at all.
		add_action( 'wpmu_new_blog', array( $this, 'handle_legacy_site_created' ), 20, 1 );
		add_action( 'delete_blog', array( $this, 'handle_legacy_site_deleting' ), 5, 2 );
		add_action( 'clean_site_cache', array( $this, 'handle_legacy_site_cache_cleaned' ), 20, 2 );
		add_action( 'wpmu_new_blog', array( NetworkSitesInventory::class, 'forget_digest' ), 20, 0 );
		add_action( 'delete_blog', array( NetworkSitesInventory::class, 'forget_digest' ), 5, 0 );
		add_action( 'clean_site_cache', array( NetworkSitesInventory::class, 'forget_digest' ), 10, 0 );
	}

	/**
	 * Activation boundary. WordPress passes `$network_wide` to `activate_{$plugin}`:
	 * true when the plugin was activated for the whole network, which is what makes
	 * activation iterate the network's blogs ({@see Activator::run()}).
	 *
	 * @param mixed $network_wide Filterable hook argument — cast, never trusted.
	 */
	public static function activate( $network_wide = false ): void {
		( new Container() )->make( Activator::class )->run( (bool) $network_wide );
	}

	/** Run the hourly age and balanced-cap cleanup of the shared RUM metric table. */
	public function handle_metric_logs_purge(): void {
		$this->container->make( MetricLogsPurger::class )->run();
	}

	/** One step of a network activation's per-blog pass (WP-Cron step or watchdog). */
	public function handle_activation_step(): void {
		$this->container->make( ActivationSweep::class )->step();
	}

	/** One bounded step of the Files on disk walk. */
	public function handle_disk_usage_step(): void {
		$this->container->make( DiskUsageService::class )->step();
	}

	/** One bounded step of the Database storage measurement. */
	public function handle_db_storage_step(): void {
		$this->container->make( DatabaseStorageService::class )->step();
	}

	/** One bounded step of the database operation in progress (backup, restore). */
	public function handle_db_tools_step(): void {
		$this->container->make( DatabaseOperationsService::class )->step();
	}

	/** The hourly backup check, and the one booked for a scheduled backup's due time. */
	public function handle_db_backup_tick(): void {
		$this->container->make( DatabaseBackupService::class )->tick();
	}

	/** The check booked for the moment a scheduled backup is due. */
	public function handle_db_backup_due(): void {
		$this->container->make( DatabaseBackupService::class )->due();
	}

	/** Stream a database backup to the browser (admin-ajax, nonce + network reach). */
	public function handle_backup_download(): void {
		$this->container->make( BackupDownloadHandler::class )->handle();
	}

	/** Show phpinfo() for Tools → Site Information (admin-ajax, nonce + network reach). */
	public function handle_phpinfo(): void {
		$this->container->make( PhpInfoHandler::class )->handle();
	}

	/** Serve a cleaned log file for Tools → Site Information (admin-ajax, nonce + network reach). */
	public function handle_logs_download(): void {
		$this->container->make( LogsDownloadHandler::class )->handle();
	}

	/** Stream the site information PDF report for Tools → Site Information (admin-ajax, nonce + network reach). */
	public function handle_site_report_download(): void {
		$this->container->make( SiteReportDownloadHandler::class )->handle();
	}

	/** Send the site's .htaccess or wp-config.php for Tools → Import/Export (admin-ajax, nonce + network reach + file authority). */
	public function handle_config_file_export(): void {
		$this->container->make( ConfigFileExportHandler::class )->handle();
	}

	/** Check an uploaded .htaccess or wp-config.php for Tools → Import/Export (admin-ajax, JSON, writes nothing). */
	public function handle_config_file_check(): void {
		$this->container->make( ConfigFileRestoreHandler::class )->handle_check();
	}

	/** Replace the site's .htaccess or wp-config.php with the checked upload (admin-ajax, JSON, verified, rolled back on failure). */
	public function handle_config_file_restore(): void {
		$this->container->make( ConfigFileRestoreHandler::class )->handle_restore();
	}

	/** Stream the Find and replace preview as CSV (admin-ajax, nonce + network reach). */
	public function handle_replace_preview_csv(): void {
		$this->container->make( ReplacePreviewCsvHandler::class )->handle();
	}

	/**
	 * The hourly check behind the daily recalculation of the storage figures: each job
	 * decides for itself, under its own network guard, whether its figures are stale.
	 */
	public function handle_storage_refresh(): void {
		foreach ( array( DiskUsageService::class, DatabaseStorageService::class ) as $job ) {
			// One job failing must not cost the other its tick.
			try {
				$this->container->make( $job )->refresh_if_stale();
			} catch ( \Throwable $e ) {
				Logger::log_error(
					'[storage_refresh] Hourly check failed.',
					array(
						'check' => $job,
						'error' => $e->getMessage(),
					)
				);
			}
		}
	}

	/**
	 * The daily renewal of this blog's performance host verification; it calls the
	 * panel only when the verification needs renewing
	 * ({@see PerformanceHostVerification::renew_if_due()}).
	 */
	public function handle_performance_host_renewal(): void {
		try {
			$this->container->make( PerformanceHostVerification::class )->renew_if_due();
		} catch ( \Throwable $e ) {
			// The exception text stays out: it can carry a body snippet and a URL.
			Logger::log_error( 'Performance host renewal failed.', array( 'exception' => get_class( $e ) ) );
		}
	}

	/** The deferred Files on disk recalculation after a plugin, theme or media change. */
	public function handle_disk_usage_change(): void {
		$this->container->make( DiskUsageService::class )->refresh_after_change();
	}

	public function handle_login_attempts_purge(): void {
		$this->container->make( LoginAttemptsService::class )->purge_expired();
		// The same hourly pass removes the activity of sessions that ended without the plugin.
		$this->container->make( LoginSessionsService::class )->sweep_activity();
	}

	public function handle_custom_rules_logs_purge(): void {
		$this->container->make( CustomRulesLogsRetentionService::class )->purge();
	}

	public function handle_action_logs_purge(): void {
		$this->container->make( ActionLogsService::class )->purge();
	}

	public function handle_action_logs_ship(): void {
		$this->container->make( ActionLogsShipper::class )->ship();
	}

	public function handle_scan_file_backups_purge(): void {
		$this->container->make( ScanFileBackupService::class )->purge_expired();
	}

	public function handle_login_failures_report(): void {
		$this->container->make( LoginFailuresReporter::class )->report();
	}

	public function handle_message_sender(): void {
		$this->container->make( MessageSender::class )->run();
	}

	public function handle_recaptcha_scores_purge(): void {
		$this->container->make( RecaptchaStatsService::class )->purge_expired();
	}

	/**
	 * Deactivation boundary. Same argument as {@see self::activate()}; a network-wide
	 * deactivation has to unbook every blog's cron, not just this one's.
	 *
	 * @param mixed $network_wide Filterable hook argument — cast, never trusted.
	 */
	public static function deactivate( $network_wide = false ): void {
		( new Container() )->make( Deactivator::class )->run( (bool) $network_wide );
	}

	/**
	 * A blog joined the network: give it the plugin's schema, seeded defaults and its
	 * own cron schedule ({@see SiteProvisioner::provision_site()}, which no-ops unless
	 * the plugin is network-active).
	 *
	 * Priority 20 — after core's own `wp_initialize_site` handler at 10, which is what
	 * creates the blog's tables and options in the first place.
	 *
	 * Then, if the network binds new sites automatically, the blog's host is put
	 * behind the edge ({@see NetworkSitesService::auto_bind_site()}). The toggle is
	 * read *before* the service is resolved — it is static for exactly this reason —
	 * so an ordinary request never builds the panel graph on the `init` path that
	 * resolves {@see SiteProvisioner} through {@see Upgrader}. The binding is
	 * best-effort inside the service: the blog exists either way.
	 *
	 * @param mixed $site `WP_Site` as core passes it.
	 */
	public function handle_site_initialized( $site ): void {
		$this->container->make( SiteProvisioner::class )->provision_site( $site );

		if ( NetworkSites::plugin_network_active() && NetworkSitesService::auto_bind_enabled() ) {
			$this->container->make( NetworkSitesService::class )
				->auto_bind_site( SiteProvisioner::blog_id( $site ), NetworkSitesService::EVENT_SITE_CREATED );
		}
	}

	/**
	 * WordPress < 5.1: `wpmu_new_blog` stands in for `wp_initialize_site`
	 * ({@see LegacySiteEvents}) and takes the same path. Its first argument is the new
	 * blog's id, which both halves of {@see self::handle_site_initialized()} accept as
	 * readily as a `WP_Site`.
	 *
	 * @param mixed $blog_id As core passes it.
	 */
	public function handle_legacy_site_created( $blog_id ): void {
		$blog_id = SiteProvisioner::blog_id( $blog_id );
		if ( 0 === $blog_id ) {
			return;
		}

		$this->handle_site_initialized( $blog_id );
	}

	/**
	 * A blog's `wp_blogs` row changed: if that moved it to another **hostname**, carry
	 * the binding across — take the name it left off the edge and put the one it
	 * arrived on behind it.
	 *
	 * **This is a hot path, and the first comparison is what makes it free.** Core
	 * fires `wp_update_site` far more often than anyone renames a site: it is the tail
	 * of `wpmu_update_blogs_date()`, so every post publication and every post deletion
	 * on every blog of the network reaches this method, as does every flip of the
	 * `public`/`archived`/`spam`/`deleted`/`mature` flags. Two normalised string
	 * comparisons answer all of those with no query, no option read and no service
	 * resolved. Nothing may be added above them.
	 *
	 * Normalised, because only a change of *hostname* is one: a moved path
	 * (`/shop/` → `/store/`) leaves the DNS name alone, and so does a moved **port** —
	 * a stand switching `localhost:8080` to `:8081` is not a rename, and a DNS name has
	 * no port to begin with ({@see NetworkSitesInventory::reported_host()}).
	 *
	 * Then, in this order and for these reasons:
	 *
	 *  1. **The blog's own verdict is forgotten** ({@see DomainSettingsService::forget_assignment()}),
	 *     switched into it — and unconditionally, before every gate below. It is stale
	 *     for the main site too, for a network with no zone bound, and with auto-binding
	 *     switched off: the stored status describes the hostname the blog no longer has.
	 *     An *invalidation* rather than a recompute, because inside this hook
	 *     `home_url()` still answers with the old host — core rewrites `home`/`siteurl`
	 *     after `update_blog_details()` returns. The blog lands on "not proxied", which
	 *     arms its local pipeline; the `admin_init` catch-up books the recompute.
	 *  2. **The main site is excluded from the host operations entirely.** Not "its host
	 *     is excluded": renaming the main site moves `main_host()` itself, so comparing
	 *     against that would compare the new name with the new name and let the old one
	 *     be released. Core's own Network Admin screen refuses to move the main site's
	 *     domain; a programmatic `wp_update_site()` does not, and this is the guard for
	 *     that.
	 *  3. **No zone, no calls.** {@see AccessGate::domain_linked()} is checked before the
	 *     service is resolved — static, like the auto-bind gate on
	 *     {@see self::handle_site_initialized()} — so an ordinary request never builds
	 *     the panel graph.
	 *  4. **Release the old name, then bind the new one, in that order.** They are two
	 *     independent operations on two different DNS names, and the failure of one must
	 *     not cancel the other: skipping the bind because the release failed would leave
	 *     the site unprotected for no gain. This order makes the worst outcome the safe
	 *     one — a failed bind after a successful release leaves the site off the edge
	 *     with its local contour armed by step 1, whereas the reverse order would spend
	 *     the outbound limiter's budget before trying the release and, on a failed
	 *     release, leave two hostnames proxied.
	 *  5. The release does **not** depend on `durabl_network_auto_bind`; the bind
	 *     does. The toggle is a policy for *creating* a binding
	 *     ({@see NetworkSitesService::OPTION_AUTO_BIND}), and a proxied record for a
	 *     hostname the network no longer answers on is the stale record this whole
	 *     handler exists to remove.
	 *
	 * Best-effort throughout, and the `try`/`catch` is not decoration: this runs inside
	 * an ordinary post publication, so an exception escaping here would break publishing
	 * a post rather than only the host lifecycle. Every refusal inside the service is
	 * already a log line and a return ({@see NetworkSitesService::release_host()});
	 * this catches what neither of them expects.
	 *
	 * The bind is told **which event it is** ({@see NetworkSitesService::EVENT_SITE_RENAMED}),
	 * because its own failure line is the only place a half-applied rename becomes
	 * visible — the old name off the edge and the new one not on it. Without the label
	 * that line reads as a site creation and sends whoever finds it looking for a blog
	 * nobody created.
	 *
	 * @param mixed $new_site `WP_Site` as core passes it — the row as written.
	 * @param mixed $old_site `WP_Site` as core passes it — the row before the write.
	 */
	public function handle_site_updated( $new_site, $old_site = null ): void {
		if ( ! is_object( $old_site ) || ! is_object( $new_site ) ) {
			return;
		}

		$old_domain = (string) ( $old_site->domain ?? '' );
		$new_domain = (string) ( $new_site->domain ?? '' );

		$old_host = NetworkSitesInventory::reported_host( $old_domain );
		$new_host = NetworkSitesInventory::reported_host( $new_domain );
		if ( $new_host === $old_host ) {
			return;
		}

		$blog_id = SiteProvisioner::blog_id( $new_site );
		if ( 0 === $blog_id || ! NetworkSites::plugin_network_active() ) {
			return;
		}

		// Switched deliberately, even where core already is: the option and the windows
		// are this blog's, and `wp_update_site()` is also called from contexts that never
		// switched ({@see \Durabl\Plugin\Lifecycle\SiteProvisioner::provision_site()}
		// takes the same position).
		switch_to_blog( $blog_id );
		try {
			DomainSettingsService::forget_assignment();
		} finally {
			restore_current_blog();
		}

		// An invalidation for the same reason as the verdict above: `home` still names the
		// old host here, so only dropping the record is safe; the re-upload resolves anew.
		$this->forget_cdn_stylesheet_origin( $blog_id );

		if ( (int) Network::main_site_id() === $blog_id || ! AccessGate::domain_linked() ) {
			return;
		}

		// Caught **per operation**, not around the pair: they act on two different DNS
		// names, and skipping the bind because the release threw would leave the site
		// off the edge for no gain. Both are already best-effort inside the service —
		// this is the net under an exception neither of them expects, in a hook that
		// also runs inside publishing a post.
		$sites = $this->container->make( NetworkSitesService::class );

		try {
			$sites->release_host( $old_domain, $blog_id );
		} catch ( \Throwable $e ) {
			self::log_host_lifecycle_failure( 'release', $blog_id, $old_host, $e );
		}

		if ( ! NetworkSitesService::auto_bind_enabled() ) {
			return;
		}

		try {
			$sites->auto_bind_site( $blog_id, NetworkSitesService::EVENT_SITE_RENAMED );
		} catch ( \Throwable $e ) {
			self::log_host_lifecycle_failure( 'bind', $blog_id, $new_host, $e );
		}
	}

	/**
	 * WordPress < 5.1: a blog's cached row was dropped — the only trace a rename leaves
	 * there, since `wp_update_site` does not exist yet. Hands the row before and after
	 * the write to {@see self::handle_site_updated()}, so the decision, its order and
	 * every guard are the 5.1+ ones.
	 *
	 * `$old_site` is the row **before** the write: `update_blog_details()` — what the
	 * Site Info screen and every programmatic rename call — primes the site cache with
	 * `get_site()` before it writes, and `clean_blog_cache()` reads that entry before it
	 * deletes it ({@see LegacySiteEvents}). The row after the write is the one read here.
	 *
	 * **Hot path.** Core reaches this from every `update_blog_details()`, i.e. from
	 * `wpmu_update_blogs_date()` on every post publication. The network-active check is
	 * an in-memory read of `active_sitewide_plugins` and runs first; the one cost the
	 * fallback adds over 5.1+ is the primary-key read of the row after it, because no
	 * event before 5.1 hands it over. Nothing else runs before the host comparison in
	 * {@see self::handle_site_updated()}: no option read, no service resolved.
	 *
	 * What this does not see: an `update_blog_status( $id, 'domain', … )` on a blog
	 * whose row was not cached yet (core passes the fresh row as the old one — nothing
	 * in core renames that way), and a write made while
	 * `$_wp_suspend_cache_invalidation` holds `clean_blog_cache()` back.
	 *
	 * @param mixed $blog_id  As core passes it.
	 * @param mixed $old_site `WP_Site` as core passes it — the cached row before the write.
	 */
	public function handle_legacy_site_cache_cleaned( $blog_id, $old_site = null ): void {
		if ( self::$legacy_site_update_running || ! is_object( $old_site ) || ! NetworkSites::plugin_network_active() ) {
			return;
		}

		$blog_id = SiteProvisioner::blog_id( $blog_id );
		if ( 0 === $blog_id ) {
			return;
		}

		// The cache entry is gone, so this reads the row as written. `false` is a blog
		// that no longer exists — `wpmu_delete_blog()` cleans the cache after the drop.
		$new_site = get_site( $blog_id );
		if ( ! (bool) $new_site ) {
			return;
		}

		// Whatever the handler does must not re-enter it through another cache clean.
		self::$legacy_site_update_running = true;
		try {
			$this->handle_site_updated( $new_site, $old_site );
		} finally {
			self::$legacy_site_update_running = false;
		}
	}

	/**
	 * One line for either half of a rename that threw where nothing should.
	 *
	 * The context is the whole of what may be written: the blog, **the hostname that
	 * half acted on** — the name released for the release, the name arrived on for the
	 * bind, under `domain`, the key {@see \Durabl\Plugin\Logging\LogSanitizer}
	 * allows for one — and the exception's message. Naming the other one would send
	 * whoever reads the line to the wrong DNS record, which is the only thing the line
	 * is for. No token, no credentials, no request.
	 */
	private static function log_host_lifecycle_failure( string $action, int $blog_id, string $host, \Throwable $e ): void {
		Logger::log_error(
			'Durabl: a renamed blog\'s host ' . $action . ' failed unexpectedly.',
			array(
				'blog_id' => $blog_id,
				'domain'  => $host,
				'action'  => $action,
				'message' => $e->getMessage(),
			)
		);
	}

	/**
	 * A blog is being deleted: sweep its rows out of the network's shared tables, which
	 * core does not ({@see SiteProvisioner::deprovision_site()}).
	 *
	 * Priority 5 — *before* core's handler at 10 ends the blog context the sweep needs
	 * (and drops `wp_{n}_options` with it).
	 *
	 * **The one upstream resource handed over is the blog's own hostname**
	 * ({@see self::host_release_for()}): a proxied DNS record for a name nothing answers
	 * on any more is the stale record this event exists to retire, and unbinding only
	 * switches the proxy flag — the zone keeps the record, so a mistaken release is
	 * reversible by one flag rather than being a deletion.
	 *
	 * **The CDN storage is deliberately still not one, and that is its scope talking,
	 * not an omission.** The storage is one per installation
	 * ({@see CdnSettingsService::OPTION_STORAGE} is a network option), so a deleted
	 * subsite owns nothing to release — calling
	 * `CdnService::delete_storage_for_uninstall()` from here would delete the *network's*
	 * storage and stop delivery for every blog that stays. The deleted blog's objects
	 * leave the storage the way any vanished file does: core removes its uploads
	 * directory, the next scan walk does not stamp those rows with its token, and the
	 * reconcile retires them for the push's delete phase
	 * ({@see \Durabl\Plugin\Repository\CdnFilesRepository::mark_missing_as_deleted()}).
	 * That is the line between the two: a hostname belongs to one blog, a storage to the
	 * installation.
	 *
	 * The row sweep runs either way — the callback is best-effort and cannot cancel it
	 * ({@see SiteProvisioner::deprovision_site()}).
	 *
	 * @param mixed $site `WP_Site` as core passes it.
	 */
	public function handle_site_uninitialized( $site ): void {
		$this->container->make( SiteProvisioner::class )
			->deprovision_site( $site, $this->host_release_for( $site ) );
	}

	/**
	 * WordPress < 5.1: `delete_blog` stands in for `wp_uninitialize_site`, but only
	 * when core is going to drop the blog ({@see LegacySiteEvents::deletion_drops()}).
	 * The hook fires before core decides, and on every `wpmu_delete_blog()` — also the
	 * one without `$drop`, which only flags the blog `deleted` and keeps its row, its
	 * tables and its host. Sweeping that blog's rows would delete the history of a site
	 * a super administrator can restore with one click.
	 *
	 * Then the same path as 5.1+, with the row as core reads it.
	 *
	 * @param mixed $blog_id As core passes it.
	 * @param mixed $drop    As core passes it — the caller's wish, not core's answer.
	 */
	public function handle_legacy_site_deleting( $blog_id, $drop = false ): void {
		$blog_id = SiteProvisioner::blog_id( $blog_id );
		if ( ! LegacySiteEvents::deletion_drops( $blog_id, (bool) $drop ) ) {
			return;
		}

		$site = get_site( $blog_id );
		if ( (bool) $site ) {
			$this->handle_site_uninitialized( $site );
		}
	}

	/**
	 * The callback that takes a deleted blog's own hostname off the edge, or `null` when
	 * there is nothing upstream to do.
	 *
	 * **Every gate that can be answered statically is answered here, before a callback
	 * exists at all** — a network, the plugin network-active, a usable host, not the main
	 * site, a bound zone. `deprovision_site()` is resolved from the container on the
	 * `init` path of every request ({@see Upgrader}), so this method must not build the
	 * panel service graph speculatively; the service is resolved *inside* the closure,
	 * which only runs when a blog is actually being deleted.
	 *
	 * The host comes from the hook's own payload rather than from a lookup. It is
	 * available either way at priority 5 — core deletes the `wp_blogs` row after
	 * `wp_uninitialize_site` returns — but the argument does not depend on the site cache
	 * having been primed, and it is the same value the rename path uses, so both go
	 * through one normalisation.
	 *
	 * Two guards are **not** here, on purpose. Whether another blog still runs on the
	 * host is asked inside {@see NetworkSitesService::release_host()}, so the rename and
	 * the deletion cannot answer it differently — and the query needs the deleted blog
	 * excluded, which is what its `$blog_id` argument is for: at priority 5 the row is
	 * still present, and without the exclusion nothing would ever be released. And
	 * `durabl_network_auto_bind` is not consulted at all: it is a policy for
	 * *creating* a binding, not a permission to hold a stale one.
	 *
	 * The main site is excluded by id. `wpmu_delete_blog()` already refuses it, but a
	 * direct `wp_delete_site()` has no such refusal, and releasing the main site's host
	 * is a network-wide availability regression.
	 *
	 * @param mixed $site `WP_Site` as core passes it.
	 * @return (callable(int): void)|null Receives the deleted blog's id.
	 */
	private function host_release_for( $site ): ?callable {
		if ( ! is_multisite() || ! NetworkSites::plugin_network_active() ) {
			return null;
		}

		$blog_id = SiteProvisioner::blog_id( $site );
		$domain  = is_object( $site ) ? (string) ( $site->domain ?? '' ) : '';

		if ( 0 === $blog_id || (int) Network::main_site_id() === $blog_id ) {
			return null;
		}

		if ( '' === NetworkSitesInventory::reported_host( $domain ) ) {
			// Never a fallback to a wider name: the main host, an empty string or a
			// neighbour's host would each turn a failure to read one value into an
			// operation on someone else's record.
			Logger::log_warning(
				'Durabl: a deleted blog resolved to no host, so nothing was released.',
				array( 'blog_id' => $blog_id )
			);

			return null;
		}

		// No zone bound, or no subscription left to manage it with: the panel would only
		// answer 409, and the record we would be retiring cannot exist.
		if ( ! AccessGate::domain_linked() ) {
			return null;
		}

		return function ( int $deleted_blog_id ) use ( $domain ): void {
			$this->container->make( NetworkSitesService::class )
				->release_host( $domain, $deleted_blog_id );
		};
	}

	/**
	 * Login Security → General's "Disable XML-RPC authentication".
	 *
	 * Core's own filter, which gates exactly the XML-RPC methods that sign in and leaves
	 * pingbacks and the rest alone — so the switch does what its label says and nothing
	 * more. It only ever answers **false**: a site that disabled XML-RPC elsewhere stays
	 * disabled, because turning this off is a decision not to add a restriction, never a
	 * decision to lift someone else's.
	 *
	 * It outranks the two-factor XML-RPC switch beside it: with no authentication at all
	 * there is no sign-in for a second factor to guard.
	 *
	 * @param bool $enabled
	 * @return bool
	 */
	public function filter_xmlrpc_enabled( $enabled ) {
		return XmlrpcPolicy::sign_in_refused() ? false : $enabled;
	}

	/**
	 * `wp_login`: stamps the last sign-in and records the successful attempt. A sign-in
	 * flow that fires the hook with the login alone (an older SSO plugin) is resolved by
	 * that login, so it still reaches the history and the new-device alert.
	 *
	 * @param mixed         $user_login
	 * @param \WP_User|null $user
	 */
	public function record_user_login( $user_login, $user = null ): void {
		if ( ! is_scalar( $user_login ) ) {
			return;
		}
		$user_login = (string) $user_login;

		if ( ! $user instanceof \WP_User ) {
			$user = '' !== $user_login ? get_user_by( 'login', $user_login ) : false;
			if ( ! $user instanceof \WP_User ) {
				return;
			}
		}

		update_user_meta( $user->ID, DURABL_LAST_LOGIN_META_KEY, time() );
		$this->container->make( LoginAttemptsService::class )->record( LoginAttempt::STATUS_SUCCESS, $user_login );

		// Best-effort: an alert that cannot be queued must never fail the sign-in. The
		// option is read first, so with the setting off no graph is built.
		try {
			if ( NewDeviceAlert::enabled() ) {
				$this->container->make( NewDeviceAlert::class )->on_login( $user );
			}
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'The new-device alert could not be queued.', array( 'reason' => get_class( $e ) ) );
		}
	}

	/**
	 * The lockout's own refusals come through `wp_login_failed` as well and are not
	 * recorded: a locked IP hammering the form would otherwise add a row per request.
	 *
	 * @param mixed $username As typed.
	 * @param mixed $error    WordPress 5.4+; before it, {@see LoginFailureError} supplies it.
	 */
	public function record_login_failure( $username = '', $error = null ): void {
		$error = LoginFailureError::resolve( $username, $error );
		if ( $error instanceof \WP_Error && LoginLimiter::ERROR_CODE === $error->get_error_code() ) {
			return;
		}

		$request            = Request::instance();
		$credential_failure = LoginAttemptsService::is_credential_failure(
			$error instanceof \WP_Error ? LoginHardening::original_code( $error ) : '',
			$request->get_ip(),
			$request->is_ip_vouched(),
			$request->is_ip_shared()
		);

		$this->container->make( LoginAttemptsService::class )->record(
			LoginAttempt::STATUS_FAILED,
			is_string( $username ) ? $username : '',
			$credential_failure,
			LoginLimiter::shared_lock_triggered() ? LoginLimiter::REASON_SHARED_BRUTEFORCE : ''
		);
	}

	public function handle_ping(): void {
		echo esc_html( DURABL_AJAX_PING ) . ':ok';
		wp_die();
	}

	public function handle_scan_step( int $run_id ): void {
		$this->container->make( ScanRunService::class )->handle_scheduled_step( $run_id );
	}

	public function handle_ajax_run_check(): void {
		$run_id = isset( $_GET['run_id'] ) ? (int) $_GET['run_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token  = isset( $_SERVER[ DURABL_SCAN_TOKEN_SERVER_KEY ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ DURABL_SCAN_TOKEN_SERVER_KEY ] ) ) : '';
		$this->container->make( ScanRunService::class )->process_step( $run_id, $token );
		wp_die();
	}

	public function handle_scan_watchdog( int $run_id ): void {
		$this->container->make( ScanRunService::class )->handle_watchdog( $run_id );
	}

	/**
	 * Runs one background CDN-sync step (the WP-Cron fallback of the loopback). A step
	 * booked by an earlier build carries a uniqueness token argument, which is ignored.
	 */
	public function handle_cdn_sync_step(): void {
		$this->container->make( CdnSyncService::class )->run_step();
	}

	/**
	 * Watchdog tick for the background CDN push: re-sends a lost step or fails a run no
	 * step has advanced for hours, so the CDN screen can't hang on "running" forever.
	 */
	public function handle_cdn_sync_watchdog(): void {
		$this->container->make( CdnSyncService::class )->handle_watchdog();
	}

	/**
	 * Checks whether the data centers serve what the last CDN push uploaded, and moves
	 * those files to `synced` so the rewriter may point at them.
	 */
	public function handle_cdn_confirm(): void {
		$this->container->make( CdnEdgeConfirmation::class )->handle_event();
	}

	/**
	 * Runs one background CDN-scan step (the WP-Cron fallback of the loopback). A step
	 * booked by an earlier build carries a uniqueness token argument, which is ignored.
	 */
	public function handle_cdn_scan_step(): void {
		$this->container->make( CdnFileTrackingService::class )->run_scan_step();
	}

	/**
	 * Watchdog tick for the background CDN scan: re-sends a lost step (dropping the
	 * cached loopback so a broken transport is re-detected) or fails a run no step has
	 * advanced for hours, so the CDN screen can't hang on "running" forever.
	 */
	public function handle_cdn_scan_watchdog(): void {
		$this->container->make( CdnFileTrackingService::class )->handle_watchdog();
	}

	/**
	 * Runs one background CDN-scan step dispatched via the hardened loopback
	 * (direct-to-webserver, bypassing an edge WAF that blocks the public
	 * wp-cron.php spawn). This is a `nopriv` endpoint, so the `X-TM-Loopback`
	 * token is the trust gate; without it the request is a no-op, so the action
	 * can't be triggered from outside.
	 *
	 * Deliberately the narrow {@see LoopbackDetector::is_loopback_request()}, not
	 * `WafExemptions::is_self_request()`: that also accepts the cron signal, which
	 * proves the request is *ours* but not that it is the scanner's. This is
	 * authorization, not a WAF exemption — it must not rest on `DOING_CRON` being
	 * unreachable here.
	 */
	public function handle_ajax_cdn_scan_step(): void {
		if ( ! LoopbackDetector::is_loopback_request() ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$this->container->make( CdnFileTrackingService::class )->run_scan_step();
		wp_die();
	}

	/** One CDN push step dispatched over the loopback, behind the same gate as the scan step. */
	public function handle_ajax_cdn_sync_step(): void {
		if ( ! LoopbackDetector::is_loopback_request() ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$this->container->make( CdnSyncService::class )->run_step();
		wp_die();
	}

	/** One read of the CDN changes feed dispatched over the loopback, behind the same gate. */
	public function handle_ajax_cdn_remote_pull(): void {
		if ( ! LoopbackDetector::is_loopback_request() ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$this->handle_cdn_remote_pull();
		wp_die();
	}

	/** One CDN purge run dispatched over the loopback, behind the same gate. */
	public function handle_ajax_cdn_purge_step(): void {
		if ( ! LoopbackDetector::is_loopback_request() ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$this->handle_cdn_purge_tasks();
		wp_die();
	}

	/**
	 * A full scan closed: quarantine the delivered files it flagged as malware. Resolving the
	 * bridge never costs the other scan-close handlers.
	 *
	 * @param mixed $run_id
	 * @param mixed $status
	 */
	public function handle_cdn_malware_scan_complete( $run_id = 0, $status = '' ): void {
		try {
			$this->container->make( CdnScannerBridge::class )->handle_scan_complete( $run_id, $status );
		} catch ( \Throwable $e ) {
			Logger::log_error( 'The CDN could not be checked for malware after a scan.', array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * A monitoring finding turned active: quarantine its file if it is on the storage.
	 *
	 * @param mixed $rel_path
	 */
	public function handle_cdn_malware_finding( $rel_path = '' ): void {
		try {
			$this->container->make( CdnScannerBridge::class )->handle_finding_activated( $rel_path );
		} catch ( \Throwable $e ) {
			Logger::log_error( 'The CDN could not be checked for malware after a finding.', array( 'message' => $e->getMessage() ) );
		}
	}

	/** Read the CDN storage's changes feed: files changed or deleted over SFTP go back to `modified`. */
	public function handle_cdn_remote_pull(): void {
		$this->container->make( CdnRemoteChangesService::class )->pull();
	}

	/** The panel's hint that files of the CDN storage changed. */
	public function handle_cdn_remote_hint(): void {
		$this->container->make( CdnRemoteChangesService::class )->on_hint();
	}

	/**
	 * The daily walk of the whole CDN storage. The event of a rejected cursor carries `true`
	 * and runs at once; the recurring one carries nothing and waits out the last complete walk.
	 *
	 * @param mixed $force
	 */
	public function handle_cdn_remote_reconcile( $force = false ): void {
		$this->container->make( CdnRemoteChangesService::class )->reconcile( true === $force );
	}

	/** Delete the quarantined CDN objects the panel has not confirmed removed yet. */
	public function handle_cdn_purge_tasks(): void {
		$this->container->make( CdnPurgeTaskService::class )->process();
	}

	/**
	 * A scanner repair or delete changed a file on disk. Failing to resolve the bridge never
	 * reaches the scanner's response.
	 *
	 * @param mixed $rel_path
	 * @param mixed $action
	 */
	public function handle_scan_file_changed( $rel_path = '', $action = '' ): void {
		try {
			$this->container->make( CdnScannerBridge::class )->handle_file_changed( $rel_path, $action );
		} catch ( \Throwable $e ) {
			Logger::log_error( 'The CDN could not be updated after a scanner file action.', array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * One Files on disk step dispatched over the loopback: the same narrow gate as the
	 * CDN scan step above — a signed self-request, never a visitor.
	 */
	public function handle_ajax_disk_usage_step(): void {
		if ( ! LoopbackDetector::is_loopback_request() ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$this->container->make( DiskUsageService::class )->step();
		wp_die();
	}

	/** One activation step dispatched over the loopback, behind the same gate. */
	public function handle_ajax_activation_step(): void {
		if ( ! LoopbackDetector::is_loopback_request() ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$this->container->make( ActivationSweep::class )->step();
		wp_die();
	}

	/** One Database storage step dispatched over the loopback, behind the same gate. */
	public function handle_ajax_db_storage_step(): void {
		if ( ! LoopbackDetector::is_loopback_request() ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$this->container->make( DatabaseStorageService::class )->step();
		wp_die();
	}

	/** One step of the database operation in progress over the loopback, behind the same gate. */
	public function handle_ajax_db_tools_step(): void {
		if ( ! LoopbackDetector::is_loopback_request() ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		$this->container->make( DatabaseOperationsService::class )->step();
		wp_die();
	}

	/** Interval auto-sync tick: arm a scan whose completion chains into a CDN push. */
	public function handle_cdn_auto_sync_tick(): void {
		try {
			$this->container->make( CdnAutoSync::class )->run_tick();
		} finally {
			// The end of the tick: also read what changed on the storage since the last read.
			$this->handle_cdn_remote_pull();
		}
	}

	/** Re-transfer tick: retry files stuck in `failed`, bounded per cycle. */
	public function handle_cdn_retransfer_tick(): void {
		$this->container->make( CdnAutoSync::class )->run_retransfer_tick();
	}

	/** A CDN scan drained — let auto-sync push the changeset if it armed the scan. */
	public function handle_cdn_scan_complete(): void {
		$this->container->make( CdnAutoSync::class )->on_scan_complete();
	}

	/** A CDN scan failed — drop any push auto-sync armed off it so it can't leak forward. */
	public function handle_cdn_scan_failed(): void {
		$this->container->make( CdnAutoSync::class )->on_scan_failed();
	}

	/** A CDN push finished — wake the re-transfer cycle if it left files failed. */
	public function handle_cdn_sync_complete(): void {
		$this->container->make( CdnAutoSync::class )->on_sync_complete();
		// A push just finished: its own uploads are in the feed now, and anything else with them.
		$this->handle_cdn_remote_pull();
	}

	/** CDN config / delivery changed — re-book (or clear) the auto-sync tick. */
	public function handle_cdn_config_changed(): void {
		$this->container->make( CdnAutoSync::class )->reschedule();
	}

	/**
	 * An install or update landed and the affected rows were invalidated — pull the
	 * auto-sync tick forward so the CDN gets the new bytes now rather than at the end of
	 * the interval. No-op while auto-sync is off; the invalidation keeps the public side
	 * correct on its own.
	 */
	public function handle_cdn_files_invalidated(): void {
		$this->container->make( CdnAutoSync::class )->arm_now();
	}

	/**
	 * The current blog's `home` or `siteurl` changed: send back the stylesheets whose
	 * references were rewritten against the address it had, of this blog and of the
	 * network ({@see CdnCssOrigins::reconcile()}). Best-effort — it runs inside saving an
	 * option, and the next full push compares every owner anyway.
	 */
	public function handle_site_address_changed(): void {
		try {
			$marked = $this->container->make( CdnCssOrigins::class )->reconcile(
				array( (int) get_current_blog_id(), CdnCssOrigins::NETWORK )
			);
			if ( $marked > 0 ) {
				$this->handle_cdn_files_invalidated();
			}
		} catch ( \Throwable $e ) {
			Logger::log_error( 'Durabl CDN could not check its stylesheets after a site address change.', array( 'message' => $e->getMessage() ) );
		}
	}

	/** A blog was renamed: send back its stylesheets ({@see CdnCssOrigins::forget()}). */
	private function forget_cdn_stylesheet_origin( int $blog_id ): void {
		try {
			if ( $this->container->make( CdnCssOrigins::class )->forget( $blog_id ) > 0 ) {
				$this->handle_cdn_files_invalidated();
			}
		} catch ( \Throwable $e ) {
			self::log_host_lifecycle_failure( 'stylesheet invalidation', $blog_id, '', $e );
		}
	}

	/**
	 * Apply the password verdicts queued while the scan ran
	 * ({@see WeakPasswordFindingService::flush_pending()}). The queue is read first, so
	 * a scan with nothing queued builds no service graph; a failure is logged and must
	 * not cost the report that follows.
	 */
	public function handle_weak_password_scan_complete( int $run_id, string $status ): void {
		try {
			if ( WeakPasswordFindingService::has_pending() ) {
				$this->container->make( WeakPasswordFindingService::class )->flush_pending( $run_id, $status );
			}
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Weak password check: the queued verdicts could not be applied.', array( 'exception' => get_class( $e ) ) );
		}
	}

	/** The deferred `immediate` report for a finding recorded outside a scan. */
	public function handle_out_of_scan_report(): void {
		$this->container->make( ScanNotificationDispatcher::class )->send_out_of_scan_report();
	}

	public function handle_scan_complete( int $run_id, string $status ): void {
		$this->container->make( ScanNotificationDispatcher::class )->on_scan_complete( $run_id, $status );
	}

	/** The run's other notification events; its own subscriber, so a failure cannot cost the report. */
	public function handle_scan_events( int $run_id, string $status ): void {
		try {
			$this->container->make( ScanEventNotifier::class )->on_scan_complete( $run_id, $status );
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Scan notification events could not be sent.', array( 'exception' => get_class( $e ) ) );
		}
	}

	/**
	 * A completed full scan re-queues every active incremental finding for a fresh
	 * targeted verdict (it never resolves one itself). Its own subscriber, so a
	 * failure here cannot cost the scan report, and inert while background
	 * monitoring is off.
	 */
	public function handle_incremental_scan_complete( int $run_id, string $status ): void {
		if ( FileChangeTrackingService::enabled() ) {
			$this->container->make( IncrementalFindingsService::class )->on_full_scan_complete( $run_id, $status );
		}
	}

	/**
	 * Record which checks the closed run completed, for the Security Tasks block —
	 * the live scan status forgets it as soon as the next scan starts. A failure is
	 * logged and must not cost the report, the re-queue or the cleanup that follow.
	 */
	public function handle_security_tasks_scan_complete( int $run_id ): void {
		try {
			$this->container->make( SecurityTasksService::class )->record_coverage( $run_id );
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Security tasks: the scan coverage could not be recorded.', array( 'exception' => get_class( $e ) ) );
		}
	}

	/**
	 * Drop the ignore rules anchored on a file's absence whose file is back. A failure
	 * is logged and must not cost the other scan-close handlers.
	 */
	public function handle_ignore_rules_scan_complete(): void {
		try {
			$this->container->make( ScanIgnoreRuleService::class )->prune_absent_rules();
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Scan ignore rules: the rules of missing files that are back could not be pruned.', array( 'exception' => get_class( $e ) ) );
		}
	}

	/**
	 * The signature catalogue was cached: background rows that backed off for want
	 * of one are made due now instead of after a backoff of up to 6 h. Reached from
	 * inside a full-scan check step, so the adapter is resolved only where the chains
	 * run, and nothing may escape into the scan — a wake that failed only means the
	 * rows wait out their backoff as before.
	 */
	public function handle_signatures_cached(): void {
		if ( ! IncrementalScanCron::runs_here() ) {
			return;
		}
		try {
			$this->container->make( IncrementalScanCron::class )->resume_waiting_for_signatures();
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Incremental scan: resuming rows that waited for signatures failed.',
				array( 'exception' => get_class( $e ) )
			);
		}
	}

	/** Incremental scan delta tick; the graph is built only when the event fires. */
	public function handle_scan_delta_tick(): void {
		$this->container->make( IncrementalScanCron::class )->run_delta_tick();
	}

	/** Incremental scan worker tick. */
	public function handle_scan_targeted_tick(): void {
		$this->container->make( IncrementalScanCron::class )->run_targeted_tick();
	}

	/** Hourly incremental scan watchdog: re-arms the tick chains. */
	public function handle_scan_incremental_watchdog(): void {
		IncrementalScanCron::schedule();
	}

	/**
	 * Cron entry for {@see StaticProxyCalibration}: asks the server which prefixed URL
	 * shape it will carry. The verdict is discarded — the option it sets is the output.
	 *
	 * Skipped while nothing emits prefixed URLs: `WafKernel::register()` hooks
	 * `StaticAssetProxy::inspect()` only while a surface is on, and not at all behind the
	 * Trafficmind edge, so the probe would only learn that nobody answered.
	 */
	public function handle_static_proxy_calibration(): void {
		if ( ! StaticAssetProxy::is_enabled_anywhere() || AccessGate::domain_proxied() ) {
			return;
		}

		// Once per network per half-day, like every other job whose subject the network
		// shares: the question is what the server in front of the install answers, and the
		// verdict is one network option — so N blogs' daily events would spend two loopback
		// requests each to write the same value. Booking stays per blog (the `cron` option
		// is), which is why the guard is here and not around the booking.
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_STATIC_PROXY_CALIBRATION,
			12 * HOUR_IN_SECONDS,
			function (): void {
				$this->container->make( StaticProxyProbe::class )->calibrate();
			}
		);
	}

	public function handle_heartbeat(): void {
		// A disconnect the panel did not confirm is repeated on the tick: it has no
		// connection to send a ping under, which is exactly when it is pending.
		$this->container->make( TrafficmindService::class )->retry_revoke_if_due();

		$sent_at = time();
		// The binding the panel's `domain_linked` will describe — read before the send,
		// so an answer about it cannot clear a zone connected while it was in flight.
		$zone_at_send  = DomainState::zone_id();
		$token_at_send = InstallationTokenState::token();
		$result        = $this->container->make( Heartbeat::class )->send();
		Heartbeat::record_attempt( $result );

		// A disconnect or reconnect while the request was in flight: the answer
		// describes a connection that is gone, so nothing in it is applied — it would
		// write back the account email and flags the disconnect just removed.
		NetworkOptions::unprime( InstallationTokenState::OPTION_TOKEN );
		$token_current = InstallationTokenState::token() === $token_at_send;

		if ( Heartbeat::OUTCOME_SENT === $result['outcome'] && $token_current ) {
			InstallationState::touch_last_sync();
			CdnLapseService::forget_silence_purge();

			// Defaults to false so a response that isn't an array — nothing was
			// ingested from it — still reaches the fallback below.
			$license_applied = false;

			if ( is_array( $result['response'] ) ) {
				InstallationState::ingest_flags( $result['response'] );
				InstallationState::ingest_min_version( $result['response'] );
				InstallationState::ingest_account_email( $result['response'] );
				// **The hourly entitlement reconciliation.** The tick's own response
				// carries the authoritative snapshot; `LicenseSnapshot` owns the rules
				// for a usable one, so its verdict — not the payload shape — is what
				// gates the fallback below.
				$license_applied = LicenseSnapshot::ingest( $result['response']['license'] ?? null );

				// Lazy provisioning of the webhook signing secret: the panel returns
				// one the first time this install reports `has_webhook_secret: false`
				// (see InstallationMetadataService). Persisting it here — over the
				// already-authenticated heartbeat — backfills existing installs and
				// self-heals a failed store without touching the connect contract.
				// `webhook_secret` is a top-level response field, independent of the
				// nested `license` snapshot above.
				if ( ! empty( $result['response']['webhook_secret'] ) && is_string( $result['response']['webhook_secret'] ) ) {
					WebhookSecretState::store( $result['response']['webhook_secret'] );
				}

				// After the license: a revoke announced there has already purged the caches,
				// and the guard keeps this state from purging them a second time.
				CdnStorageLapseState::ingest_heartbeat( $result['response'] );

				OriginAuthKeys::ingest( $result['response']['origin_auth_keys'] ?? null );
				OriginAuthKeys::refresh_answered( $sent_at );

				// The panel no longer links this installation to its zone (deleted or
				// unlinked there, or access lost): drop the binding, so the local WAF runs
				// again from the next request. Before the consent refresh and the
				// assignment recompute below, which then see the closed gate.
				if ( DomainState::panel_reports_unlinked( $result['response'] ) ) {
					$this->container->make( DomainSettingsService::class )->forget_panel_binding( $zone_at_send, 'heartbeat' );
				}
			}

			// The fallback half of the panel's contract (see LicenseSnapshot): a
			// second request only for a tick that has no snapshot to apply. Beyond
			// the round-trip, ingesting the same object twice in one request can
			// straddle a plan change on the panel and fire `FEATURES_REVOKED` then
			// `FEATURES_GRANTED` back to back.
			//
			// Logged because this is the degraded mode and it is otherwise invisible
			// from the plugin side — the very state that let a redundant second
			// request live here unnoticed. A warning, not info: info is dev-only.
			if ( ! $license_applied ) {
				Logger::log_warning( 'Durabl heartbeat carried no license snapshot; falling back to the license read.' );
				$this->container->make( LicenseService::class )->refresh_license_snapshot();
			}

			// **The hourly consent refresh**, and the same trade as the line above for
			// the same reason: once a zone is bound the panel owns the visitor
			// data-collection consent, while the request path reads a local mirror of
			// it ({@see MetricLogService::collection_active()}, which gates both the RUM
			// beacon's injection and its ingestion and cannot call the panel per page
			// load). Without an unattended refresh that mirror only moved when someone
			// opened Settings → General or Visitor Analytics, so a consent **withdrawn**
			// upstream kept every blog collecting and one **granted** upstream never
			// started collection — a visitor-data decision left waiting on an admin
			// visit. The read mirrors on success and keeps the stored answer on failure.
			//
			// Inside the `OUTCOME_SENT` branch, unlike the assignment recompute below:
			// the consent is one answer for the installation
			// (`durabl_metric_status`, network-scoped), so the send lease claiming
			// one tick per network is exactly the pacing it wants. An unbound install
			// costs nothing — the service's `zone_id()` gate answers locally without a
			// request.
			$this->container->make( WebAnalyticsService::class )->metric_status();

			// The panel compares the `network_sites_digest` this tick reported against
			// the one it hashes over its own registry, and asks here when they differ:
			// a blog was created, deleted or moved to another host since the last walk.
			// Answered on the spot rather than left to the daily tick — the registry is
			// what the subdomain screen reads, and a new subsite showing up a day later
			// reads as the plugin not having noticed it.
			//
			// Through the guarded handler, not the service: this runs on whichever blog
			// won the send lease, while another blog's daily tick may be mid-run, and two
			// concurrent runs would each sweep the other's rows.
			if ( is_array( $result['response'] ) && ! empty( $result['response']['sync_network_sites'] ) ) {
				$this->handle_network_sites_sync();
			}

			$this->handle_waf_sync();

			// Same send lease as consent: refresh the AI-crawler policy without an admin
			// visit. After the WAF sync, which runs a pending move first: until that move
			// has pushed the local crawler list and response, the refresh leaves them be.
			$this->container->make( AICrawlersService::class )->refresh_local_policy();

			// Same send lease: retry a CDN restore that failed after a renewal. Silent
			// unless a restore point exists and the capability is held.
			$this->container->make( CdnLapseService::class )->restore_after_grant();

			// Same send lease: pick up purge tasks a lost step or cron left open. No request
			// while there is none, and independent of the CDN switches.
			$this->handle_cdn_purge_tasks();

			// Same send lease: the safety net behind the webhook hint for files changed on the
			// CDN storage outside the plugin. No request without the capability and a storage.
			$this->handle_cdn_remote_pull();

			// Same send lease: follow the CDN custom host's status, so asset links
			// switch to it once its certificate is issued, and back to the system
			// host if the panel takes it out of `active`, without an admin visit.
			// No request while no custom host is stored.
			$this->container->make( CdnService::class )->refresh_custom_host();
		}

		// External rejections (HTTP/network) are expected for a best-effort ping and
		// stay out of the log; only an unexpected internal failure is a plugin bug.
		if ( Heartbeat::OUTCOME_ERROR === $result['outcome'] ) {
			Logger::log_warning(
				'Durabl heartbeat hit an unexpected error.',
				array( 'error' => $result['error'] )
			);
		}

		// Only a tick that reached the panel — or was refused because another blog's just
		// did (`OUTCOME_LEASED`) — recomputes below. `skipped` is a disconnected install
		// with nothing to ask, and `failed`/`error` mean the transport is down, so the
		// recompute's own two requests would fail the same way; the window is left closed
		// either way, so the next tick retries.
		if ( Heartbeat::OUTCOME_SENT !== $result['outcome'] && Heartbeat::OUTCOME_LEASED !== $result['outcome'] ) {
			return;
		}

		// Recompute this blog's domain-assignment status. The only path that catches
		// panel-owned `sync_ns` drift with nobody looking at the Domain tab, and it runs
		// after the ingest above so the current feature set gates it correctly.
		//
		// **Outside the `OUTCOME_SENT` branch on purpose.** Everything the send writes
		// back is the network's, so claiming one send per network is right for it — but
		// the assignment status is per blog (`DomainState::OPTION_STATUS`), and it is
		// *not* display-only: `AccessGate::domain_proxied()` reads it to switch off the
		// local WAF pipeline (`WafKernel::run()`), the RUM beacon
		// (`MetricLogService::collection_active()`), the Live Traffic recorder and the
		// static proxy. Gated on a successful send, every blog that lost the network
		// window (`Heartbeat::LEASE_TRANSIENT`) — i.e. all but one, every hour — never
		// computed one at all, and a blog admin cannot press "Check connection status"
		// either: the Domain screen is network-admin-only. Pacing lives in the per-blog
		// window inside `refresh_assignment_status_if_due()` instead, so a tick that was
		// leased still refreshes its own blog.
		$this->container->make( DomainSettingsService::class )->refresh_assignment_status_if_due();
	}

	/** Cron entry for {@see DomainSettingsService::schedule_refused_recheck()}: the assignment status only, no heartbeat send. */
	public function handle_assignment_recheck(): void {
		$this->container->make( DomainSettingsService::class )->refresh_assignment_status_if_due();
	}

	/**
	 * Cron handler for the trusted-proxy preset sync. Forced: the daily tick *is*
	 * the schedule, so it must not be swallowed by the service's own cooldown when
	 * cron fires slightly early.
	 *
	 * Once per network ({@see NetworkJobGuard}) — the presets describe the one
	 * webserver the network runs on, and the event is booked in every blog's `cron`
	 * option, so without the guard the `true` above would turn N blogs' ticks into N
	 * identical upstream fetches. The service graph is built inside the body, so a
	 * refused turn costs nothing but the lock.
	 *
	 * A failed fetch withdraws the network's turn ({@see NetworkJobGuard::release()}):
	 * the refresh reports failure without throwing, and a stamp left in place would
	 * stop the retry and every other blog's tick from fetching for the whole window.
	 *
	 * Also the handler of the out-of-band refreshes
	 * ({@see DetectProxyService::PRESETS_ONE_SHOT_ARGS}); their argument only tells
	 * the events apart and is ignored here.
	 */
	public function handle_public_suffix_list_fetch(): void {
		$this->container->make( PublicSuffixListUpdater::class )->refresh_if_missing();
	}

	public function handle_passkey_registration_starting(): void {
		$this->container->make( PublicSuffixListUpdater::class )->refresh_before_registration();
	}

	public function handle_trusted_proxy_presets_refresh(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_PRESETS_REFRESH,
			DetectProxyService::PRESETS_REFRESH_WINDOW,
			function (): bool {
				$refreshed = $this->container->make( DetectProxyService::class )->refresh_trusted_proxy_ranges( true );
				if ( ! $refreshed ) {
					NetworkJobGuard::release( NetworkJobGuard::JOB_PRESETS_REFRESH );
				}

				return $refreshed;
			}
		);
	}

	/**
	 * The detection round-trip {@see IpResolver::DETECTION_HOOK} books: the same throttled
	 * run the scanner uses ({@see DetectProxyService::run_detection()}), so a run within its
	 * cooldown reuses the stored answer instead of calling the panel again. A failure is
	 * logged, never raised — a cron handler has nobody to report to, and the next booking
	 * after the resolver's debounce tries again.
	 *
	 * Checks the "Automatic proxy detection" consent again before resolving anything: it
	 * may have been withdrawn since the booking.
	 */
	public function handle_booked_proxy_detection(): void {
		if ( ! ConsentService::granted( ConsentService::AGREEMENT_PROXY_DETECTION ) ) {
			return;
		}

		try {
			$this->container->make( DetectProxyService::class )->run_detection();
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Booked IP detection could not run.',
				array( 'exception' => get_class( $e ) )
			);
		}
	}

	/**
	 * Admin-request catch-up for trusted-proxy presets that were never fetched: see
	 * {@see DetectProxyService::schedule_presets_catch_up()}. A static call, so the
	 * service graph is not built on an ordinary admin request.
	 *
	 * Gated on the site capability for the same reason as
	 * {@see self::schedule_domain_assignment_catch_up()}: booking cron work is not
	 * something a subscriber's page view should do.
	 */
	public function schedule_presets_catch_up(): void {
		if ( ! Scope::permitted( Scope::SITE ) ) {
			return;
		}

		DetectProxyService::schedule_presets_catch_up();
	}

	/**
	 * Admin-request catch-up: ask {@see DomainSettingsService::schedule_assignment_catch_up()}
	 * to book an out-of-band recompute when this blog has no status of its own yet.
	 * A static call, so the service graph is not built on an ordinary admin request.
	 *
	 * Gated on the site capability: `admin_init` also fires on the wp-admin screens any
	 * logged-in role can reach (`profile.php`) and on `admin-post.php`, and booking cron
	 * work is not something a subscriber's page view should do. `Scope::SITE` because
	 * this is per-blog housekeeping, not the network-scoped Domain screen.
	 */
	public function schedule_domain_assignment_catch_up(): void {
		if ( ! Scope::permitted( Scope::SITE ) ) {
			return;
		}

		DomainSettingsService::schedule_assignment_catch_up();
	}

	public function handle_dns_records_changed(): void {
		$this->container->make( DomainSettingsService::class )->refresh_assignment_status();
	}

	/**
	 * A zone was just bound: recompute this blog's assignment status, and report the
	 * network's blogs upstream while we are here.
	 *
	 * The sync is not what the subdomain table reads — that asks about the hosts of
	 * the page it is rendering ({@see \Durabl\Plugin\Service\NetworkSitesService::list()})
	 * — but everything else built on the registry does: the panel's own installations
	 * screen, its "N not proxied" badge, and the row the active host probe resolves a
	 * hostname from. A connect is the moment that registry is guaranteed empty for a
	 * freshly created installation, and its only other triggers are the daily tick and
	 * a heartbeat whose digest disagrees — so it stayed empty for up to an hour, on the
	 * one installation somebody was actively setting up.
	 *
	 * Inside this request rather than deferred: WP-Cron only fires on requests a blog
	 * receives, and pinning the catch-up to a later tick is what left the gap. It
	 * carries the sync's own per-tick budget (five chunks, ten seconds — a network of
	 * up to 200 blogs is one request), and a network larger than that continues on its
	 * next tick, which is what the resumable run is for. Single-site does nothing here:
	 * {@see \Durabl\Plugin\Service\NetworkSitesSyncService::run()} returns before
	 * asking anything.
	 *
	 * @param bool $zone_created Whether the connect created the zone. A zone that already
	 *                           existed keeps its own WAF settings; anything the hook does
	 *                           not state is read as that safer case.
	 */
	public function handle_domain_connected( $zone_created = false ): void {
		$this->container->make( DomainSettingsService::class )->refresh_assignment_status();
		$this->handle_network_sites_sync();
		// The zone now owns the WAF configuration: move the local set into it, so the
		// site keeps one rule set (see WafHandoverService). A zone that existed before
		// the link keeps its settings; only the rule rows move.
		$this->container->make( WafHandoverService::class )->request( true !== $zone_created );
	}

	/**
	 * The booked WAF move ({@see WafHandoverService::request()}). Lazy — the move's
	 * graph is built only when the event fires.
	 */
	public function handle_waf_handover(): void {
		$this->container->make( WafHandoverService::class )->run_if_pending();
	}

	/**
	 * The hourly WAF pass, from the heartbeat tick that reached the panel: a zone
	 * bound before this release gets its first move ({@see WafHandoverService::adopt_binding()}),
	 * a move still pending runs, and the local copy of the zone's rule set is refreshed
	 * once per network per hour ({@see WafLocalMirror::sync()}, a no-op until the
	 * move is complete). Nothing to do — and no service built — without a bound zone.
	 */
	private function handle_waf_sync(): void {
		if ( '' === DomainState::zone_id() ) {
			return;
		}

		$handover = $this->container->make( WafHandoverService::class );
		$handover->adopt_binding();
		$handover->run_if_pending();

		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_WAF_MIRROR,
			HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS,
			function () {
				return $this->container->make( WafLocalMirror::class )->sync();
			}
		);
	}

	public function handle_license_activated(): void {
		$this->container->make( DomainSettingsService::class )->refresh_assignment_status();
	}

	/**
	 * A downgrade (or disconnect) dropped capabilities — turn off the local state
	 * they left switched on, and record a lost `edge` so the WAF page can report
	 * that the rule set on it just changed (see `WafEnforcementService`): the zone
	 * stops owning the configuration exactly when the edge capability goes. A lost
	 * `file_inspection` books the retained scan's switch back to the AI analysis
	 * preview ({@see RemoteAnalysisTierService::collapse()}).
	 *
	 * @param mixed $lost Announced payload: the revoked feature keys.
	 */
	public function handle_features_revoked( $lost = array() ): void {
		$lost = self::feature_keys( $lost );

		$this->container->make( FeatureTransitionService::class )->handle_revoked( $lost );

		$this->container->make( CdnLapseService::class )->handle_revoked( $lost );

		if ( in_array( FeaturesState::EDGE, $lost, true ) ) {
			$this->container->make( WafEnforcementService::class )->mark_lapsed();
		}

		if ( in_array( FeaturesState::FILE_INSPECTION, $lost, true ) ) {
			RemoteAnalysisTierService::book( RemoteAnalysisTierService::COLLAPSE_HOOK );
		}
	}

	/**
	 * The CDN storage lifecycle state changed (webhook or heartbeat): empty the page
	 * caches once per lapse ({@see CdnLapseService}).
	 *
	 * @param mixed $state    The new state, `''` when cleared.
	 * @param mixed $previous The previous state.
	 */
	public function handle_cdn_storage_lapse_changed( $state = '', $previous = '' ): void {
		$this->container->make( CdnLapseService::class )->handle_state_changed( $state, $previous );
	}

	/**
	 * The CDN links stopped because the panel has been silent too long: empty the page
	 * caches once per silence ({@see CdnLapseService}). The marker is read first, so the
	 * service graph is built only for the one request that purges.
	 */
	public function handle_cdn_panel_silent(): void {
		if ( CdnLapseService::silence_purged() ) {
			return;
		}

		$this->container->make( CdnLapseService::class )->handle_panel_silent();
	}

	/**
	 * The booked switch of the retained scan to per-file AI findings after Deep
	 * File Inspection was gained ({@see RemoteAnalysisTierService::upgrade()}).
	 */
	public function handle_remote_analysis_upgrade(): void {
		$this->container->make( RemoteAnalysisTierService::class )->upgrade();
	}

	/**
	 * The booked switch of the retained scan back to the preview summary after
	 * Deep File Inspection was lost ({@see RemoteAnalysisTierService::collapse()}).
	 */
	public function handle_remote_analysis_collapse(): void {
		$this->container->make( RemoteAnalysisTierService::class )->collapse();
	}

	/**
	 * The booked read of the totals a preview run ended without
	 * ({@see RemoteAnalysisTierService::settle()}).
	 */
	public function handle_remote_analysis_settle(): void {
		$this->container->make( RemoteAnalysisTierService::class )->settle();
	}

	/**
	 * Entitlement keys came back — clear any flag that survived the lapse before it
	 * can resume acting on stale remote state (see `FeatureTransitionService`), and
	 * drop the WAF lapse marker, whose notice has nothing left to report.
	 *
	 * A granted `threat_intel_daily` also books the IP blacklist download: without
	 * it the snapshot is refreshed only every 30 days, so the one on disk may be up
	 * to a month old, and the daily window — a separate quota upstream — lets it be
	 * replaced as soon as it is older than that window. `LICENSE_ACTIVATED_HOOK`, the installer's only other
	 * re-arm, does not fire when the subscription arrives through the heartbeat,
	 * so it would otherwise wait for the daily tick. Booking it also drops a pause a
	 * free-plan quota refusal left, which would hold that first download.
	 *
	 * A grant is also what a purchase looks like from here, so the cached add-on
	 * catalog is dropped and the next upgrade offer reads the panel's again.
	 *
	 * A granted `file_inspection` books the retained scan's switch to per-file AI
	 * findings ({@see RemoteAnalysisTierService::upgrade()}).
	 *
	 * `LICENSE_ACTIVATED_HOOK` also fires only when a site with no capability gains
	 * one, so a site that already holds an add-on gets the rest of its work here. A
	 * granted `edge` recomputes the domain assignment status at once, as
	 * {@see self::handle_license_activated()} does: the status was reset while the
	 * capability was missing, and a proxied zone would otherwise keep the local WAF
	 * running until the hourly recompute. A granted `domain_blocklist` books the hash
	 * file download, which would otherwise wait for the daily tick. On the first
	 * grant both hooks fire and the work runs twice, which is harmless.
	 *
	 * @param mixed $gained Announced payload: the granted feature keys.
	 */
	public function handle_features_granted( $gained = array() ): void {
		$gained = self::feature_keys( $gained );

		AddonCatalogService::forget();

		$this->container->make( FeatureTransitionService::class )->handle_granted( $gained );
		$this->container->make( CdnLapseService::class )->handle_granted( $gained );

		if ( in_array( FeaturesState::THREAT_INTEL_DAILY, $gained, true ) ) {
			IpBlacklistInstaller::on_subscription_granted();
		}

		if ( in_array( FeaturesState::DOMAIN_BLOCKLIST, $gained, true ) ) {
			DomainBlocklistInstaller::schedule_install_now();
		}

		if ( in_array( FeaturesState::EDGE, $gained, true ) ) {
			$this->container->make( WafEnforcementService::class )->clear_lapse();
			// The edge back with the zone still bound hands the WAF configuration back
			// to the panel: move what changed on this server meanwhile (a no-op without
			// a bound zone, which the link itself will request). The request states
			// nothing about the zone's settings, so the binding's own decision stands:
			// a zone that existed before the link keeps them.
			$this->container->make( WafHandoverService::class )->request();
			$this->container->make( DomainSettingsService::class )->refresh_assignment_status();
		}

		if ( in_array( FeaturesState::FILE_INSPECTION, $gained, true ) ) {
			RemoteAnalysisTierService::book( RemoteAnalysisTierService::UPGRADE_HOOK );
			ScanAdvanced::enable_background_analysis_when_ready();
		}
	}

	/**
	 * Normalise an announced feature-key payload to a plain list of strings — the
	 * hooks are public, so a third party could fire them with anything.
	 *
	 * @param mixed $payload
	 * @return string[]
	 */
	private static function feature_keys( $payload ): array {
		return array_values( array_filter( (array) $payload, 'is_string' ) );
	}

	/**
	 * Cron handler for log shipping. Gated here rather than at schedule time so a
	 * runtime consent toggle takes effect immediately: skip unless the operator
	 * has granted log-sharing consent and a platform API key is configured.
	 *
	 * Serialised network-wide, with **no** suppression window ({@see NetworkJobGuard},
	 * `$window_seconds = 0`): the outbox is one spool for the whole network and two
	 * concurrent drains would race each other's prefix rewrites, but a *sequential*
	 * second drain is useful — the queue is resumable, so another blog's hourly tick
	 * picks up whatever a budget-yield left behind instead of waiting an hour.
	 */
	public function handle_ship_logs(): void {
		if ( ! ConsentService::granted( ConsentService::AGREEMENT_LOG_SHARING ) ) {
			return;
		}

		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_LOG_SHIPPING,
			0,
			function () {
				return $this->container->make( LogShipper::class )->ship();
			}
		);
	}

	/**
	 * Report the network's blogs upstream, resuming whatever run is in flight.
	 *
	 * Serialised network-wide with **no** suppression window, for the same reason
	 * as the log shipper: two blogs sending at once would each stamp their own
	 * generation, and the one finishing last would sweep the rows the other had
	 * just written — while a *sequential* second tick is exactly what continues a
	 * run a budget-yield left unfinished.
	 *
	 * The service's own guards (single-site, disconnected) run inside the body, so
	 * a tick that has nothing to do costs one refused lock at most.
	 */
	public function handle_network_sites_sync(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_NETWORK_SITES_SYNC,
			0,
			function (): void {
				$this->container->make( NetworkSitesSyncService::class )->run();
			}
		);
	}

	/**
	 * The daily certificate check behind `site.ssl_expiring`: one question per network a day. A check that got no
	 * answer gives the network's turn back, so another blog's tick may try again the same day.
	 */
	public function handle_site_ssl_check(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_SSL_CHECK,
			SslExpiryWatch::WINDOW,
			function (): void {
				if ( ! $this->container->make( SslExpiryWatch::class )->run() ) {
					NetworkJobGuard::release( NetworkJobGuard::JOB_SSL_CHECK );
				}
			}
		);
	}

	/**
	 * The hourly tick of the scheduled reports: one turn per network. A failed or held-back report is not retried
	 * within the tick; its memory is not written, so the next tick tries it again.
	 */
	public function handle_report_tick(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_REPORTS,
			ReportSender::WINDOW,
			function (): void {
				$this->container->make( ReportSender::class )->run();
			}
		);

		// The fallback of a lost digest event: a due summary goes out within the hour.
		$this->handle_alert_digest();
	}

	/**
	 * The summary of batched alerts the hourly limit held back, when due. Network-wide under its own lock.
	 */
	public function handle_alert_digest(): void {
		AlertDigest::flush( $this->container->make( NotificationDispatcher::class ) );
	}

	/**
	 * A scheduled-scan slot came due on this blog.
	 *
	 * The scan itself runs once per network: every blog books the same slot, because
	 * WP-Cron only fires on requests a blog receives, and one WordPress installation
	 * has one filesystem to scan. Re-booking stays **outside** the guard — a blog that
	 * skipped the body must still arm its own next window, or the one blog that won the
	 * turn would end up the only one still scheduling.
	 */
	public function handle_scheduled_scan(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_SCAN_RUN,
			NetworkJobGuard::SCAN_RUN_WINDOW_SECONDS,
			function (): void {
				$result = $this->container->make( ScanRunService::class )->start_scan();
				if ( is_wp_error( $result ) && 'scan_running' !== $result->get_error_code() ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
					error_log( 'Durabl: scheduled scan failed to start: ' . $result->get_error_message() );
				}
			}
		);

		// Re-book the rolling 7-day window so the next slot is always queued
		// even if no settings change happens between scans.
		ScanScheduler::reschedule();
	}

	public function register_rest_routes(): void {
		( new RestRouter( $this->container ) )->register();
	}

	public function enqueue_rum_beacon(): void {
		// Single "local RUM collection active" predicate — the toggle AND not
		// served at the edge (a proxied site collects web-vitals at the panel,
		// so injecting the beacon is redundant). Static read so this per-page-load
		// hot path doesn't construct the service graph. See MetricLogService::collection_active().
		if ( ! MetricLogService::collection_active() ) {
			return;
		}
		wp_enqueue_script(
			'durabl-statistics',
			DURABL_PLUGIN_URL . 'assets/js/statistics.min.js',
			array(),
			DURABL_PLUGIN_VERSION,
			DeferredScript::args()
		);
		wp_localize_script(
			'durabl-statistics',
			'tmRum',
			array(
				'endpoint' => rest_url( 'durabl/v1/rum-beacon' ),
			)
		);
	}

	/**
	 * Register the plugin's own translation directory.
	 *
	 * Plugin Check flags this call as discouraged since WP 4.6, and for a plugin
	 * that ships no catalogue it would be: WordPress finds language packs in
	 * `wp-content/languages/plugins/` by itself, just in time. It does not find
	 * a *bundled* one. `WP_Textdomain_Registry::get_paths_for_domain()` looks in
	 * `WP_LANG_DIR` and in the custom paths — and the only thing that registers a
	 * custom path is this call. Drop it and every file under `languages/` becomes
	 * dead weight: the plugin would be translatable only once, and only for the
	 * locales translate.wordpress.org has built a pack for.
	 *
	 * The JS half is registered separately, per script
	 * ({@see Admin::enqueue_page_assets()}), and reads the same directory.
	 */
	public function load_textdomain(): void {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- registers the bundled languages/ directory, which just-in-time loading does not search; see above.
		load_plugin_textdomain(
			'durabl',
			false,
			dirname( DURABL_PLUGIN_BASENAME ) . '/languages'
		);
	}

	/**
	 * Lazy schema upgrade, plus the one condition it cannot fix by itself.
	 *
	 * A database created by a pre-release build predates the network-wide schema and is
	 * not upgradeable ({@see Migrator::has_legacy_schema()}). This runs on `init` on
	 * every request, so it must **not** throw — a fatal here would white-screen the whole
	 * site, front end included. It reports instead: an admin notice for whoever can act
	 * on it, and nothing at all for visitors.
	 *
	 * A migration that fails ({@see Migrator::failure()}) is reported the same way; the
	 * chain is retried on the next request, so the notice goes once a retry succeeds.
	 */
	public function upgrade_schema(): void {
		if ( Migrator::maybe_upgrade_db() ) {
			return;
		}

		if ( Migrator::has_legacy_schema() ) {
			add_action( 'admin_notices', array( $this, 'render_legacy_schema_notice' ) );
			add_action( 'network_admin_notices', array( $this, 'render_legacy_schema_notice' ) );
		} elseif ( null !== Migrator::failure() ) {
			add_action( 'admin_notices', array( $this, 'render_migration_failure_notice' ) );
			add_action( 'network_admin_notices', array( $this, 'render_migration_failure_notice' ) );
		}
	}

	public function render_migration_failure_notice(): void {
		$failure = Migrator::failure();
		if ( null === $failure || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html( MigrationHealthCheck::notice_message( $failure ) )
		);
	}

	public function render_legacy_schema_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html( Migrator::legacy_schema_message() )
		);
	}
}
