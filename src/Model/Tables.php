<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * The one place a plugin table name is built, and the canonical inventory of which
 * tables carry a `blog_id`.
 *
 * **Why `base_prefix`.** The plugin keeps **one schema per network**: on multisite
 * `$wpdb->prefix` is the *blog's* prefix (`wp_3_`), so resolving names through it
 * gave every blog its own copy of every table — the table count times the number
 * of blogs, with the shared filesystem indexed once per blog and one rate-limit
 * budget per blog per subject. `$wpdb->base_prefix` is the network's, and on
 * single-site the two are the same string, so nothing about a single-site install
 * changes.
 *
 * **Why the scope map lives here.** Once the tables are shared, "which blog does this
 * row belong to" becomes a property of the table, and three consumers need the same
 * answer: `Repository\Query\BlogScope` (predicates and INSERT columns), the guard
 * tests that fail a read path bypassing it, and teardown (uninstall, blog deletion).
 * A second copy of this list is how one of them silently stops agreeing.
 *
 * Lives in the Model layer rather than next to the repositories on purpose:
 * {@see Model::table()} resolves through it, and the Model layer is the one nothing
 * else may depend on backwards.
 *
 * Suffixes are stored **without** the plugin prefix, matching
 * {@see Model::table_suffix()} — {@see self::name()} adds `DURABL_PREFIX`.
 */
final class Tables {

	// ── Network-wide: one row set describes the installation, the shared filesystem or
	// the network's firewall ──

	public const OWASP_RULE_GROUPS      = 'owasp_rule_groups';
	public const OWASP_RULES            = 'owasp_rules';
	public const BLACKLIST_CACHE        = 'blacklist_cache';
	public const MALWARE_ANALYSIS_CACHE = 'malware_analysis_cache';
	public const SCAN_RUNS              = 'scan_runs';
	public const SCAN_HISTORY           = 'scan_history';
	public const SCAN_FILE_ENTRIES      = 'scan_file_entries';
	public const SCAN_LOGS              = 'scan_logs';
	public const SCAN_ISSUES            = 'scan_issues';
	public const RATE_LIMIT_HITS        = 'rate_limit_hits';
	public const CUSTOM_RULES           = 'custom_rules';
	public const CUSTOM_RULES_LOGS      = 'custom_rules_logs';
	public const ACCESS_RULES           = 'access_rules';
	public const RATE_LIMITS            = 'rate_limits';
	public const LOGIN_ATTEMPTS         = 'login_attempts';
	public const RECAPTCHA_SCORES       = 'recaptcha_scores';
	public const ACTION_LOGS            = 'action_logs';
	public const ACTION_LOG_EVENTS      = 'action_log_events';
	public const PENDING_MESSAGES       = 'pending_messages';
	public const IGNORE_RULES           = 'live_traffic_ignore_rules';
	public const IGNORE_RULE_HITS       = 'live_traffic_ignore_hits';
	public const CSP_SOURCES            = 'csp_sources';
	public const CSP_SOURCE_PAGES       = 'csp_source_pages';

	// The incremental scan pipeline (Migration0013).
	public const SCAN_FILE_STATE           = 'scan_file_state';
	public const SCAN_PATH_QUEUE           = 'scan_path_queue';
	public const SCAN_INCREMENTAL_FINDINGS = 'scan_incremental_findings';

	// ── Network-wide for a different reason: the owner is an account, not a site ──

	public const PASSKEYS = 'passkeys';

	// ── Per blog ──

	public const CRAWL_EVENTS             = 'crawl_events';
	public const ROBOTS_EVENTS            = 'robots_events';
	public const ROBOTS_SNAPSHOTS         = 'robots_snapshots';
	public const REQUEST_LOGS             = 'request_logs';
	public const METRIC_LOGS              = 'metric_logs';
	public const TRAFFIC_TOTALS           = 'traffic_totals';
	public const TRAFFIC_DIMENSIONS       = 'traffic_dimensions';
	public const TRAFFIC_VISITORS         = 'traffic_visitors';
	public const TRAFFIC_CRAWLERS         = 'traffic_crawlers';
	public const TRAFFIC_REFERRALS        = 'traffic_referrals';
	public const TRAFFIC_VISITOR_SKETCHES = 'traffic_visitor_sketches';
	public const TRAFFIC_PAGE_LOAD_DAYS   = 'traffic_page_load_days';

	// ── Per blog, plus network-owned rows under `blog_id = 0` ──

	public const CDN_FILES = 'cdn_files';

	// Superseded CDN objects waiting out their grace period (Migration0034).
	public const CDN_RETIRED_OBJECTS = 'cdn_retired_objects';

