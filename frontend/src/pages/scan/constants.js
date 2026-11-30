import { __ } from 'lib/i18n';
import { SCAN_PRESETS } from 'lib/scanScore';

export { SCAN_PRESETS };

/**
 * Scan stages — one entry per check class, in execution order.
 * Used by ScanTypeCard's step list. Matches ScanSettings::all_checks() order exactly.
 */
export const SCAN_STAGES = [
	{
		id: 'spamvertising',
		label: __( 'Spamvertising Check' ),
		checkIds: [ 'spamvertising' ],
	},
	{
		id: 'spam_check',
		label: __( 'Spam Check' ),
		checkIds: [ 'spam_check' ],
	},
	{
		id: 'server_state',
		label: __( 'Server configuration' ),
		description: __( 'Inspects PHP and web server settings' ),
		checkIds: [
			'server_state',
			'disk_space',
			'waf_status',
			'site_hardening',
		],
	},
	{
		id: 'file_hash',
		label: __( 'File changes' ),
		description: __( 'Checks core files for changes' ),
		// file_index (the whole-install walk + md5) runs inside this stage window
		// but is hidden; include it so the stage duration covers the real work,
		// not just the fast checksum compare.
		checkIds: [
			'file_index',
			'core_file_hash',
			'plugin_file_hash',
			'theme_file_hash',
		],
	},
	{
		id: 'file_content_malware',
		label: __( 'Malware Scan' ),
		checkIds: [ 'file_content_malware', 'remote_malware_analysis' ],
	},
	{
		id: 'database_content',
		label: __( 'Malicious code' ),
		description: __( 'Scans files for malicious code' ),
		// domain_blocklist_confirm is auto-included and runs silently after the
		// content checks; fold its time into this stage rather than dropping it.
		checkIds: [ 'database_content', 'domain_blocklist_confirm' ],
	},
	{
		id: 'public_config',
		label: __( 'Exposed files' ),
		description: __( 'Detects publicly exposed files' ),
		checkIds: [ 'public_config', 'suspected_files' ],
	},
	{
		id: 'weak_passwords',
		label: __( 'Password strength' ),
		description: __( 'Identifies weak passwords' ),
		checkIds: [ 'weak_passwords' ],
	},
	{
		id: 'outdated_versions',
		label: __( 'Known vulnerabilities' ),
		description: __( 'Detects known CVEs in installed software' ),
		checkIds: [ 'outdated_versions', 'known_vulnerabilities' ],
	},
	{
		id: 'suspicious_admins',
		label: __( 'Accounts and settings' ),
		description: __( 'Audits user accounts and WordPress settings' ),
		checkIds: [ 'suspicious_admins', 'suspicious_options' ],
	},
];

/**
 * The subset (and exact order) of SCAN_STAGES shown in the new ScanTypeCard
 * step list (Figma 115:6155) — Spamvertising Check, Spam Check, and Malware
 * Scan are intentionally omitted there.
 */
export const SCAN_TYPE_CARD_STAGE_IDS = [
	'server_state',
	'file_hash',
	'database_content',
	'public_config',
	'weak_passwords',
	'outdated_versions',
	'suspicious_admins',
];

/**
 * Live scan progress status — matches ScanStatus PHP class (stored in wp_options).
 * Returned by GET /scanner/status.
 */
export const SCAN_STATUS = {
	IDLE: 'idle',
	RUNNING: 'running',
	COMPLETED: 'completed',
	FAILED: 'failed',
	STOPPED: 'stopped',
	TIMED_OUT: 'timed_out',
};

/**
 * Scan run status — matches ScanRun PHP model (stored in DB).
 * Returned by GET /scanner/runs.
 */
export const RUN_STATUS = {
	PENDING: 'pending',
	RUNNING: 'running',
	COMPLETE: 'complete',
	FAILED: 'failed',
	TIMED_OUT: 'timed_out',
	STOPPED: 'stopped',
};

/**
 * Single source of truth for how each severity is presented across the Scan
 * page — ordering (`rank`), the user-facing `label` (backend `high` surfaces
 * as "Warning" everywhere per design), the Badge tone class, and the icon/pill
 * colours. Everything else (badge, severity filter, stage-icon tint, worst-of
 * ranking, tooltip label) derives from this map.
 */
