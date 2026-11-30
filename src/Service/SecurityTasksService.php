<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\DomainConnection;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\Hardening\SecurityHeaderSettings;
use Durabl\Plugin\Hardening\StandardHeaders;
use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\LoginSecurity\XmlrpcPolicy;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanIncrementalFinding;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\AdminUserMonitor;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Checks\SpamCheck;
use Durabl\Plugin\Scanner\Checks\SpamvertisingCheck;
use Durabl\Plugin\Scanner\ScanLockGuard;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanSchedule;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;
use Durabl\Plugin\Waf\LoginLimit\LoginLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * The Security Tasks block of the Dashboard and the Vulnerability Scanner: what the
 * site should fix, each task with its state, severity and the page where it is fixed.
 *
 * Every read derives each task's state from the site as it is now: the outstanding
 * findings of the latest closed scan run and of background monitoring (the sets Scan
 * Results lists), the stored settings and the bound zone. No task is marked done by hand.
 * The progress counts `open`, `done` and `unknown` tasks, so an unverified task is not done.
 *
 * A scan task reads `unknown`, not `done`, unless the latest closed run completed a check
 * behind it with a verdict and with the check's own options on ({@see self::OPTION_COVERAGE}).
 *
 * New tasks are added to {@see self::CATALOGUE} and resolved in {@see self::resolve()}.
 *
 * @phpstan-type SetupAction array{type:string,items:array<int,array{step:string}>}
 * @phpstan-type FindingAction array{type:string,items:array<int,array{id:int,context:array<string,mixed>}>}
 * @phpstan-type UpdatesAction array{type:string,items:array<int,array{updates:array<int,array{type:string,items:string[]}>}>}
 */
class SecurityTasksService {

	public const STATE_OPEN           = 'open';
	public const STATE_DONE           = 'done';
	public const STATE_UNKNOWN        = 'unknown';
	public const STATE_NOT_APPLICABLE = 'not_applicable';

	/**
	 * Dismissed by the administrator: its findings are ignored, nothing new has been
	 * found since and no later scan has shown them gone ({@see self::dismiss()}).
	 * Neither listed nor counted.
	 */
	public const STATE_DISMISSED = 'dismissed';

	/** A task about something found on the site; its severity is the findings' own. */
	public const KIND_FINDING = 'finding';

	/** A task about a setting that is not where it should be. */
	public const KIND_SETTING = 'setting';

	/** The header tile each task is counted under. */
	public const GROUP_VULNERABILITIES = 'vulnerabilities';
	public const GROUP_UPDATES         = 'updates';
	public const GROUP_TASKS           = 'tasks';

	/** Serialises the writers of {@see self::OPTION_DISMISSED}. */
	private const DISMISSALS_LOCK = 'security_tasks_dismissed';

	/** Seconds the scan close waits for {@see self::DISMISSALS_LOCK} to end dismissals. */
	private const END_DISMISSALS_WAIT = 5;

	/**
	 * The finding types background monitoring records: the worker reports malware
	 * alone ({@see \Durabl\Plugin\Scanner\MalwareFindingFactory}), so only a task
	 * counting one of them is affected by a truncated monitoring read.
	 */
	private const MONITORING_TYPES = array( CheckFinding::TYPE_MALWARE );

	/** Severities, most severe first. */
	private const SEVERITY_ORDER = array(
		ScanIssue::SEVERITY_CRITICAL,
		ScanIssue::SEVERITY_HIGH,
		ScanIssue::SEVERITY_MEDIUM,
		ScanIssue::SEVERITY_LOW,
	);

	/** The scan's "Block access" on a public-file finding (`POST /scanner/issues/{id}/block`). */
	public const ACTION_BLOCK_ACCESS = 'block_access';

	/** The scan's "Rename user" on a risky-login finding (`POST /scanner/issues/{id}/rename-user`). */
	public const ACTION_RENAME_USER = 'rename_user';

	/** A Getting started step that needs no input (`POST /settings/setup/{step}`, {@see SettingsSetupService}). */
	public const ACTION_SETUP_STEP = 'setup_step';

	/** The update offers installed through the scanner's upgraders (`POST /scanner/updates`). */
	public const ACTION_INSTALL_UPDATES = 'install_updates';

	/** Findings one dismiss request ignores; the client repeats the call while some remain. */
	public const DISMISS_BATCH = 200;

	/** Findings one dismiss request tries to ignore, those that cannot be ignored included. */
	public const DISMISS_ATTEMPTS = 1000;

	/** Seconds the Dashboard waits for a panel read of the bound zone. */
	private const ZONE_READ_TIMEOUT = 5;

	/**
	 * Options that only modulate the check they map to: one on alone does not make the
	 * check cover what its task is about.
	 */
	private const MODIFIER_OPTIONS = array(
		ScanGeneral::OPTION_DOMAIN_BLOCKLIST,
		ScanGeneral::OPTION_SCAN_NON_CODE_FILES,
		ScanGeneral::OPTION_SCAN_OUTSIDE_WORDPRESS,
	);

	/** The upgrader type each update task installs through `POST /scanner/updates`. */
	private const UPDATE_TYPES = array(
		self::TASK_CORE_UPDATES   => 'core',
		self::TASK_PLUGIN_UPDATES => 'plugin',
		self::TASK_THEME_UPDATES  => 'theme',
	);

	/** The Getting started step each setting task is finished by in one click. */
	private const SETUP_STEPS = array(
		self::TASK_BRUTE_FORCE      => SettingsSetupService::ACTION_BRUTE_FORCE,
		self::TASK_FIREWALL         => SettingsSetupService::ACTION_FIREWALL,
		self::TASK_SECURITY_HEADERS => SettingsSetupService::ACTION_SECURITY_HEADERS,
	);

	/** Findings one task's action lists; the block works through them one at a time. */
	private const ACTION_ITEMS = 20;

	public const TASK_VULNERABILITIES   = 'vulnerabilities';
	public const TASK_CORE_UPDATES      = 'core_updates';
	public const TASK_DURABL_UPDATE     = 'durabl_update';
	public const TASK_PLUGIN_UPDATES    = 'plugin_updates';
	public const TASK_THEME_UPDATES     = 'theme_updates';
	public const TASK_PHP_VERSION       = 'php_version';
	public const TASK_MODIFIED_FILES    = 'modified_files';
	public const TASK_MALWARE           = 'malware';
	public const TASK_DATABASE_CONTENT  = 'database_content';
	public const TASK_ADMIN_USERNAME    = 'admin_username';
	public const TASK_SUSPICIOUS_ADMINS = 'suspicious_admins';
	public const TASK_WEAK_PASSWORDS    = 'weak_passwords';
	public const TASK_EXPOSED_FILES     = 'exposed_files';
	public const TASK_TWO_FACTOR        = 'two_factor_admins';
	public const TASK_BRUTE_FORCE       = 'brute_force';
	public const TASK_XMLRPC            = 'xmlrpc';
	public const TASK_SITE_HARDENING    = 'site_hardening';
	public const TASK_SECURITY_HEADERS  = 'security_headers';
	public const TASK_HTTPS             = 'https';
	public const TASK_TLS_HSTS          = 'tls_hsts';
	public const TASK_FIREWALL          = 'firewall';
	public const TASK_BLOCKLISTS        = 'blocklists';
	public const TASK_SCHEDULED_SCAN    = 'scheduled_scan';
	public const TASK_SCAN_REPORTS      = 'scan_reports';

	/**
	 * `{ run_id, checks, options, suppressed, remote_planned, hsts_judged, update_feeds_unanswered }`
	 * — what the latest closed run covered: the checks it completed with a verdict, the
	 * scan options it ran with, the dismissals' ignore rules it matched, whether its plan
	 * gave modified files to the remote malware analysis, whether it read the home page
	 * over HTTPS, where HSTS is judged, and the update feeds WordPress.org did not answer.
	 * Written when the run closes ({@see self::record_coverage()}).
	 * Born network-scoped and read only by this service, so it is in neither
	 * `NetworkOptionsMigrator::keys()` nor the prime.
	 */
	public const OPTION_COVERAGE = DURABL_PREFIX . 'security_tasks_coverage';

	/** The scan finding tasks the Vulnerability Scanner's block can dismiss. */
	public const DISMISSIBLE = array(
		self::TASK_VULNERABILITIES,
		self::TASK_PLUGIN_UPDATES,
		self::TASK_THEME_UPDATES,
		self::TASK_MODIFIED_FILES,
		self::TASK_MALWARE,
		self::TASK_DATABASE_CONTENT,
		self::TASK_WEAK_PASSWORDS,
		self::TASK_EXPOSED_FILES,
		self::TASK_BLOCKLISTS,
	);

	/**
	 * `{ task: { run_id, rules } }` — the dismissed tasks: the latest closed run when
	 * they were dismissed and the ids of the ignore rules the dismissal wrote. Born
	 * network-scoped, like {@see self::OPTION_COVERAGE}.
	 */
	public const OPTION_DISMISSED = DURABL_PREFIX . 'security_tasks_dismissed';

	/**
	 * `{ run_id, rules }` — the dismissals' ignore rules the running scan matched a
	 * finding against ({@see self::note_suppressed()}). Born network-scoped, like the above.
	 */
	public const OPTION_SUPPRESSED = DURABL_PREFIX . 'security_tasks_suppressed';

	/** The bound zone's `security` block, cached network-wide for {@see self::ZONE_CACHE_SECONDS}. */
	public const ZONE_SECURITY_TRANSIENT = DURABL_PREFIX . 'security_tasks_zone';

	private const ZONE_CACHE_SECONDS = 300;

	/** How long a failed zone read is remembered, so an outage does not stall every page view. */
	private const ZONE_FAILURE_SECONDS = 300;

	/** The login and display name the admin-username task looks for. */
	private const RISKY_ADMIN_NAME = 'admin';

	private const ADMINISTRATOR = 'administrator';

	private const HSTS_HEADER = 'strict-transport-security';

	/** What the SSL/TLS page shows for a zone that states no minimum ({@see \Durabl\Plugin\Api\SslController}). */
	private const DEFAULT_TLS_VERSION = 'TLSv1.2';

	/** The minimum TLS versions that meet the task. */
	private const ACCEPTED_TLS_VERSIONS = array( 'TLSv1.2', 'TLSv1.3' );