	// Server-side deletions of CDN objects the scanner quarantined, until confirmed (Migration0039).
	public const CDN_PURGE_TASKS = 'cdn_purge_tasks';

	// Restorable copies of the files the scanner deleted, kept for their retention period (Migration0043).
	public const SCAN_FILE_BACKUPS = 'scan_file_backups';

	/** No `blog_id` column at all. */
	public const SCOPE_NETWORK = 'network';

	/** Every row belongs to exactly one blog; reads filter `blog_id = <current>`. */
	public const SCOPE_BLOG = 'blog';

	/**
	 * Rows belong to a blog *or* to the network (`blog_id = 0`); reads filter
	 * `blog_id IN (0, <current>)`. For a table a blog reads and where one shared
	 * resource contributes rows no blog owns — a core/plugin/theme asset in
	 * `cdn_files`, its only user. It is not a place to record *where a row came
	 * from*: that is context, and a column meaning "who may read this" has to have a
	 * reader that honours it, or the inventory stops being true.
	 */
	public const SCOPE_BLOG_AND_NETWORK = 'blog+network';

	/**
	 * Table suffix => scope. The complete inventory: every plugin table appears
	 * exactly once, so a new table must be added here or {@see self::name()} refuses
	 * to resolve it.
	 */
	private const SCOPES = array(
		// Rule metadata and panel verdict caches describe the installation.
		self::OWASP_RULE_GROUPS         => self::SCOPE_NETWORK,
		self::OWASP_RULES               => self::SCOPE_NETWORK,
		self::BLACKLIST_CACHE           => self::SCOPE_NETWORK,
		self::MALWARE_ANALYSIS_CACHE    => self::SCOPE_NETWORK,
		// One filesystem per network, therefore one file index, one run, one log — and
		// one findings set: the scan is network-scoped down to its reads (its page and
		// every route demand `manage_network_options`), so no blog is ever shown a
		// subset of it. A finding that *came* from one blog's own data names the site
		// in its `context`, which is display detail, not an access boundary.
		self::SCAN_RUNS                 => self::SCOPE_NETWORK,
		// What each complete run scanned, kept after retention removes the run itself.
		self::SCAN_HISTORY              => self::SCOPE_NETWORK,
		self::SCAN_FILE_ENTRIES         => self::SCOPE_NETWORK,
		self::SCAN_LOGS                 => self::SCOPE_NETWORK,
		self::SCAN_ISSUES               => self::SCOPE_NETWORK,
		// The incremental pipeline watches the same filesystem: one delta baseline, one
		// path queue and one incremental findings set per installation.
		self::SCAN_FILE_STATE           => self::SCOPE_NETWORK,
		self::SCAN_PATH_QUEUE           => self::SCOPE_NETWORK,
		self::SCAN_INCREMENTAL_FINDINGS => self::SCOPE_NETWORK,
		// One firewall for the whole network: the rules are the network admin's, so every
		// blog is protected by the same set and the hit counters need no owner either.
		// `blog_id` was dropped from the four rule tables by Migration0010.
		self::RATE_LIMIT_HITS           => self::SCOPE_NETWORK,
		self::CUSTOM_RULES              => self::SCOPE_NETWORK,
		self::CUSTOM_RULES_LOGS         => self::SCOPE_NETWORK,
		self::ACCESS_RULES              => self::SCOPE_NETWORK,
		self::RATE_LIMITS               => self::SCOPE_NETWORK,
		self::LOGIN_ATTEMPTS            => self::SCOPE_NETWORK,
		// The network's login policy, counted: one set of score counters per network,
		// bounded by its `network_id` column like the login history beside it.
		self::RECAPTCHA_SCORES          => self::SCOPE_NETWORK,
		// The audit log: one row per request that changed something, bounded by `network_id` like the login history.
		self::ACTION_LOGS               => self::SCOPE_NETWORK,
		// Reached only through its `action_logs` record.
		self::ACTION_LOG_EVENTS         => self::SCOPE_NETWORK,
		// Emails waiting for the background sender, bounded by `network_id`: their links
		// point at one network.
		self::PENDING_MESSAGES          => self::SCOPE_NETWORK,
		// What Live Traffic leaves out of the shared request log: one set for the network,
		// like the WAF rules, and its hourly hit counters.
		self::IGNORE_RULES              => self::SCOPE_NETWORK,
		self::IGNORE_RULE_HITS          => self::SCOPE_NETWORK,
		// What CSP learning mode collected and the pages that reported it: one policy for
		// the network, bounded by `network_id` like the audit log.
		self::CSP_SOURCES               => self::SCOPE_NETWORK,
		self::CSP_SOURCE_PAGES          => self::SCOPE_NETWORK,
		// A passkey proves an *account*, and `wp_users` is installation-wide: the same
		// credentials open every blog, so the row cannot belong to one. Narrowed by
		// `user_id` instead — the only table here whose owner is not a site.
		self::PASSKEYS                  => self::SCOPE_NETWORK,

		// What a blog does with its own traffic.
		self::CRAWL_EVENTS              => self::SCOPE_BLOG,
		self::ROBOTS_SNAPSHOTS          => self::SCOPE_BLOG,
		self::ROBOTS_EVENTS             => self::SCOPE_BLOG,
		self::REQUEST_LOGS              => self::SCOPE_BLOG,
		self::METRIC_LOGS               => self::SCOPE_BLOG,
		self::TRAFFIC_TOTALS            => self::SCOPE_BLOG,
		self::TRAFFIC_DIMENSIONS        => self::SCOPE_BLOG,
		self::TRAFFIC_VISITORS          => self::SCOPE_BLOG,
		self::TRAFFIC_CRAWLERS          => self::SCOPE_BLOG,
		self::TRAFFIC_REFERRALS         => self::SCOPE_BLOG,
		self::TRAFFIC_VISITOR_SKETCHES  => self::SCOPE_BLOG,
		self::TRAFFIC_PAGE_LOAD_DAYS    => self::SCOPE_BLOG,

		// `cdn_files` carried an owner until Migration0009 dropped the column: the CDN is
		// one storage filled by one scan and managed from one screen in the network admin,
		// so a row belongs to the installation and to no blog.
		self::CDN_FILES                 => self::SCOPE_NETWORK,
		// The objects the push keeps on that one storage for a grace period.
		self::CDN_RETIRED_OBJECTS       => self::SCOPE_NETWORK,
		// The objects the scanner had removed from that same storage.
		self::CDN_PURGE_TASKS           => self::SCOPE_NETWORK,
		// The copies of the files that one filesystem lost through the scanner.
		self::SCAN_FILE_BACKUPS         => self::SCOPE_NETWORK,
	);

