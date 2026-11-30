/**
 * The Security Tasks block's decisions, pure so they are tested without a render:
 * which badge each task carries, the order they are listed in, the progress and
 * tile figures, and where a row's chevron leads.
 *
 * Every state comes from `GET /security-tasks` (`SecurityTasksService`). The list
 * shows open findings first by severity, then the settings still to do and what
 * has not been checked yet (both To do), then what is done. `not_applicable` and
 * `dismissed` tasks are left out of the list and of the progress.
 */

export const TaskStates = {
	OPEN: 'open',
	DONE: 'done',
	UNKNOWN: 'unknown',
	NOT_APPLICABLE: 'not_applicable',
	DISMISSED: 'dismissed',
};

// Task states that are not listed.
const UNLISTED = [ TaskStates.NOT_APPLICABLE, TaskStates.DISMISSED ];

export const TaskKinds = {
	FINDING: 'finding',
	SETTING: 'setting',
};

// The header tiles, as `SecurityTasksService::GROUP_*`.
export const TaskGroups = {
	VULNERABILITIES: 'vulnerabilities',
	UPDATES: 'updates',
	TASKS: 'tasks',
};

export const TaskKeys = {
	VULNERABILITIES: 'vulnerabilities',
	CORE_UPDATES: 'core_updates',
	DURABL_UPDATE: 'durabl_update',
	PLUGIN_UPDATES: 'plugin_updates',
	THEME_UPDATES: 'theme_updates',
	PHP_VERSION: 'php_version',
	MODIFIED_FILES: 'modified_files',
	MALWARE: 'malware',
	DATABASE_CONTENT: 'database_content',
	ADMIN_USERNAME: 'admin_username',
	SUSPICIOUS_ADMINS: 'suspicious_admins',
	WEAK_PASSWORDS: 'weak_passwords',
	EXPOSED_FILES: 'exposed_files',
	TWO_FACTOR: 'two_factor_admins',
	BRUTE_FORCE: 'brute_force',
	XMLRPC: 'xmlrpc',
	SITE_HARDENING: 'site_hardening',
	SECURITY_HEADERS: 'security_headers',
	HTTPS: 'https',
	TLS_HSTS: 'tls_hsts',
	FIREWALL: 'firewall',
	BLOCKLISTS: 'blocklists',
	SCHEDULED_SCAN: 'scheduled_scan',
	SCAN_REPORTS: 'scan_reports',
};

// The badge a row shows: a finding's severity, or the task's standing.
export const Badges = {
	CRITICAL: 'critical',
	HIGH: 'high',
	MEDIUM: 'medium',
	LOW: 'low',
	TODO: 'todo',
	DONE: 'done',
};

// Where each badge sits in the list, first to last.
const BADGE_ORDER = [
	Badges.CRITICAL,
	Badges.HIGH,
	Badges.MEDIUM,
	Badges.LOW,
	Badges.TODO,
	Badges.DONE,
];

const SCAN_PAGE = 'durabl-scan';

const SEVERITY_BADGE = {
	critical: Badges.CRITICAL,
	high: Badges.HIGH,
	medium: Badges.MEDIUM,
	low: Badges.LOW,
};

/**
 * @param {Object} task a task from `GET /security-tasks`
 * @return {string} one of `Badges`
 */
export const badgeOf = ( task ) => {
	if ( TaskStates.DONE === task.state ) {
		return Badges.DONE;
	}
	if ( TaskStates.OPEN === task.state ) {
		if ( TaskKinds.SETTING === task.kind ) {
			return Badges.TODO;
		}
		return SEVERITY_BADGE[ task.severity ] ?? Badges.LOW;
	}
	// Not checked yet.
	return Badges.TODO;
};

const isToDo = ( task ) => TaskStates.DONE !== task.state;

/**
 * A header tile's figure over the listed tasks of its group. Tasks counts the
 * tasks still to do; Vulnerabilities and Updates count the items behind the open
 * ones, zero once every task is done, unknown while one is not checked yet.
 *
 * @param {Array}  rows  the listed tasks
 * @param {string} group one of `TaskGroups`
 * @return {number|undefined} the figure
 */
const groupFigure = ( rows, group ) => {
	const tasks = rows.filter( ( task ) => group === task.group );
	if ( 0 === tasks.length ) {
		return undefined;
	}
	if ( TaskGroups.TASKS === group ) {
		return tasks.filter( isToDo ).length;
	}
	const open = tasks.filter( ( task ) => TaskStates.OPEN === task.state );
	if ( open.length > 0 ) {
		return open.reduce( ( sum, task ) => sum + ( task.count ?? 1 ), 0 );
	}
	return tasks.some( isToDo ) ? undefined : 0;
};