export const SEVERITY_META = {
	critical: {
		rank: 3,
		label: __( 'Critical' ),
		tone: 'srSevCritical',
	},
	high: {
		rank: 2,
		label: __( 'High' ),
		tone: 'srSevHigh',
	},
	medium: {
		rank: 1,
		label: __( 'Medium' ),
		tone: 'srSevMedium',
	},
	low: {
		rank: 0,
		label: __( 'Low' ),
		tone: 'srSevLow',
	},
};
export const SEVERITY_ORDER = [ 'critical', 'high', 'medium', 'low' ];

/**
 * Issue status — matches ScanIssue PHP model.
 */
export const ISSUE_STATUS = {
	NEW: 'new',
	IGNORED: 'ignored',
	IGNORED_UNTIL: 'ignored_until',
	FIXED: 'fixed',
};

/**
 * Issue type — flat category label stored on each scan issue.
 * Matches CheckFinding::TYPE_* PHP constants exactly.
 */
export const ISSUE_TYPE = {
	CORE_FILE: 'core_file',
	PLUGIN_FILE: 'plugin_file',
	THEME_FILE: 'theme_file',
	MALWARE: 'malware',
	SUSPICIOUS_CONTENT: 'suspicious_content',
	BAD_POST_TITLE: 'bad_post_title',
	PUBLIC_FILE: 'public_file',
	WEAK_PASSWORD: 'weak_password',
	SUSPICIOUS_USER: 'suspicious_user',
	CONFIG_ISSUE: 'config_issue',
	CORE_UPDATE: 'core_update',
	PLUGIN_UPDATE: 'plugin_update',
	THEME_UPDATE: 'theme_update',
	INACTIVE_PLUGIN: 'inactive_plugin',
	INACTIVE_THEME: 'inactive_theme',
	PHP_OUTDATED: 'php_outdated',
	VULNERABILITY: 'vulnerability',
	SUSPECTED_FILE: 'suspected_file',
	DISK_SPACE: 'disk_space',
	WAF_STATUS: 'waf_status',
	SKIPPED_PATHS: 'skipped_paths',
	BLOCKLISTED_URL: 'blocklisted_url',
	BLOCKLISTED_FILE_URL: 'blocklisted_file_url',
	DIRECTORY_LISTING: 'directory_listing',
	VERSION_DISCLOSURE: 'version_disclosure',
	SECURITY_HEADER: 'security_header',
	REMOTE_ANALYSIS_PREVIEW: 'remote_analysis_preview',
	UNSCANNED_FILE: 'unscanned_file',
};

/**
 * Issue types whose identity is bound to a file on disk. Used by the
 * ignore UI to offer "Snooze" (hidden until the file changes) and by any
 * client-side logic that needs to know whether `context.real_file` is
 * the authoritative natural key. Mirrors CheckFinding::FILE_BASED_TYPES.
 */
export const FILE_BASED_ISSUE_TYPES = new Set( [
	ISSUE_TYPE.CORE_FILE,
	ISSUE_TYPE.PLUGIN_FILE,
	ISSUE_TYPE.THEME_FILE,
	ISSUE_TYPE.MALWARE,
	ISSUE_TYPE.BLOCKLISTED_FILE_URL,
	ISSUE_TYPE.SUSPECTED_FILE,
] );

/**
 * `source` of a Scan Results row the background monitoring found (mirrors
 * ScanIncrementalFinding::RESULT_SOURCE), also the prefix of its id. Such a row has
 * no `scan_issues` id: it is ignored through its own route, and the file actions —
 * view, repair, delete — cannot address it.
 */
export const MONITORING_SOURCE = 'monitoring';

export const isMonitoringFinding = ( issue ) =>
	issue?.source === MONITORING_SOURCE;

export const isMonitoringId = ( id ) =>
	String( id ).startsWith( `${ MONITORING_SOURCE }-` );

// The most findings one `POST /scanner/results/ignore` carries; the server refuses
// more with a 413 (`ScanFindingsIgnoreService::MAX_IDS`). A larger set is sent in
// requests of this size, one after another.
export const IGNORE_RESULTS_MAX_IDS = 200;

/**
 * The id the file actions (view, diff, backup, repair, delete) address a row by. A scan
 * issue keeps its id; a background finding (`monitoring-12`) is addressed by the negative
 * of its own id (-12), which can never be a `scan_issues` id — see
 * ScanIncrementalFinding::file_action_id().
 * @param issue
 */
export const fileActionId = ( issue ) =>
	isMonitoringFinding( issue )
		? -Number( String( issue.id ).slice( MONITORING_SOURCE.length + 1 ) )
		: issue.id;

export const isFileBasedIssueType = ( type ) =>
	FILE_BASED_ISSUE_TYPES.has( type );