	/**
	 * The tables that hold logs and caches rather than site data: rows the plugin can
	 * rebuild or can afford to lose. Tools → Database marks them (TM-3009), so a backup
	 * may keep their structure without their data.
	 */
	private const LOGS_AND_CACHES = array(
		self::BLACKLIST_CACHE,
		self::MALWARE_ANALYSIS_CACHE,
		self::SCAN_LOGS,
		self::SCAN_HISTORY,
		self::RATE_LIMIT_HITS,
		self::CUSTOM_RULES_LOGS,
		self::IGNORE_RULE_HITS,
		self::CSP_SOURCES,
		self::CSP_SOURCE_PAGES,
		self::CRAWL_EVENTS,
		self::ROBOTS_EVENTS,
		self::REQUEST_LOGS,
		self::METRIC_LOGS,
	);

	/**
	 * Fully-qualified, network-scoped table name for a suffix.
	 *
	 * An unknown suffix raises rather than returning a plausible name: the scope map
	 * is what the guard tests and teardown enumerate, so a table missing from it would
	 * be a table nothing scopes and nothing cleans up.
	 */
	public static function name( string $suffix ): string {
		global $wpdb;

		if ( ! isset( self::SCOPES[ $suffix ] ) ) {
			throw new \InvalidArgumentException(
				esc_html( "Durabl: unknown table suffix '{$suffix}' — add it to Tables::SCOPES." )
			);
		}

		return $wpdb->base_prefix . DURABL_PREFIX . $suffix;
	}

	/**
	 * Every table suffix, in declaration order.
	 *
	 * @return string[]
	 */
	public static function all(): array {
		return array_keys( self::SCOPES );
	}

	/**
	 * The suffixes of the log and cache tables, {@see self::LOGS_AND_CACHES}.
	 *
	 * @return string[]
	 */
	public static function logs_and_caches(): array {
		return self::LOGS_AND_CACHES;
	}

	public static function scope( string $suffix ): string {
		return self::SCOPES[ $suffix ] ?? self::SCOPE_NETWORK;
	}

	/** Whether the table has a physical `blog_id` column. */
	public static function has_blog_column( string $suffix ): bool {
		return self::SCOPE_NETWORK !== self::scope( $suffix );
	}

	/**
	 * Suffixes carrying a `blog_id`, i.e. everything a read has to scope and a blog's
	 * deletion has to sweep.
	 *
	 * @return string[]
	 */
	public static function blog_scoped(): array {
		return array_values( array_filter( self::all(), array( self::class, 'has_blog_column' ) ) );
	}

	/** Whether the table also holds network-owned rows under `blog_id = 0`. */
	public static function holds_network_rows( string $suffix ): bool {
		return self::SCOPE_BLOG_AND_NETWORK === self::scope( $suffix );
	}
}