/**
 * @param {Object} [data] `GET /security-tasks`
 * @return {{rows: Array, done: number, counted: number, percent: ?number, openCount: number, figures: Object<string, ?number>, scanActive: boolean}|null}
 *   the block, or `null` before the answer arrives; `rows` are every listed task
 *   with its `badge`, in the design's order; `done` of `counted` are the server's
 *   figures behind `percent`; `openCount` the listed tasks not done; `figures`
 *   each header tile's figure by `TaskGroups` value; `scanActive` the server saw
 *   a scan running
 */
export const securityTasks = ( data ) => {
	if ( ! data || ! Array.isArray( data.tasks ) ) {
		return null;
	}

	const rows = data.tasks
		.filter( ( task ) => ! UNLISTED.includes( task.state ) )
		.map( ( task, index ) => ( {
			...task,
			index,
			badge: badgeOf( task ),
		} ) )
		.sort(
			( a, b ) =>
				BADGE_ORDER.indexOf( a.badge ) -
					BADGE_ORDER.indexOf( b.badge ) || a.index - b.index
		);

	return {
		rows,
		done: data.done ?? 0,
		counted: data.total ?? 0,
		percent: data.percent ?? null,
		openCount: rows.filter( isToDo ).length,
		figures: Object.fromEntries(
			Object.values( TaskGroups ).map( ( group ) => [
				group,
				groupFigure( rows, group ),
			] )
		),
		scanActive: true === data.scan_active,
	};
};

/**
 * The URL a task's fix opens: a WordPress screen's URL as the server built it, or
 * a plugin page built from the page's own admin menu link, so a page this screen
 * does not register yields `null` rather than a dead link.
 *
 * @param {?Object}  fix     the task's `fix`: `{ page, args?, hash? }` or `{ url }`
 * @param {Function} pageUrl `( slug, args ) => string|null`
 * @return {string|null} the URL
 */
export const fixUrl = ( fix, pageUrl ) => {
	if ( fix?.url ) {
		return fix.url;
	}
	if ( ! fix?.page ) {
		return null;
	}
	const url = pageUrl( fix.page, fix.args ?? {} );
	if ( ! url ) {
		return null;
	}
	return fix.hash ? `${ url }#${ fix.hash }` : url;
};

// Where a row's chevron leads.
export const ChevronTypes = {
	DIALOG: 'dialog',
	RESULTS: 'results',
	LINK: 'link',
};

/**
 * A finding task's one-click fix and Dismiss wait for a running scan: the scan
 * rewrites the findings both act on.
 *
 * @param {Object}  task     a task from `GET /security-tasks`
 * @param {boolean} scanning a scan is running
 * @return {boolean} the task's writes are held back
 */
export const heldByScan = ( task, scanning ) =>
	scanning && TaskKinds.FINDING === task.kind;

/**
 * Where an open row's chevron leads: the task's one-click dialog on its first
 * item, the scan results in place, or the page its fix lives on.
 *
 * @param {Object}   task                   a task from `GET /security-tasks`
 * @param {Object}   options
 * @param {Object}   options.actionDialogs  dialog component by `action.type`
 * @param {boolean}  options.canOpenResults the scan results are on this page
 * @param {Function} options.pageUrl        `( slug, args ) => string|null`
 * @param {boolean}  options.scanning       a scan is running
 * @return {?{type: string, item?: Object, href?: string, disabled?: boolean}} the
 *   target, or `null` for a done task or one with nowhere to go
 */
export const chevronOf = (
	task,
	{ actionDialogs = {}, canOpenResults = false, pageUrl, scanning = false }
) => {
	if ( TaskStates.DONE === task.state ) {
		return null;
	}
	const item = task.action?.items?.[ 0 ];
	if ( item && actionDialogs[ task.action.type ] ) {
		return {
			type: ChevronTypes.DIALOG,
			item,
			disabled: heldByScan( task, scanning ),
		};
	}
	const inScanResults =
		SCAN_PAGE === task.fix?.page && ! task.fix?.args && ! task.fix?.hash;
	if ( inScanResults && canOpenResults ) {
		return { type: ChevronTypes.RESULTS };
	}
	const href = fixUrl( task.fix, pageUrl );
	return href ? { type: ChevronTypes.LINK, href } : null;
};

// What a finished Dismiss has to tell the user.
export const DismissWarnings = {
	PARTIAL: 'partial',
	SKIPPED: 'skipped',
};

/**
 * The warning a Dismiss ends with: findings left after the round limit, or
 * findings that stay listed because their files could not be fingerprinted.
 *
 * @param {?Object} answer the last answer of `dismissSecurityTask()`
 * @return {?string} one of `DismissWarnings`, or `null` for none
 */
export const dismissWarning = ( answer ) => {
	if ( true === answer?.dismiss?.partial ) {
		return DismissWarnings.PARTIAL;
	}
	return ( answer?.dismiss?.skipped ?? 0 ) > 0
		? DismissWarnings.SKIPPED
		: null;
};