	/**
	 * Every task in the order the block lists it, with its kind, the header tile it is
	 * counted under, its severity (for a finding task, the default until the findings
	 * name their own) and where it is fixed: an admin page slug, the query arguments
	 * that open the right tab, and the anchor the page scrolls to — or, for a WordPress
	 * screen, its admin path (`admin_path`), answered as an absolute `url` ({@see self::fix()}).
	 */
	public const CATALOGUE = array(
		self::TASK_VULNERABILITIES   => array(
			'group'    => self::GROUP_VULNERABILITIES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_CRITICAL,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_MALWARE           => array(
			'group'    => self::GROUP_VULNERABILITIES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_CRITICAL,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_DATABASE_CONTENT  => array(
			'group'    => self::GROUP_VULNERABILITIES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_MODIFIED_FILES    => array(
			'group'    => self::GROUP_VULNERABILITIES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_BLOCKLISTS        => array(
			'group'    => self::GROUP_VULNERABILITIES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_WEAK_PASSWORDS    => array(
			'group'    => self::GROUP_VULNERABILITIES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_ADMIN_USERNAME    => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_EXPOSED_FILES     => array(
			'group'    => self::GROUP_VULNERABILITIES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_PHP_VERSION       => array(
			'group'    => self::GROUP_VULNERABILITIES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_HTTPS             => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array( 'page' => 'durabl-ssl-tls' ),
		),
		self::TASK_FIREWALL          => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array(
				'page' => 'durabl-waf',
				'hash' => 'owasp-mode',
			),
		),
		self::TASK_BRUTE_FORCE       => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array(
				'page' => 'durabl-login-security',
				'args' => array( 'subpage' => 'settings' ),
			),
		),
		self::TASK_CORE_UPDATES      => array(
			'group'    => self::GROUP_UPDATES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_DURABL_UPDATE     => array(
			'group'    => self::GROUP_UPDATES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_HIGH,
			// Durabl does not update itself from its own request ({@see ScanUpdateService}).
			'fix'      => array( 'admin_path' => 'plugins.php' ),
		),
		self::TASK_PLUGIN_UPDATES    => array(
			'group'    => self::GROUP_UPDATES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_MEDIUM,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_THEME_UPDATES     => array(
			'group'    => self::GROUP_UPDATES,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_LOW,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_SUSPICIOUS_ADMINS => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_FINDING,
			'severity' => ScanIssue::SEVERITY_MEDIUM,
			'fix'      => array( 'page' => 'durabl-scan' ),
		),
		self::TASK_TWO_FACTOR        => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_MEDIUM,
			'fix'      => array(
				'page' => 'durabl-login-security',
				'args' => array( 'subpage' => 'settings' ),
			),
		),
		self::TASK_XMLRPC            => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_MEDIUM,
			'fix'      => array(
				'page' => 'durabl-login-security',
				'args' => array( 'subpage' => 'settings' ),
			),
		),
		self::TASK_SITE_HARDENING    => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_MEDIUM,
			'fix'      => array(
				'page' => 'durabl-settings',
				'args' => array( 'subpage' => 'hardening' ),
			),
		),
		self::TASK_TLS_HSTS          => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_MEDIUM,
			'fix'      => array( 'page' => 'durabl-ssl-tls' ),
		),
		self::TASK_SECURITY_HEADERS  => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_LOW,
			'fix'      => array(
				'page' => 'durabl-settings',
				'args' => array( 'subpage' => 'headers' ),
			),
		),
		self::TASK_SCHEDULED_SCAN    => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_LOW,
			'fix'      => array(
				'page' => 'durabl-scan',
				'args' => array( 'subpage' => 'settings' ),
			),
		),
		self::TASK_SCAN_REPORTS      => array(
			'group'    => self::GROUP_TASKS,
			'kind'     => self::KIND_SETTING,
			'severity' => ScanIssue::SEVERITY_LOW,
			'fix'      => array(
				'page' => 'durabl-settings',
				'args' => array( 'subpage' => 'notifications' ),
			),
		),
	);

	/**
	 * The scan tasks: the finding types counted for each, and the checks that report
	 * them — at least one of which (every one, with `all`) the run must have covered
	 * ({@see self::covered()}) for an empty count to mean the problem is gone.
	 * `options` lists scan options the run must also have had on. `graded` counts a
	 * type only at the severities it lists, `feed` names the update feed the task needs
	 * answered ({@see ScanStatus::mark_update_feeds_unanswered()}), and `advisories`
	 * counts the advisories each finding names instead of the findings.
	 */
	private const SCAN_TASKS = array(
		self::TASK_VULNERABILITIES  => array(
			'types'      => array( CheckFinding::TYPE_VULNERABILITY ),
			'checks'     => array( ScanSettings::CHECK_KNOWN_VULNERABILITIES ),
			'advisories' => true,
		),
		self::TASK_CORE_UPDATES     => array(
			'types'   => array( CheckFinding::TYPE_CORE_UPDATE ),
			'checks'  => array( ScanSettings::CHECK_OUTDATED_VERSIONS ),
			'options' => array( ScanGeneral::OPTION_OUTDATED_VERSIONS ),
			'feed'    => ScanStatus::UPDATE_FEED_CORE,
		),
		self::TASK_PLUGIN_UPDATES   => array(
			'types'   => array( CheckFinding::TYPE_PLUGIN_UPDATE ),
			'checks'  => array( ScanSettings::CHECK_OUTDATED_VERSIONS ),
			'options' => array( ScanGeneral::OPTION_OUTDATED_VERSIONS ),
			'feed'    => ScanStatus::UPDATE_FEED_PLUGINS,
		),
		self::TASK_THEME_UPDATES    => array(
			'types'   => array( CheckFinding::TYPE_THEME_UPDATE ),
			'checks'  => array( ScanSettings::CHECK_OUTDATED_VERSIONS ),
			'options' => array( ScanGeneral::OPTION_OUTDATED_VERSIONS ),
			'feed'    => ScanStatus::UPDATE_FEED_THEMES,
		),
		self::TASK_PHP_VERSION      => array(
			'types'  => array( CheckFinding::TYPE_PHP_OUTDATED ),
			'checks' => array( ScanSettings::CHECK_OUTDATED_VERSIONS ),
		),
		self::TASK_MODIFIED_FILES   => array(
			'types'  => array( CheckFinding::TYPE_CORE_FILE ),
			'checks' => array( ScanSettings::CHECK_CORE_FILE_HASH, ScanSettings::CHECK_PLUGIN_FILE_HASH, ScanSettings::CHECK_THEME_FILE_HASH ),
			// Core, plugins and themes are three separate verifications.
			'all'    => true,
			// A changed, added, deleted or oversized plugin or theme file is medium. The low
			// one is a plugin or theme that could not be verified: it names no changed file,
			// since its files were not compared.
			'graded' => array(
				CheckFinding::TYPE_PLUGIN_FILE => array( ScanIssue::SEVERITY_CRITICAL, ScanIssue::SEVERITY_HIGH, ScanIssue::SEVERITY_MEDIUM ),
				CheckFinding::TYPE_THEME_FILE  => array( ScanIssue::SEVERITY_CRITICAL, ScanIssue::SEVERITY_HIGH, ScanIssue::SEVERITY_MEDIUM ),
			),
		),
		self::TASK_MALWARE          => array(
			'types'  => array( CheckFinding::TYPE_MALWARE, CheckFinding::TYPE_SUSPECTED_FILE, CheckFinding::TYPE_BLOCKLISTED_FILE_URL ),
			// Only a file-content engine says the files are clean; the quarantined
			// files probe answers a narrower question.
			'checks' => array( ScanSettings::CHECK_FILE_CONTENT_MALWARE, ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS ),
			// A run whose plan gave modified files to the remote analysis left them to it alone.
			'remote' => true,
			// A file flagged before that this pass could not read again is raised high
			// (`previously_flagged`); a file too large or unreadable is raised low and
			// says nothing about an infection. The AI analysis preview is high when it
			// flagged a file and low otherwise, a summary still awaiting its totals included
			// (`MalwareFindingFactory::preview_summary()`).
			'graded' => array(
				CheckFinding::TYPE_UNSCANNED_FILE          => array( ScanIssue::SEVERITY_HIGH ),
				CheckFinding::TYPE_REMOTE_ANALYSIS_PREVIEW => array( ScanIssue::SEVERITY_HIGH ),
			),
		),
		self::TASK_DATABASE_CONTENT => array(
			'types'   => array( CheckFinding::TYPE_SUSPICIOUS_CONTENT, CheckFinding::TYPE_BAD_POST_TITLE, CheckFinding::TYPE_BLOCKLISTED_URL ),
			'checks'  => array( ScanSettings::CHECK_DATABASE_CONTENT ),
			// Posts, comments and options are three passes of one check, each behind its option.
			'options' => array( ScanGeneral::OPTION_SCAN_POSTS, ScanGeneral::OPTION_SCAN_COMMENTS, ScanGeneral::OPTION_SCAN_OPTIONS ),
		),
		self::TASK_WEAK_PASSWORDS   => array(
			'types'  => array( CheckFinding::TYPE_WEAK_PASSWORD ),
			'checks' => array( ScanSettings::CHECK_WEAK_PASSWORDS ),
		),
		self::TASK_EXPOSED_FILES    => array(
			'types'  => array( CheckFinding::TYPE_PUBLIC_FILE ),
			'checks' => array( ScanSettings::CHECK_PUBLIC_CONFIG ),
		),
		self::TASK_BLOCKLISTS       => array(
			'types'  => array( SpamvertisingCheck::TYPE_LISTED, SpamCheck::TYPE_LISTED ),
			'checks' => array( ScanSettings::CHECK_SPAMVERTISING, ScanSettings::CHECK_SPAM_CHECK ),
			// The domain and the server IP are two lookups; one answering says nothing
			// about the other.
			'all'    => true,
		),
	);

	/** @var ScanRunsRepository */
	private $runs;

	/** @var ScanIssuesRepository */
	private $issues;

	/** @var ScanStatus */
	private $status;

	/** @var AdminUserMonitor */
	private $admins;

	/** @var OWASPSettingsService */
	private $owasp;

	/** @var RemoteZoneService */
	private $remote;

	/** @var DomainConnection */
	private $domain;

	/** @var OnboardingService */
	private $onboarding;

	/** @var IncrementalFindingsService|null */
	private $monitoring;

	/** @var ScanIgnoreRuleService|null */
	private $ignore_rules;

	/** @var SettingsSetupService|null */
	private $setup;

	/** @var ScanLockGuard|null */
	private $scan_lock;

	/** @var ?int */
	private $run_id;

	/** @var array<string,int> */
	private $open_by_type = array();

	/** @var array<string,array<string,int>> type => severity => open findings */
	private $severities_by_type = array();

	/** @var array<string,array<string,array<string,int>>> type => severity => area => open findings */
	private $components_by_severity = array();

	/** @var bool background monitoring held more findings than it reads */
	private $monitoring_truncated = false;

	/** @var ScanIncrementalFinding[] background monitoring's visible findings, as the latest read listed them */
	private $monitoring_items = array();

	/** @var ?string the newer Durabl version WordPress offers, read by {@see self::durabl_update()} */
	private $durabl_offer;

	/** @var object[] administrators named "admin", read by {@see self::admin_username()} */
	private $risky_admins = array();

	/** @var ?string[] */
	private $completed_checks;

	/** @var ?string[] the scan options the latest closed run ran with, null when unknown */
	private $run_options;

	/** @var ?int[] the dismissals' ignore rules the latest closed run matched, null when unknown */
	private $run_suppressed;

	/** @var ?bool whether the latest closed run's plan gave modified files to the remote analysis */
	private $remote_planned;

	/** @var bool whether the latest closed run read the home page over HTTPS and so judged HSTS */
	private $hsts_judged = false;

	/** @var string[] the update feeds WordPress.org did not answer in the latest closed run */
	private $feeds_unanswered = array();

	/** @var array<string,ScanIssue[]> the latest closed run's open findings, read once per type */
	private $open_rows = array();

	/** @var ScanIssue[]|null */
	private $header_rows;

	/** @var array<string,mixed>|false|null */
	private $zone_security;

	public function __construct(
		ScanRunsRepository $runs,
		ScanIssuesRepository $issues,
		ScanStatus $status,
		AdminUserMonitor $admins,
		OWASPSettingsService $owasp,
		RemoteZoneService $remote,
		DomainConnection $domain,
		OnboardingService $onboarding,
		?IncrementalFindingsService $monitoring = null,
		?ScanIgnoreRuleService $ignore_rules = null,
		?SettingsSetupService $setup = null,
		?ScanLockGuard $scan_lock = null
	) {
		$this->runs         = $runs;
		$this->issues       = $issues;
		$this->status       = $status;
		$this->admins       = $admins;
		$this->owasp        = $owasp;
		$this->remote       = $remote;
		$this->domain       = $domain;
		$this->onboarding   = $onboarding;
		$this->monitoring   = $monitoring;
		$this->ignore_rules = $ignore_rules;
		$this->setup        = $setup;
		$this->scan_lock    = $scan_lock;
	}

	/**
	 * Every task with its state, plus the progress over the listed tasks. While a scan
	 * runs, finding tasks offer no one-click fix: their findings are about to be replaced.
	 * A read only: dismissals are ended when a scan closes ({@see self::record_coverage()}).
	 *
	 * @return array{
	 *   tasks: array<int,array{key:string,kind:string,group:string,dismissible:bool,severity:string,state:string,count:?int,details:?array<string,mixed>,fix:?array<string,mixed>,action:SetupAction|FindingAction|UpdatesAction|null}>,
	 *   done: int,
	 *   total: int,
	 *   percent: ?int,
	 *   open: array{total:int,critical:int,high:int,medium:int,low:int},
	 *   scan_run_id: ?int,
	 *   scanned_at: ?string,
	 *   scan_active: bool
	 * }
	 */
	public function summary(): array {
		$run         = $this->load_scan();
		$scan_active = $this->scan_active();

		$tasks   = array();
		$done    = 0;
		$unknown = 0;
		$open    = array(
			'total'                      => 0,
			ScanIssue::SEVERITY_CRITICAL => 0,
			ScanIssue::SEVERITY_HIGH     => 0,
			ScanIssue::SEVERITY_MEDIUM   => 0,
			ScanIssue::SEVERITY_LOW      => 0,
		);

		$dismissed = self::dismissals();

		foreach ( self::CATALOGUE as $key => $entry ) {
			list( $state, $count ) = $this->resolve( $key );
			if ( isset( $dismissed[ $key ] ) && self::STATE_OPEN !== $state && ! $this->dismissal_ended( $state, $dismissed[ $key ] ) ) {
				$state = self::STATE_DISMISSED;
			}
			if ( self::STATE_DISMISSED === $state ) {
				$count = null;
			}
			$severity = self::STATE_OPEN === $state ? $this->severity( $key, $entry['severity'] ) : $entry['severity'];

			if ( self::STATE_DONE === $state ) {
				++$done;
			} elseif ( self::STATE_OPEN === $state ) {
				++$open['total'];
				++$open[ $severity ];
			} elseif ( self::STATE_UNKNOWN === $state ) {
				++$unknown;
			}

			$tasks[] = array(
				'key'         => $key,
				'kind'        => $entry['kind'],
				'group'       => $entry['group'],
				'dismissible' => in_array( $key, self::DISMISSIBLE, true ),
				'severity'    => $severity,
				'state'       => $state,
				'count'       => $count,
				'details'     => self::STATE_OPEN === $state ? $this->details( $key, (int) $count ) : null,
				'fix'         => self::fix( $entry['fix'], $state ),
				'action'      => self::STATE_OPEN === $state && ! ( $scan_active && self::KIND_FINDING === $entry['kind'] ) ? $this->action( $key ) : null,
			);
		}

		$total = $done + $open['total'] + $unknown;

		return array(
			'tasks'       => $tasks,
			'done'        => $done,
			'total'       => $total,
			'percent'     => $total > 0 ? (int) floor( $done * 100 / $total ) : null,
			'open'        => $open,
			'scan_run_id' => $this->run_id,
			'scanned_at'  => null !== $run ? $run->finished_at : null,
			'scan_active' => $scan_active,
		);
	}

	/** Whether a scan is pending or running. */
	private function scan_active(): bool {
		return null !== $this->scan_lock && $this->scan_lock->is_in_progress();
	}

	/**
	 * Dismiss an open scan finding task: each finding behind it is ignored the way Scan
	 * Results' "until the file changes" ignores one, and the task is hidden until a finding
	 * those rules do not cover is found or a later scan shows the problem gone, which
	 * ends the dismissal and deletes its rules ({@see self::end_dismissals()}).
	 *
	 * One call ignores at most {@see self::DISMISS_BATCH} findings and tries at most
	 * {@see self::DISMISS_ATTEMPTS}, scan issues in id order. While `dismiss.partial` is true
	 * the client calls again with `dismiss.after`, `dismiss.run_id` and `dismiss.watermark`,
	 * so one dismissal tries each finding once. A finding whose file cannot be fingerprinted
	 * stays listed and is counted in `dismiss.skipped`: a permanent rule would hide the next
	 * payload. The first call of a dismissal that can ignore none is refused, and so is a
	 * first call whose `$expect` no longer matches the latest closed run or the task's
	 * count, and a later call made after another run closed.
	 *
	 * The first call fixes the latest closed run and the watermark of the newest background
	 * finding it saw; every call ignores background findings up to that watermark only, so
	 * a detection made during the dismissal stays listed.
	 *
	 * @param ?int                                  $after  the previous call's `dismiss.after`; null starts a dismissal
	 * @param ?array{run_id:?int,count:int}         $expect what the task showed when Dismiss was chosen
	 * @param ?array{run_id:?int,watermark:?string} $round  the previous call's `dismiss.run_id` and `dismiss.watermark`, required with `$after`
	 * @return array<string,mixed>|\WP_Error the summary, with `dismiss: { partial, remaining, skipped, after, run_id, watermark }`
	 */
	public function dismiss( string $key, ?int $after = null, ?array $expect = null, ?array $round = null ) {
		$ignore_rules = $this->ignore_rules;
		if ( null === $ignore_rules ) {
			return ApiError::internal( 'task_dismiss_unavailable' );
		}
		if ( ! in_array( $key, self::DISMISSIBLE, true ) ) {
			return ApiError::not_found( 'task_not_dismissible', __( 'This task cannot be dismissed', 'durabl' ) );
		}
		if ( null !== $after ) {
			$watermark = $round['watermark'] ?? null;
			if ( null === $round || ! array_key_exists( 'run_id', $round ) || ! array_key_exists( 'watermark', $round )
				|| ( null !== $watermark && 1 !== preg_match( IncrementalFindingsService::WATERMARK_PATTERN, (string) $watermark ) ) ) {
				return ApiError::validation( 'dismiss_round_invalid', __( 'Provide the scan run and watermark returned by the previous response', 'durabl' ) );
			}
		}
		if ( $this->scan_active() ) {
			return self::scan_in_progress();
		}

		$attempt = NamedLock::attempt_network(
			self::DISMISSALS_LOCK,
			5,
			function () use ( $ignore_rules, $key, $after, $expect, $round ) {
				return $this->dismiss_batch( $ignore_rules, $key, $after, $expect, $round );
			}
		);
		if ( $attempt->busy() ) {
			return ApiError::precondition( 'security_tasks_busy', __( 'Another change to the security tasks is being saved. Try again.', 'durabl' ) );
		}
		$batch = $attempt->unsupported() ? $this->dismiss_batch( $ignore_rules, $key, $after, $expect, $round ) : $attempt->result();
		if ( is_wp_error( $batch ) ) {
			return $batch;
		}
		if ( null === $batch ) {
			return ApiError::internal( 'task_dismiss_unavailable' );
		}

		$summary            = $this->summary();
		$summary['dismiss'] = array(
			'partial'   => $batch['remaining'] > 0,
			'remaining' => $batch['remaining'],
			'skipped'   => $batch['skipped'],
			'after'     => $batch['after'],
			'run_id'    => $batch['run_id'],
			'watermark' => $batch['watermark'],
		);

		return $summary;
	}

	private static function scan_in_progress(): \WP_Error {
		return ApiError::precondition( 'scan_in_progress', __( 'Wait for the scan to finish before dismissing tasks', 'durabl' ) );
	}

	/**
	 * Ignore the next batch of a task's open findings and merge their rules into its
	 * dismissal. Runs under {@see self::DISMISSALS_LOCK} where the server supports
	 * advisory locks, unserialised otherwise. Reads one window of scan issues past
	 * `$after` ({@see self::dismiss_window()}).
	 *
	 * @param value-of<self::DISMISSIBLE>            $key
	 * @param ?int                                  $after  the last scan issue id an earlier call of this dismissal tried
	 * @param ?array{run_id:?int,count:int}         $expect what the task showed when Dismiss was chosen
	 * @param ?array{run_id:?int,watermark:?string} $round  what the first call of this dismissal fixed
	 * @return array{remaining:int,skipped:int,after:int,run_id:?int,watermark:?string}|\WP_Error
	 */
	private function dismiss_batch( ScanIgnoreRuleService $ignore_rules, string $key, ?int $after, ?array $expect, ?array $round ) {
		if ( $this->scan_active() ) {
			return self::scan_in_progress();
		}

		$this->load_scan();
		list( $state, $count ) = $this->resolve( $key );
		if ( null !== $after ) {
			// A later call goes on only over the run the first call read.
			$changed = ( isset( $round['run_id'] ) ? (int) $round['run_id'] : null ) !== $this->run_id;
		} else {
			$changed = null !== $expect && self::expectation_differs( $expect, $this->run_id, self::STATE_OPEN === $state ? $count : null );
		}
		if ( $changed ) {
			return ApiError::precondition( 'task_changed', __( 'This task changed since it was shown. Review it again before dismissing.', 'durabl' ) );
		}
		if ( self::STATE_OPEN !== $state ) {
			return ApiError::precondition( 'task_not_open', __( 'This task has nothing left to dismiss', 'durabl' ) );
		}

		$task      = self::SCAN_TASKS[ $key ];
		$cursor    = null !== $after ? $after : 0;
		$watermark = null !== $after ? ( $round['watermark'] ?? null ) : $this->monitoring_watermark( $task['types'] );

		list( $pending, $exhausted, $boundary ) = $this->dismiss_window( $task, $cursor );

		// Background findings follow the last scan issue, up to the watermark: one detected
		// since the dismissal began stays listed. One without content bytes has no
		// fingerprint to expire on, which the ignore service refuses, so it is counted
		// rather than tried.
		$unhashed = 0;
		if ( $exhausted && null !== $this->monitoring && null !== $watermark ) {
			/** @var ScanIncrementalFinding $finding */
			foreach ( $this->monitoring->results( $this->run_id )['items'] as $finding ) {
				if ( ! in_array( (string) $finding->type, $task['types'], true )
					|| strcmp( IncrementalFindingsService::watermark( $finding ), (string) $watermark ) > 0 ) {
					continue;
				}
				if ( '' === $finding->content_sha256 ) {
					++$unhashed;
					continue;
				}
				$pending[] = $finding;
			}
		}

		$rules   = array();
		$tried   = 0;
		$skipped = 0;
		// Runs whose issues were ignored: recounted once for the batch, on every way out,
		// rather than once per issue.
		$recount = array();
		try {
			foreach ( $pending as $finding ) {
				if ( count( $rules ) >= self::DISMISS_BATCH || $tried >= self::DISMISS_ATTEMPTS ) {
					break;
				}
				++$tried;
				if ( $finding instanceof ScanIncrementalFinding ) {
					$result = $ignore_rules->ignore_monitoring_finding( $finding, ScanIssue::STATUS_IGNORED_UNTIL );
				} else {
					$cursor = (int) $finding->id;
					$result = $ignore_rules->update_issue_status( (int) $finding->id, ScanIssue::STATUS_IGNORED_UNTIL, false );
					if ( ! is_wp_error( $result ) ) {
						$recount[ $result->scan_run_id ] = true;
					}
				}
				if ( ! is_wp_error( $result ) ) {
					$rules[] = (int) $result->id;
				} elseif ( 'no_file_fingerprint' === $result->get_error_code() ) {
					++$skipped;
				} else {
					self::store_dismissal( $key, $this->run_id, $rules );
					return $result;
				}
			}
		} finally {
			foreach ( array_keys( $recount ) as $run_id ) {
				$ignore_rules->recount_run( (int) $run_id );
			}
		}

		$remaining = count( $pending ) - $tried;
		if ( ! $exhausted && 0 === $remaining ) {
			// Every finding of the window was tried and more are past it: the next call
			// starts after the window.
			$remaining = 1;
			$cursor    = $boundary;
		}
		if ( 0 === $remaining ) {
			// `after` does not page the background findings, so only the last call counts them.
			$skipped += $unhashed;
		}

		if ( array() === $rules && null === $after && 0 === $remaining ) {
			return ApiError::precondition(
				'task_not_dismissed',
				__( 'These findings name files that cannot be read now. Run a new scan, then try again.', 'durabl' )
			);
		}

		self::store_dismissal( $key, $this->run_id, $rules );

		return array(
			'remaining' => $remaining,
			'skipped'   => $skipped,
			'after'     => $cursor,
			'run_id'    => $this->run_id,
			'watermark' => $watermark,
		);
	}

	/**
	 * The watermark of the newest background finding of these types the latest read
	 * listed; null when it listed none.
	 *
	 * @param string[] $types
	 */
	private function monitoring_watermark( array $types ): ?string {
		$newest = null;
		foreach ( $this->monitoring_items as $finding ) {
			if ( in_array( (string) $finding->type, $types, true ) ) {
				$newest = max( (string) $newest, IncrementalFindingsService::watermark( $finding ) );
			}
		}

		return $newest;
	}

	/**
	 * The scan issues one dismiss call may try, in id order past `$cursor`: the task's types
	 * and each graded type are read at most {@see self::DISMISS_ATTEMPTS} plus one at a time,
	 * a graded type at its listed severities only, so the findings the task does not count
	 * cannot fill the window. A read that came back full ends the window at its last id,
	 * past which the others' rows wait for the next call.
	 *
	 * @param array{types:string[],graded?:array<string,string[]>} $task a {@see self::SCAN_TASKS} entry
	 * @return array{0:ScanIssue[],1:bool,2:int} the issues, whether no more are left past them, and the window's last id
	 */
	private function dismiss_window( array $task, int $cursor ): array {
		if ( null === $this->run_id ) {
			return array( array(), true, $cursor );
		}

		$graded = $task['graded'] ?? array();
		$sets   = array( array( $task['types'], null ) );
		foreach ( $graded as $type => $severities ) {
			$sets[] = array( array( $type ), $severities );
		}

		$limit    = self::DISMISS_ATTEMPTS + 1;
		$rows     = array();
		$boundary = null;
		foreach ( $sets as list( $types, $severities ) ) {
			if ( array() === $types ) {
				continue;
			}
			$read = $this->issues->find_open_by_types( $this->run_id, $types, $cursor, $limit, $severities );
			if ( count( $read ) >= $limit ) {
				$last     = (int) $read[ count( $read ) - 1 ]->id;
				$boundary = null === $boundary ? $last : min( $boundary, $last );
			}
			foreach ( $read as $issue ) {
				if ( self::graded_in( $graded, $issue ) && ! self::is_durabl_update( $issue ) ) {
					$rows[] = $issue;
				}
			}
		}

		$window = array();
		foreach ( $rows as $issue ) {
			if ( null === $boundary || (int) $issue->id <= $boundary ) {
				$window[] = $issue;
			}
		}
		usort(
			$window,
			static function ( ScanIssue $a, ScanIssue $b ): int {
				return (int) $a->id <=> (int) $b->id;
			}
		);

		return array( $window, null === $boundary, null === $boundary ? $cursor : $boundary );
	}

	/**
	 * Whether the task differs from what the client showed: another closed run, or
	 * another count than {@see self::summary()} reports.
	 *
	 * @param array<string,mixed> $expect
	 */
	private static function expectation_differs( array $expect, ?int $run_id, ?int $count ): bool {
		$expected_run = isset( $expect['run_id'] ) ? (int) $expect['run_id'] : null;
		$expected     = isset( $expect['count'] ) ? (int) $expect['count'] : null;

		return $expected_run !== $run_id || $expected !== $count;
	}

	/**
	 * Merge ignore rules into a task's dismissal as stored now.
	 *
	 * @param int[] $rules
	 */
	private static function store_dismissal( string $key, ?int $run_id, array $rules ): void {
		if ( array() === $rules ) {
			return;
		}

		$dismissed = self::fresh_dismissals();
		$current   = $dismissed[ $key ] ?? null;
		$kept      = is_array( $current ) && is_array( $current['rules'] ?? null ) ? array_map( 'intval', $current['rules'] ) : array();
		$since     = is_array( $current ) && isset( $current['run_id'] ) ? (int) $current['run_id'] : null;

		$dismissed[ $key ] = array(
			'run_id' => null !== $run_id ? $run_id : $since,
			'rules'  => array_values( array_unique( array_merge( $kept, $rules ) ) ),
		);
		NetworkOptions::update( self::OPTION_DISMISSED, $dismissed, false );
	}

	/**
	 * The dismissed tasks as stored now, past any copy cached earlier in the request.
	 *
	 * @return array<string,mixed>
	 */
	private static function fresh_dismissals(): array {
		NetworkOptions::flush_cache( self::OPTION_DISMISSED );

		return self::dismissals();
	}

	/**
	 * The dismissed tasks, by key.
	 *
	 * @return array<string,array{run_id:?int,rules:int[]}>
	 */
	private static function dismissals(): array {
		$stored = NetworkOptions::get( self::OPTION_DISMISSED, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Whether a dismissal has ended: the task is done in a closed run newer than the
	 * dismissal, which covered the task and matched none of its rules. A dismissal made
	 * before any closed run ends with the first run that covers the task.
	 *
	 * @param mixed $record
	 */
	private function dismissal_ended( string $state, $record ): bool {
		$since = is_array( $record ) && isset( $record['run_id'] ) ? (int) $record['run_id'] : 0;

		return self::STATE_DONE === $state && null !== $this->run_id && $this->run_id > $since
			&& ! $this->suppressed_in_latest_run( self::record_rules( $record ) );
	}

	/**
	 * The ignore rule ids a dismissal recorded.
	 *
	 * @param mixed $record
	 * @return int[]
	 */
	private static function record_rules( $record ): array {
		return is_array( $record ) && is_array( $record['rules'] ?? null ) ? array_values( array_map( 'intval', $record['rules'] ) ) : array();
	}

	/**
	 * End the dismissals the closed run shows are over ({@see self::dismissal_ended()}):
	 * drop each record and delete the ignore rules it wrote that are still in place, so a
	 * recurrence of the problem is listed again instead of matching a rule nobody asked
	 * to keep. Runs under {@see self::DISMISSALS_LOCK} on the records as stored now; a
	 * lock held past the wait leaves them to the next closed run.
	 */
	private function end_dismissals( int $run_id ): void {
		$end = function () use ( $run_id ): void {
			$dismissed = self::fresh_dismissals();
			if ( array() === $dismissed ) {
				return;
			}
			$run = $this->load_scan();
			if ( null === $run || (int) $run->id !== $run_id ) {
				return;
			}

			$kept  = $dismissed;
			$rules = array();
			foreach ( $dismissed as $key => $record ) {
				list( $state ) = $this->resolve( (string) $key );
				if ( $this->dismissal_ended( $state, $record ) ) {
					unset( $kept[ $key ] );
					$rules = array_merge( $rules, self::record_rules( $record ) );
				}
			}
			if ( $kept === $dismissed ) {
				return;
			}

			NetworkOptions::update( self::OPTION_DISMISSED, $kept, false );
			$this->issues->delete_ignored_by_ids( array_values( array_unique( $rules ) ) );
		};

		$attempt = NamedLock::attempt_network( self::DISMISSALS_LOCK, self::END_DISMISSALS_WAIT, $end );
		if ( $attempt->unsupported() ) {
			$end();
		} elseif ( $attempt->busy() ) {
			Logger::log_warning( 'SecurityTasks: the dismissals lock was held when the scan closed; ended dismissals wait for the next scan.', array( 'run_id' => $run_id ) );
		}
	}

	/**
	 * Whether the latest closed run matched a finding against one of these rules; true
	 * when that is not known.
	 *
	 * @param int[] $rules
	 */
	private function suppressed_in_latest_run( array $rules ): bool {
		return null === $this->run_suppressed || array() !== array_intersect( $rules, $this->run_suppressed );
	}

	/**
	 * The dismissals' ignore rules the running scan matched so far, while that scan is this run.
	 *
	 * @return int[]
	 */
	private static function suppressed_live( int $run_id ): array {
		$seen = NetworkOptions::get( self::OPTION_SUPPRESSED, null );
		if ( ! is_array( $seen ) || (int) ( $seen['run_id'] ?? 0 ) !== $run_id || ! is_array( $seen['rules'] ?? null ) ) {
			return array();
		}

		return array_values( array_map( 'intval', $seen['rules'] ) );
	}

	/**
	 * Remember which dismissals' ignore rules the running scan matched a finding
	 * against ({@see ScanIgnoreRuleService::SUPPRESSED_HOOK}), so a later read can
	 * tell a problem still there from one that is gone. Rules no dismissal recorded
	 * are left out, which keeps the option small.
	 *
	 * @param int[] $rule_ids
	 */
	public static function note_suppressed( array $rule_ids ): void {
		$recorded = array();
		foreach ( self::dismissals() as $record ) {
			if ( is_array( $record ) && is_array( $record['rules'] ?? null ) ) {
				$recorded = array_merge( $recorded, array_map( 'intval', $record['rules'] ) );
			}
		}
		$hit = array_values( array_intersect( array_map( 'intval', $rule_ids ), $recorded ) );
		if ( array() === $hit ) {
			return;
		}

		$status = NetworkOptions::get( ScanStatus::OPTION_KEY, array() );
		$run_id = is_array( $status ) ? (int) ( $status['run_id'] ?? 0 ) : 0;
		if ( $run_id <= 0 ) {
			return;
		}

		$seen  = NetworkOptions::get( self::OPTION_SUPPRESSED, null );
		$rules = is_array( $seen ) && (int) ( $seen['run_id'] ?? 0 ) === $run_id && is_array( $seen['rules'] ?? null ) ? array_map( 'intval', $seen['rules'] ) : array();

		NetworkOptions::update(
			self::OPTION_SUPPRESSED,
			array(
				'run_id' => $run_id,
				'rules'  => array_values( array_unique( array_merge( $rules, $hit ) ) ),
			),
			false
		);
	}

	/**
	 * One task's state from its source.
	 *
	 * @return array{0:string,1:?int} the task's state and, while open, how many items
	 *   are behind it (`null` for a task that is one switch)
	 */
	private function resolve( string $key ): array {
		if ( isset( self::SCAN_TASKS[ $key ] ) ) {
			return $this->from_scan( self::SCAN_TASKS[ $key ] );
		}

		switch ( $key ) {
			case self::TASK_DURABL_UPDATE:
				return $this->durabl_update();
			case self::TASK_ADMIN_USERNAME:
				return $this->admin_username();
			case self::TASK_SUSPICIOUS_ADMINS:
				return $this->suspicious_admins();
			case self::TASK_TWO_FACTOR:
				return self::switch_state(
					TwoFactorPolicy::two_factor_enabled()
						&& MethodPolicy::REQUIRED === MethodPolicy::policy_for_role( TwoFactorPolicy::OPTION_ROLES, self::ADMINISTRATOR )
				);
			case self::TASK_BRUTE_FORCE:
				return self::switch_state( LoginLimiter::is_enabled() );
			case self::TASK_XMLRPC:
				return $this->xmlrpc();
			case self::TASK_SITE_HARDENING:
				return $this->site_hardening();
			case self::TASK_SECURITY_HEADERS:
				return $this->security_headers();
			case self::TASK_HTTPS:
				return $this->https();
			case self::TASK_TLS_HSTS:
				return $this->tls_hsts();
			case self::TASK_FIREWALL:
				return $this->firewall();
			case self::TASK_SCHEDULED_SCAN:
				return self::switch_state( null !== OnboardingService::next_scan_run( ScanSchedule::get() ) );
			case self::TASK_SCAN_REPORTS:
				// On and reaching someone — Getting started's definition.
				return self::switch_state( $this->onboarding->scan_reports_active() );
		}

		return array( self::STATE_UNKNOWN, null );
	}

	/**
	 * The latest closed run and its coverage — as recorded when it closed, else from the
	 * live scan status while that still describes it. Neither answering leaves the
	 * coverage unknown, so no scan task without findings reads as done.
	 */
	private function load_scan(): ?ScanRun {
		$this->open_by_type           = array();
		$this->severities_by_type     = array();
		$this->components_by_severity = array();
		$this->header_rows            = null;
		$this->open_rows              = array();
		$this->completed_checks       = null;
		$this->run_options            = null;
		$this->run_suppressed         = null;
		$this->remote_planned         = null;
		$this->hsts_judged            = false;
		$this->feeds_unanswered       = array();
		$this->monitoring_truncated   = false;
		$this->monitoring_items       = array();

		$run          = $this->runs->latest_closed();
		$this->run_id = null !== $run ? (int) $run->id : null;

		$this->count_monitoring();
		if ( null === $run ) {
			return null;
		}

		$run_id = (int) $run->id;
		foreach ( $this->issues->count_open_grouped( $run_id ) as $group ) {
			$this->count_open( $group['type'], $group['severity'], $group['component'], $group['count'] );
		}

		$coverage = NetworkOptions::get( self::OPTION_COVERAGE, null );
		if ( is_array( $coverage ) && (int) ( $coverage['run_id'] ?? 0 ) === $run_id && is_array( $coverage['checks'] ?? null ) ) {
			$this->completed_checks = array_map( 'strval', $coverage['checks'] );
			$this->run_options      = is_array( $coverage['options'] ?? null ) ? array_map( 'strval', $coverage['options'] ) : null;
			$this->run_suppressed   = is_array( $coverage['suppressed'] ?? null ) ? array_map( 'intval', $coverage['suppressed'] ) : null;
			$this->remote_planned   = isset( $coverage['remote_planned'] ) ? (bool) $coverage['remote_planned'] : null;
			$this->hsts_judged      = ! empty( $coverage['hsts_judged'] );
			$this->feeds_unanswered = is_array( $coverage['update_feeds_unanswered'] ?? null ) ? array_map( 'strval', $coverage['update_feeds_unanswered'] ) : array();
		} else {
			$this->completed_checks = $this->completed_in_status( $run_id );
			if ( null !== $this->completed_checks ) {
				$this->run_options      = $this->options_in_status( $run_id );
				$this->run_suppressed   = self::suppressed_live( $run_id );
				$this->remote_planned   = $this->status->malware_phase_planned( $run_id, ScanStatus::MALWARE_PHASE_REMOTE );
				$this->hsts_judged      = $this->hsts_judged_in_status( $run_id );
				$this->feeds_unanswered = $this->feeds_unanswered_in_status( $run_id );
			}
		}

		return $run;
	}

	/**
	 * Background monitoring's visible findings — those the run does not list and no
	 * ignore rule hides, as Scan Results lists them beside the run's issues. A file
	 * found after the run, or left unchanged since, is in no run at all.
	 */
	private function count_monitoring(): void {
		if ( null === $this->monitoring ) {
			return;
		}

		$results                    = $this->monitoring->results( $this->run_id );
		$this->monitoring_truncated = ! empty( $results['truncated'] );
		$this->monitoring_items     = $results['items'];
		/** @var ScanIncrementalFinding $finding */
		foreach ( $results['items'] as $finding ) {
			$this->count_open( (string) $finding->type, (string) $finding->severity, $finding->component(), 1 );
		}
	}

	private function count_open( string $type, string $severity, string $component, int $count ): void {
		$this->open_by_type[ $type ] = ( $this->open_by_type[ $type ] ?? 0 ) + $count;

		$this->severities_by_type[ $type ][ $severity ] = ( $this->severities_by_type[ $type ][ $severity ] ?? 0 ) + $count;
		if ( '' !== $component ) {
			$this->components_by_severity[ $type ][ $severity ][ $component ] = ( $this->components_by_severity[ $type ][ $severity ][ $component ] ?? 0 ) + $count;
		}
	}

	/**
	 * Record a closed run's coverage ({@see self::OPTION_COVERAGE}) on `durabl_scan_complete`,
	 * while the live scan status and {@see self::OPTION_SUPPRESSED} still describe that run,
	 * then end the dismissals that run shows are over.
	 */
	public function record_coverage( int $run_id ): void {
		$checks = $this->completed_in_status( $run_id );
		if ( null === $checks ) {
			return;
		}

		NetworkOptions::update(
			self::OPTION_COVERAGE,
			array(
				'run_id'                  => $run_id,
				'checks'                  => $checks,
				'options'                 => $this->options_in_status( $run_id ),
				'suppressed'              => self::suppressed_live( $run_id ),
				'remote_planned'          => $this->status->malware_phase_planned( $run_id, ScanStatus::MALWARE_PHASE_REMOTE ),
				'hsts_judged'             => $this->hsts_judged_in_status( $run_id ),
				'update_feeds_unanswered' => $this->feeds_unanswered_in_status( $run_id ),
			),
			false
		);

		$this->end_dismissals( $run_id );
	}

	/**
	 * Whether the live scan status says this run read the home page over HTTPS
	 * ({@see ScanStatus::mark_hsts_judged()}), while it describes this run.
	 */
	private function hsts_judged_in_status( int $run_id ): bool {
		$status = $this->status->get();

		return (string) ( $status['run_id'] ?? '' ) === (string) $run_id && ! empty( $status['hsts_judged'] );
	}

	/**
	 * The update feeds the live scan status says WordPress.org did not answer in this run
	 * ({@see ScanStatus::mark_update_feeds_unanswered()}), while it describes this run.
	 *
	 * @return string[]
	 */
	private function feeds_unanswered_in_status( int $run_id ): array {
		$status = $this->status->get();
		if ( (string) ( $status['run_id'] ?? '' ) !== (string) $run_id || ! is_array( $status['update_feeds_unanswered'] ?? null ) ) {
			return array();
		}

		return array_values( array_map( 'strval', $status['update_feeds_unanswered'] ) );
	}

	/**
	 * The scan options the live scan status says this run ran with — the map frozen
	 * when it started — while it describes this run.
	 *
	 * @return ?string[]
	 */
	private function options_in_status( int $run_id ): ?array {
		$status = $this->status->get();
		if ( (string) ( $status['run_id'] ?? '' ) !== (string) $run_id || ! is_array( $status['scan_options'] ?? null ) ) {
			return null;
		}

		$enabled = array_filter(
			$status['scan_options'],
			static function ( $on ): bool {
				return ! empty( $on );
			}
		);

		return array_values( array_map( 'strval', array_keys( $enabled ) ) );
	}

	/**
	 * Whether the latest closed run ran with every one of these scan options on. A run
	 * whose options were not recorded ran with none, as far as this can tell.
	 *
	 * @param string[] $options
	 */
	private function options_covered( array $options ): bool {
		if ( array() === $options ) {
			return true;
		}

		return null !== $this->run_options && array() === array_diff( $options, $this->run_options );
	}

	/**
	 * The latest closed run's open findings of these types, read once per type.
	 *
	 * @param string[] $types
	 * @return ScanIssue[]
	 */
	private function open_rows( array $types ): array {
		if ( null === $this->run_id ) {
			return array();
		}

		$missing = array_values(
			array_filter(
				$types,
				function ( $type ) {
					return ! isset( $this->open_rows[ $type ] );
				}
			)
		);
		if ( array() !== $missing ) {
			foreach ( $missing as $type ) {
				$this->open_rows[ $type ] = array();
			}
			foreach ( $this->issues->find_open_by_types( $this->run_id, $missing ) as $issue ) {
				$this->open_rows[ (string) $issue->type ][] = $issue;
			}
		}

		$rows = array();
		foreach ( $types as $type ) {
			$rows = array_merge( $rows, $this->open_rows[ $type ] );
		}
		return $rows;
	}

	/**
	 * The checks the live scan status reports completed with a verdict, while it
	 * describes this run.
	 *
	 * @return ?string[]
	 */
	private function completed_in_status( int $run_id ): ?array {
		$status = $this->status->get();
		if ( (string) ( $status['run_id'] ?? '' ) !== (string) $run_id || ! is_array( $status['completed_check_ids'] ?? null ) ) {
			return null;
		}

		// A check that finished without looking (a skipped or unanswered lookup,
		// unreachable loopback probes) completed but covers nothing. Read from the
		// status, not from its findings, so an ignored coverage finding cannot hide it.
		//
		// When the key is missing entirely (runs closed before unverified tracking
		// existed), we cannot trust any check as verified — return null so every
		// scan task reads as unknown rather than falsely "done".
		if ( ! array_key_exists( 'unverified_check_ids', $status ) ) {
			return null;
		}
		$unverified = is_array( $status['unverified_check_ids'] ) ? array_map( 'strval', $status['unverified_check_ids'] ) : array();

		return array_values( array_diff( array_map( 'strval', $status['completed_check_ids'] ), $unverified ) );
	}

	/**
	 * A scan task: open while the latest closed run or background monitoring holds an
	 * outstanding finding of its types.
	 *
	 * @param array{types:string[],checks:string[],all?:bool,options?:string[],remote?:bool,graded?:array<string,string[]>,feed?:string,advisories?:bool} $task a {@see self::SCAN_TASKS} entry
	 * @return array{0:string,1:?int}
	 */
	private function from_scan( array $task ): array {
		$count = $this->findings_count( $task );
		if ( $count > 0 ) {
			return array( self::STATE_OPEN, ! empty( $task['advisories'] ) ? $this->advisories_count( $task['types'], $count ) : $count );
		}
		// A truncated monitoring read leaves out the least severe findings, so for a type
		// monitoring records, none read is no proof.
		if ( null === $this->run_id
			|| ( $this->monitoring_truncated && array() !== array_intersect( $task['types'], self::MONITORING_TYPES ) ) ) {
			return array( self::STATE_UNKNOWN, null );
		}

		$covered = $this->covered( $task['checks'], ! empty( $task['all'] ) )
			&& $this->options_covered( $task['options'] ?? array() )
			&& ( empty( $task['remote'] ) || true !== $this->remote_planned
				|| $this->covered( array( ScanSettings::CHECK_REMOTE_MALWARE_ANALYSIS ) ) )
			// An update feed WordPress.org did not answer leaves its own task without a verdict.
			&& ( ! isset( $task['feed'] ) || ! in_array( $task['feed'], $this->feeds_unanswered, true ) );

		return array( $covered ? self::STATE_DONE : self::STATE_UNKNOWN, null );
	}

	/**
	 * The open findings a scan task counts: its types at any severity, its graded types
	 * at their listed severities only.
	 *
	 * @param array{types:string[],graded?:array<string,string[]>} $task a {@see self::SCAN_TASKS} entry
	 */
	private function findings_count( array $task ): int {
		$count = 0;
		foreach ( $task['types'] as $type ) {
			$count += $this->open_by_type[ $type ] ?? 0;
		}
		foreach ( $task['graded'] ?? array() as $type => $severities ) {
			foreach ( $severities as $severity ) {
				$count += $this->severities_by_type[ $type ][ $severity ] ?? 0;
			}
		}
		if ( in_array( CheckFinding::TYPE_PLUGIN_UPDATE, $task['types'], true ) ) {
			$count -= $this->durabl_update_findings();
		}

		return max( 0, $count );
	}

	/**
	 * The latest closed run's open plugin update findings for Durabl itself, which the
	 * Durabl update task reports instead of the plugin update task.
	 */
	private function durabl_update_findings(): int {
		if ( ( $this->open_by_type[ CheckFinding::TYPE_PLUGIN_UPDATE ] ?? 0 ) <= 0 ) {
			return 0;
		}

		$count = 0;
		foreach ( $this->open_rows( array( CheckFinding::TYPE_PLUGIN_UPDATE ) ) as $issue ) {
			if ( self::is_durabl_update( $issue ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * The advisories the open findings name: one finding per component, each counting the
	 * vulnerabilities it lists (one where it lists no number).
	 *
	 * @param string[] $types
	 */
	private function advisories_count( array $types, int $findings ): int {
		$advisories = 0;
		foreach ( $this->open_rows( $types ) as $issue ) {
			$named       = (int) ( $issue->context['vulnerability_count'] ?? 0 );
			$advisories += max( 1, $named );
		}

		return $advisories > 0 ? $advisories : $findings;
	}

	/**
	 * Whether the latest closed run covered at least one of the checks (every one, with
	 * `$all`): completed it with a verdict while one of the check's own options was on.
	 * A run whose coverage or options were not recorded covers nothing.
	 *
	 * @param string[] $checks
	 */
	private function covered( array $checks, bool $all = false ): bool {
		if ( null === $this->completed_checks ) {
			return false;
		}
		$met = array_filter(
			array_intersect( array_unique( $checks ), $this->completed_checks ),
			function ( string $check ): bool {
				return $this->enabled_in_run( $check );
			}
		);

		return $all ? count( $met ) === count( array_unique( $checks ) ) : array() !== $met;
	}

	/**
	 * Whether the latest closed run had one of the options that enable this check on. A
	 * check another check pulled in (the hash checks for the malware engines) runs
	 * without reporting, so completing it is not enough.
	 */
	private function enabled_in_run( string $check ): bool {
		$options = self::enabling_options()[ $check ] ?? array();
		if ( array() === $options ) {
			return true;
		}

		return null !== $this->run_options && array() !== array_intersect( $options, $this->run_options );
	}

	/**
	 * The scan options that enable each check, by check id.
	 *
	 * @return array<string,string[]>
	 */
	private static function enabling_options(): array {
		static $map = null;
		if ( null === $map ) {
			$map = array();
			foreach ( ScanGeneral::all() as $option ) {
				if ( ! in_array( $option->id, self::MODIFIER_OPTIONS, true ) ) {
					$map[ $option->check_id ][] = $option->id;
				}
			}
		}

		return $map;
	}

	/**
	 * Whether the hardening probes answered: the check marks itself unverified when
	 * they did not, so this is its coverage.
	 */
	private function probes_answered(): bool {
		return $this->covered( array( ScanSettings::CHECK_SITE_HARDENING ) );
	}

	/**
	 * Durabl's own update, read live from WordPress's plugin update feed (the
	 * `update_plugins` site transient) rather than from a scan, so an update installed
	 * from the Plugins screen closes the task at once. Open while the feed offers a newer
	 * Durabl; `unknown` while WordPress has not checked the installed plugins (no
	 * `checked` list), the scan's reading of an unanswered feed.
	 *
	 * @return array{0:string,1:?int}
	 */
	private function durabl_update(): array {
		$this->durabl_offer = null;

		$feed = get_site_transient( 'update_plugins' );
		if ( ! is_object( $feed ) ) {
			return array( self::STATE_UNKNOWN, null );
		}

		$offers = isset( $feed->response ) && is_array( $feed->response ) ? $feed->response : array();
		$offer  = $offers[ DURABL_PLUGIN_BASENAME ] ?? null;
		if ( is_object( $offer ) ) {
			$version            = (string) ( $offer->new_version ?? '' );
			$this->durabl_offer = '' !== $version ? $version : null;
			return array( self::STATE_OPEN, 1 );
		}

		return array( isset( $feed->checked ) && is_array( $feed->checked ) ? self::STATE_DONE : self::STATE_UNKNOWN, null );
	}

	/**
	 * Administrators signing in or shown as "admin", read live — one user query over
	 * the installation, not a per-blog walk — so a rename closes the task without a scan.
	 *
	 * @return array{0:string,1:?int}
	 */
	private function admin_username(): array {
		$this->risky_admins = $this->admins->admins_named( self::RISKY_ADMIN_NAME );
		$count              = count( $this->risky_admins );

		return $count > 0 ? array( self::STATE_OPEN, $count ) : array( self::STATE_DONE, null );
	}

	/**
	 * The scan's suspicious and dormant administrator findings, without the "admin"
	 * login, which the admin-username task already counts.
	 *
	 * @return array{0:string,1:?int}
	 */
	private function suspicious_admins(): array {
		if ( null === $this->run_id ) {
			return array( self::STATE_UNKNOWN, null );
		}

		$count = 0;
		if ( ( $this->open_by_type[ CheckFinding::TYPE_SUSPICIOUS_USER ] ?? 0 ) > 0 ) {
			foreach ( $this->open_rows( array( CheckFinding::TYPE_SUSPICIOUS_USER ) ) as $issue ) {
				if ( ! self::is_risky_name( (string) ( $issue->context['user_login'] ?? '' ) ) ) {
					++$count;
				}
			}
		}
		if ( $count > 0 ) {
			return array( self::STATE_OPEN, $count );
		}

		return array( $this->covered( array( ScanSettings::CHECK_SUSPICIOUS_ADMINS ) ) ? self::STATE_DONE : self::STATE_UNKNOWN, null );
	}

	/**
	 * XML-RPC sign-in: met in every state but `open`, as on Login Security's To do
	 * card — XML-RPC off in Site hardening, its sign-in blocked, or a second factor
	 * required. The last protects nothing while 2FA is off installation-wide, since
	 * no account can then hold a factor.
	 *
	 * @return array{0:string,1:?int}
	 */
	private function xmlrpc(): array {
		$state = XmlrpcPolicy::state();

		return self::switch_state(
			XmlrpcPolicy::STATE_OPEN !== $state
				&& ( XmlrpcPolicy::STATE_TWO_FACTOR_REQUIRED !== $state || TwoFactorPolicy::two_factor_enabled() )
		);
	}

	/**
	 * The Site hardening switches still off (Settings → Site hardening), one task for
	 * all of them.
	 *
	 * @return array{0:string,1:?int}
	 */
	private function site_hardening(): array {
		$off = count( self::hardening_off() );

		return $off > 0 ? array( self::STATE_OPEN, $off ) : array( self::STATE_DONE, null );
	}

	/**
	 * The Site hardening switches that are off and that this server can turn on: a
	 * switch a save would refuse here ({@see HardeningSettings::supported()}) is no task.
	 *
	 * @return string[]
	 */
	private static function hardening_off(): array {
		$off = array();
		foreach ( HardeningSettings::all() as $name => $on ) {
			if ( ! $on && HardeningSettings::supported( $name ) ) {
				$off[] = $name;
			}
		}

		return $off;
	}

	/**
	 * Missing or misconfigured security headers: open while the essential headers policy does
	 * not send the recommended headers — Getting started's own definition
	 * ({@see SettingsSetupService::status()}), so the two cannot disagree — and while
	 * the scan found a header missing or wrong anyway (another layer overriding it).
	 * HSTS belongs to the TLS task once a domain is linked, and is counted here until then:
	 * on an HTTPS site the task is done only once HSTS is known to be sent ({@see self::hsts_met()}).
	 *
	 * @return array{0:string,1:?int}
	 */
	private function security_headers(): array {
		$recommended = $this->recommended_headers_on();
		$with_hsts   = ! AccessGate::domain_linked();
		$count       = 0;
		if ( null !== $this->run_id ) {
			foreach ( $this->header_rows() as $issue ) {
				if ( $with_hsts || self::HSTS_HEADER !== ( $issue->context['header'] ?? '' ) ) {
					++$count;
				}
			}
		}
		if ( $count > 0 || false === $recommended ) {
			return array( self::STATE_OPEN, $count > 0 ? $count : null );
		}

		$met = null !== $recommended || ( null !== $this->run_id && $this->headers_probed() );
		if ( $met && $with_hsts && self::is_https( network_home_url() ) ) {
			$met = $this->hsts_met();
		}

		return array( $met ? self::STATE_DONE : self::STATE_UNKNOWN, null );
	}

	/**
	 * Whether the essential headers policy sends the recommended headers, as Getting started
	 * reads it; null without that service.
	 */
	private function recommended_headers_on(): ?bool {
		return null !== $this->setup ? (bool) $this->setup->status()['security_headers'] : null;
	}

	/**
	 * Whether the latest closed run read the home page's headers: the hardening probes
	 * answered and the headers option was on for the run.
	 */
	private function headers_probed(): bool {
		return $this->probes_answered() && $this->options_covered( array( ScanGeneral::OPTION_SECURITY_HEADERS ) );
	}

	/**
	 * The site is addressed over HTTPS and, once a zone is bound, the edge redirects
	 * plain HTTP to it ("Always Use HTTPS").
	 *
	 * @return array{0:string,1:?int}
	 */
	private function https(): array {
		$local = self::is_https( network_home_url() ) && self::is_https( network_site_url() );
		if ( ! $local ) {
			return array( self::STATE_OPEN, null );
		}
		if ( ! AccessGate::domain_linked() ) {
			return array( self::STATE_DONE, null );
		}

		$security = $this->zone_security();
		if ( null === $security ) {
			return array( self::STATE_UNKNOWN, null );
		}

		return self::switch_state( ! empty( $security['force_https'] ) );
	}

	/**
	 * The zone negotiates TLS 1.2 or newer and the origin sends HSTS — only once a
	 * domain is linked, since before that no edge policy exists to configure.
	 *
	 * @return array{0:string,1:?int}
	 */
	private function tls_hsts(): array {
		if ( ! AccessGate::domain_linked() ) {
			return array( self::STATE_NOT_APPLICABLE, null );
		}

		$security = $this->zone_security();
		if ( null === $security ) {
			return array( self::STATE_UNKNOWN, null );
		}

		$missing = in_array( (string) ( $security['minimum_tls_version'] ?? self::DEFAULT_TLS_VERSION ), self::ACCEPTED_TLS_VERSIONS, true ) ? 0 : 1;
		if ( null !== $this->run_id ) {
			foreach ( $this->header_rows() as $issue ) {
				if ( self::HSTS_HEADER === ( $issue->context['header'] ?? '' ) ) {
					++$missing;
					break;
				}
			}
		}
		if ( $missing > 0 ) {
			return array( self::STATE_OPEN, $missing );
		}

		return array( $this->hsts_met() ? self::STATE_DONE : self::STATE_UNKNOWN, null );
	}

	/**
	 * Whether HSTS is known to be sent: Durabl's HSTS policy sends it, or the
	 * latest closed run read the home page over HTTPS and found it there. A loopback that
	 * reached the origin over plain HTTP did not judge it.
	 */
	private function hsts_met(): bool {
		if ( StandardHeaders::sends_hsts( SecurityHeaderSettings::hsts() ) ) {
			return true;
		}

		return null !== $this->run_id && $this->hsts_judged && $this->headers_probed();
	}

	/**
	 * The OWASP mode the WAF page's switch sets — the panel's once a zone is bound, read
	 * with the short timeout of the zone read.
	 *
	 * @return array{0:string,1:?int}
	 */
	private function firewall(): array {
		$mode = $this->owasp->configured_mode( self::ZONE_READ_TIMEOUT );
		if ( null === $mode ) {
			return array( self::STATE_UNKNOWN, null );
		}

		return self::switch_state( OWASPSettingsService::OWASP_MODE_BLOCK === $mode );
	}

	/**
	 * The run's outstanding security-header findings, read once per summary.
	 *
	 * @return ScanIssue[]
	 */
	private function header_rows(): array {
		if ( null === $this->header_rows ) {
			$this->header_rows = ( $this->open_by_type[ CheckFinding::TYPE_SECURITY_HEADER ] ?? 0 ) > 0
				? $this->open_rows( array( CheckFinding::TYPE_SECURITY_HEADER ) )
				: array();
		}

		return $this->header_rows;
	}

	/**
	 * The bound zone's `security` block, cached per zone for a few minutes since the
	 * block is read on every page view; `null` when no zone is bound or the panel
	 * could not be read. The SSL/TLS writes drop the cache ({@see self::forget_zone_security()}).
	 *
	 * @return array<string,mixed>|null
	 */
	private function zone_security(): ?array {
		if ( null === $this->zone_security ) {
			$this->zone_security = false;
			$zone                = $this->remote->zone_id();
			if ( null === $zone ) {
				return null;
			}

			$cached = get_site_transient( self::ZONE_SECURITY_TRANSIENT );
			if ( is_array( $cached ) && ( $cached['zone'] ?? null ) === $zone && array_key_exists( 'security', $cached ) ) {
				$this->zone_security = is_array( $cached['security'] ) ? $cached['security'] : false;
				return false === $this->zone_security ? null : $this->zone_security;
			}

			$security = false;
			try {
				$resource = $this->domain->get_zone( $zone, self::ZONE_READ_TIMEOUT );
				// A zone that states no `security` block reads as the defaults, as on
				// the SSL/TLS page.
				$security = is_array( $resource['security'] ?? null ) ? $resource['security'] : array();
			} catch ( ApiException $e ) {
				Logger::log_warning(
					'SecurityTasks: could not read the bound zone; its TLS tasks read as unknown.',
					array(
						'status' => $e->status,
					)
				);
			}

			$this->zone_security = $security;
			set_site_transient(
				self::ZONE_SECURITY_TRANSIENT,
				array(
					'zone'     => $zone,
					'security' => false === $security ? null : $security,
				),
				false === $security ? self::ZONE_FAILURE_SECONDS : self::ZONE_CACHE_SECONDS
			);
		}

		return false === $this->zone_security ? null : $this->zone_security;
	}

	/**
	 * The finding types an open task is worded from, the filter that leaves out the
	 * findings another task counts, and the types it counts at some severities only.
	 *
	 * @return array{0:string[],1:(callable(ScanIssue): bool)|null,2:array<string,string[]>}
	 */
	private function finding_types( string $key ): array {
		if ( isset( self::SCAN_TASKS[ $key ] ) ) {
			$types = self::SCAN_TASKS[ $key ]['types'];
			// Durabl's own update is the Durabl update task's.
			$filter = in_array( CheckFinding::TYPE_PLUGIN_UPDATE, $types, true )
				? static function ( ScanIssue $issue ): bool {
					return ! self::is_durabl_update( $issue );
				}
				: null;
			return array( $types, $filter, self::SCAN_TASKS[ $key ]['graded'] ?? array() );
		}

		switch ( $key ) {
			case self::TASK_SUSPICIOUS_ADMINS:
				return array(
					array( CheckFinding::TYPE_SUSPICIOUS_USER ),
					static function ( ScanIssue $issue ): bool {
						return ! self::is_risky_name( (string) ( $issue->context['user_login'] ?? '' ) );
					},
					array(),
				);
			case self::TASK_SECURITY_HEADERS:
				$with_hsts = ! AccessGate::domain_linked();
				return array(
					array( CheckFinding::TYPE_SECURITY_HEADER ),
					static function ( ScanIssue $issue ) use ( $with_hsts ): bool {
						return $with_hsts || self::HSTS_HEADER !== ( $issue->context['header'] ?? '' );
					},
					array(),
				);
		}

		return array( array(), null, array() );
	}

	/**
	 * An open finding task's severity: the most severe of its findings, the
	 * catalogue's default where the task is not counted from findings.
	 *
	 * @param key-of<self::CATALOGUE>       $key
	 * @param value-of<ScanIssue::SEVERITIES> $default_severity
	 * @return value-of<ScanIssue::SEVERITIES>
	 */
	private function severity( string $key, string $default_severity ): string {
		if ( self::KIND_FINDING !== self::CATALOGUE[ $key ]['kind'] ) {
			return $default_severity;
		}

		list( $types, $filter, $graded ) = $this->finding_types( $key );
		if ( null !== $filter && null !== $this->run_id ) {
			// The grouped counts include findings the task leaves out, so its
			// severity is read off the findings it counts.
			$found = array();
			foreach ( $this->open_rows( $types ) as $issue ) {
				if ( $filter( $issue ) ) {
					$found[ $issue->severity ] = true;
				}
			}
			foreach ( self::SEVERITY_ORDER as $severity ) {
				if ( isset( $found[ $severity ] ) ) {
					return $severity;
				}
			}
			return $default_severity;
		}

		foreach ( self::SEVERITY_ORDER as $severity ) {
			$graded_at = array_keys(
				array_filter(
					$graded,
					static function ( array $severities ) use ( $severity ): bool {
						return in_array( $severity, $severities, true );
					}
				)
			);
			foreach ( array_merge( $types, $graded_at ) as $type ) {
				if ( ( $this->severities_by_type[ $type ][ $severity ] ?? 0 ) > 0 ) {
					return $severity;
				}
			}
		}

		return $default_severity;
	}

	/**
	 * What the block words an open task with: the areas its findings were found in,
	 * the finding's own title when it is the only one, and the facts a task names.
	 *
	 * @return array<string,mixed>|null
	 */
	private function details( string $key, int $count ): ?array {
		if ( self::TASK_SITE_HARDENING === $key ) {
			return array( 'off' => self::hardening_off() );
		}
		if ( self::TASK_DURABL_UPDATE === $key ) {
			return array(
				'current' => DURABL_PLUGIN_VERSION,
				'version' => $this->durabl_offer,
			);
		}
		if ( self::TASK_ADMIN_USERNAME === $key ) {
			$login   = false;
			$display = false;
			foreach ( $this->risky_admins as $user ) {
				$login   = $login || self::is_risky_name( (string) ( $user->user_login ?? '' ) );
				$display = $display || self::is_risky_name( (string) ( $user->display_name ?? '' ) );
			}
			return array(
				'login'        => $login,
				'display_name' => $display,
			);
		}

		list( $types, $filter, $graded ) = $this->finding_types( $key );
		if ( array() === $types || null === $this->run_id ) {
			return null;
		}

		$components = array();
		foreach ( $types as $type ) {
			foreach ( $this->components_by_severity[ $type ] ?? array() as $areas ) {
				$components += array_fill_keys( array_keys( $areas ), true );
			}
		}
		foreach ( $graded as $type => $severities ) {
			foreach ( $severities as $severity ) {
				$components += array_fill_keys( array_keys( $this->components_by_severity[ $type ][ $severity ] ?? array() ), true );
			}
		}

		// A count of advisories is not a count of findings: the title is the one finding's.
		$findings = isset( self::SCAN_TASKS[ $key ] ) ? $this->findings_count( self::SCAN_TASKS[ $key ] ) : $count;
		$details  = array(
			'components' => array_map( 'strval', array_keys( $components ) ),
			'title'      => 1 === $findings ? $this->only_title( $types, $filter, $graded ) : null,
		);
		if ( isset( $components[ ScanIssue::COMPONENT_PHP ] ) ) {
			$details['php_version'] = PHP_VERSION;
		}
		if ( self::TASK_CORE_UPDATES === $key ) {
			$details['version'] = $this->offered_core_version();
		}

		return $details;
	}

	/** The WordPress version the open core update finding offers. */
	private function offered_core_version(): ?string {
		foreach ( $this->open_rows( array( CheckFinding::TYPE_CORE_UPDATE ) ) as $issue ) {
			$version = (string) ( $issue->context['available'] ?? '' );
			if ( '' !== $version ) {
				return $version;
			}
		}

		return null;
	}

	/**
	 * The title of a task's one open finding.
	 *
	 * @param string[]                $types
	 * @param (callable(ScanIssue): bool)|null $filter
	 * @param array<string, string[]> $graded types counted at some severities only
	 */
	private function only_title( array $types, ?callable $filter, array $graded = array() ): ?string {
		foreach ( $this->open_rows( array_merge( $types, array_keys( $graded ) ) ) as $issue ) {
			if ( ! self::graded_in( $graded, $issue ) ) {
				continue;
			}
			if ( null === $filter || $filter( $issue ) ) {
				return '' !== $issue->short_message ? $issue->short_message : null;
			}
		}

		return null;
	}

	/**
	 * The one-click fix an open task offers, where the scan already has one: the
	 * findings it applies to, each with the context its dialog shows. `null` when
	 * the task has none or no finding qualifies (an "admin" display name, say, which
	 * Rename user does not change).
	 *
	 * @return SetupAction|FindingAction|UpdatesAction|null
	 */
	private function action( string $key ): ?array {
		if ( isset( self::SETUP_STEPS[ $key ] ) ) {
			// The headers step only turns the recommended headers on; open for a scan
			// finding with them on, there is nothing for it to do.
			if ( null === $this->setup || ( self::TASK_SECURITY_HEADERS === $key && false !== $this->recommended_headers_on() ) ) {
				return null;
			}
			return array(
				'type'  => self::ACTION_SETUP_STEP,
				'items' => array( array( 'step' => self::SETUP_STEPS[ $key ] ) ),
			);
		}
		if ( null === $this->run_id ) {
			return null;
		}
		if ( isset( self::UPDATE_TYPES[ $key ] ) ) {
			return $this->install_updates_action( $key );
		}

		if ( self::TASK_EXPOSED_FILES === $key ) {
			$type  = self::ACTION_BLOCK_ACCESS;
			$items = $this->action_items(
				CheckFinding::TYPE_PUBLIC_FILE,
				static function ( array $context ): bool {
					return ! empty( $context['can_block'] );
				},
				array( 'url' )
			);
		} elseif ( self::TASK_ADMIN_USERNAME === $key ) {
			$type  = self::ACTION_RENAME_USER;
			$items = $this->action_items(
				CheckFinding::TYPE_SUSPICIOUS_USER,
				static function ( array $context ): bool {
					return ! empty( $context['can_rename'] ) && self::is_risky_name( (string) ( $context['user_login'] ?? '' ) );
				},
				array( 'user_login', 'user_id' )
			);
		} else {
			return null;
		}

		return array() === $items
			? null
			: array(
				'type'  => $type,
				'items' => $items,
			);
	}

	/**
	 * The install action of an update task, from the latest closed run's open findings.
	 * Durabl does not update itself from its own request ({@see ScanUpdateService}), so
	 * its own update is never offered: the Durabl update task leads to the Plugins screen.
	 *
	 * @param key-of<self::UPDATE_TYPES> $key
	 * @return UpdatesAction|null
	 */
	private function install_updates_action( string $key ): ?array {
		$type  = self::UPDATE_TYPES[ $key ];
		$rows  = $this->open_rows( self::SCAN_TASKS[ $key ]['types'] );
		$items = array();
		foreach ( $rows as $issue ) {
			$item = (string) ( $issue->context['c_key'] ?? '' );
			if ( '' !== $item && ! self::is_durabl_update( $issue ) ) {
				$items[ $item ] = true;
			}
		}
		// Core installs as one offer and names no item.
		if ( 'core' === $type ? array() === $rows : array() === $items ) {
			return null;
		}

		return array(
			'type'  => self::ACTION_INSTALL_UPDATES,
			'items' => array(
				array(
					'updates' => array(
						array(
							'type'  => $type,
							'items' => 'core' === $type ? array() : array_map( 'strval', array_keys( $items ) ),
						),
					),
				),
			),
		);
	}

	/**
	 * Open findings of one type the action applies to, with only the context fields
	 * its dialog reads.
	 *
	 * @param callable(array<string,mixed>): bool $applies
	 * @param string[] $fields
	 * @return array<int,array{id:int,context:array<string,mixed>}>
	 */
	private function action_items( string $type, callable $applies, array $fields ): array {
		if ( ( $this->open_by_type[ $type ] ?? 0 ) <= 0 ) {
			return array();
		}

		$items = array();
		foreach ( $this->open_rows( array( $type ) ) as $issue ) {
			$context = is_array( $issue->context ) ? $issue->context : array();
			if ( ! $applies( $context ) ) {
				continue;
			}
			$items[] = array(
				'id'      => (int) $issue->id,
				'context' => array_intersect_key( $context, array_flip( $fields ) ),
			);
			if ( count( $items ) >= self::ACTION_ITEMS ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * Drop the cached zone `security` block after a write that changed it.
	 */
	public static function forget_zone_security(): void {
		delete_site_transient( self::ZONE_SECURITY_TRANSIENT );
	}

	/**
	 * Where a task is fixed, as the block links it: a Durabl page as the catalogue names
	 * it, or a WordPress screen as its absolute URL. A WordPress screen is named only
	 * while the task is open: there is nothing to do there otherwise.
	 *
	 * @param array<string,mixed> $fix a {@see self::CATALOGUE} entry's `fix`
	 * @return array<string,mixed>|null
	 */
	private static function fix( array $fix, string $state ): ?array {
		if ( ! isset( $fix['admin_path'] ) ) {
			return $fix;
		}

		return self::STATE_OPEN === $state ? array( 'url' => Scope::admin_url( Scope::NETWORK, (string) $fix['admin_path'] ) ) : null;
	}

	/** Whether a finding is the plugin update of Durabl itself. */
	private static function is_durabl_update( ScanIssue $issue ): bool {
		return CheckFinding::TYPE_PLUGIN_UPDATE === (string) $issue->type
			&& DURABL_PLUGIN_BASENAME === (string) ( $issue->context['c_key'] ?? '' );
	}

	/**
	 * A task that is one setting: done while it is met.
	 *
	 * @return array{0:string,1:?int}
	 */
	private static function switch_state( bool $met ): array {
		return array( $met ? self::STATE_DONE : self::STATE_OPEN, null );
	}

	private static function is_https( string $url ): bool {
		return 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
	}

	/**
	 * Whether a finding is one its task counts: any finding of a type that is not graded,
	 * a graded one only at a severity listed for it.
	 *
	 * @param array<string, string[]>          $graded
	 * @param ScanIssue|ScanIncrementalFinding $finding
	 */
	private static function graded_in( array $graded, $finding ): bool {
		$type = (string) $finding->type;

		return ! isset( $graded[ $type ] ) || in_array( (string) $finding->severity, $graded[ $type ], true );
	}

	private static function is_risky_name( string $name ): bool {
		return self::RISKY_ADMIN_NAME === strtolower( trim( $name ) );
	}
}
