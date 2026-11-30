import { __, _n, sprintf } from 'lib/i18n';
import { TaskKeys, TaskStates } from './securityTasksModel';

/**
 * The task's count, or the sentence for an open task the server does not count.
 *
 * @param {?number}  n       the count
 * @param {Function} counted `( n ) => string`
 * @param {string}   none    the line without a count
 * @return {string} the line
 */
const countedOr = ( n, counted, none ) =>
	Number.isInteger( n ) ? counted( n ) : none;

// The one area a task's findings were all found in, or `null`.
const onlyArea = ( details ) => {
	const components = details?.components ?? [];
	return 1 === components.length ? components[ 0 ] : null;
};

/**
 * An open task's line: its one finding's own title when it has one, otherwise
 * the counted sentence, naming the area when every finding is in one. A builder
 * receives `null` for a task the server does not count.
 *
 * Every sentence is translated whole and picked from a table, never assembled
 * from fragments or chosen by a ternary between `__()` calls.
 */
const OPEN = {
	// `n` is the number of known advisories over every affected component, while
	// the area comes from `details.components`, never from the count.
	[ TaskKeys.VULNERABILITIES ]: ( n, details ) =>
		countedOr(
			n,
			( count ) => {
				const phpNamed = sprintf(
					/* translators: 1: number of known vulnerabilities (advisories), 2: PHP version */
					_n(
						'%1$d known vulnerability in PHP %2$s',
						'%1$d known vulnerabilities in PHP %2$s',
						count
					),
					count,
					details?.php_version ?? ''
				);
				const phpBare = sprintf(
					/* translators: %d: number of known vulnerabilities (advisories) */
					_n(
						'%d known vulnerability in PHP',
						'%d known vulnerabilities in PHP',
						count
					),
					count
				);
				const byArea = {
					core: sprintf(
						/* translators: %d: number of known vulnerabilities (advisories) */
						_n(
							'%d known vulnerability in WordPress core',
							'%d known vulnerabilities in WordPress core',
							count
						),
						count
					),
					plugin: sprintf(
						/* translators: %d: number of known vulnerabilities (advisories) */
						_n(
							'%d known plugin vulnerability detected',
							'%d known plugin vulnerabilities detected',
							count
						),
						count
					),
					theme: sprintf(
						/* translators: %d: number of known vulnerabilities (advisories) */
						_n(
							'%d known vulnerability in themes',
							'%d known vulnerabilities in themes',
							count
						),
						count
					),
					php: details?.php_version ? phpNamed : phpBare,
				};
				const anywhere = sprintf(
					/* translators: %d: number of known vulnerabilities (advisories) */
					_n(
						'%d known vulnerability',
						'%d known vulnerabilities',
						count
					),
					count
				);
				return byArea[ onlyArea( details ) ] ?? anywhere;
			},
			__( 'Known vulnerabilities detected' )
		),
	[ TaskKeys.CORE_UPDATES ]: ( n, details ) => {
		const named = sprintf(
			/* translators: %s: WordPress version */
			__( 'WordPress %s is available' ),
			details?.version ?? ''
		);
		const bare = __( 'A WordPress update is available' );
		return details?.version ? named : bare;
	},
	// Worded like the scan's update findings: "… (installed -> offered)".
	[ TaskKeys.DURABL_UPDATE ]: ( n, details ) => {
		const range = details?.current
			? `${ details.current } -> ${ details?.version }`
			: details?.version;
		const named = sprintf(
			/* translators: %s: version range, e.g. "1.2.0 -> 1.3.0" */
			__( 'Durabl update available (%s)' ),
			range ?? ''
		);
		const bare = __( 'Durabl update available' );
		return details?.version ? named : bare;
	},
	[ TaskKeys.PLUGIN_UPDATES ]: ( n ) =>
		countedOr(
			n,
			( count ) =>
				sprintf(
					/* translators: %d: number of plugin updates */
					_n(
						'%d plugin update available',
						'%d plugin updates available',
						count
					),
					count
				),
			__( 'Plugin updates are available' )
		),
	[ TaskKeys.THEME_UPDATES ]: ( n ) =>
		countedOr(
			n,
			( count ) =>
				sprintf(
					/* translators: %d: number of theme updates */
					_n(
						'%d theme update available',
						'%d theme updates available',
						count
					),
					count
				),
			__( 'Theme updates are available' )
		),
	[ TaskKeys.PHP_VERSION ]: ( n, details ) => {
		const named = sprintf(
			/* translators: %s: PHP version */
			__( 'PHP %s is outdated' ),
			details?.php_version ?? ''
		);
		const bare = __( 'The PHP version is outdated' );
		return details?.php_version ? named : bare;
	},
	[ TaskKeys.MODIFIED_FILES ]: ( n, details ) =>
		countedOr(
			n,
			( count ) => {
				const byArea = {
					core: sprintf(
						/* translators: %d: number of modified files */
						_n(
							'%d modified file in WordPress core',
							'%d modified files in WordPress core',
							count
						),
						count
					),
					plugin: sprintf(
						/* translators: %d: number of modified files */
						_n(
							'%d modified file in plugins',
							'%d modified files in plugins',
							count
						),
						count
					),
					theme: sprintf(
						/* translators: %d: number of modified files */
						_n(
							'%d modified file in themes',
							'%d modified files in themes',
							count
						),
						count
					),
				};
				const anywhere = sprintf(
					/* translators: %d: number of modified files */
					_n(
						'%d modified file detected',
						'%d modified files detected',
						count
					),
					count
				);
				return byArea[ onlyArea( details ) ] ?? anywhere;
			},
			__( 'Modified files detected' )
		),
	[ TaskKeys.MALWARE ]: ( n ) =>
		countedOr(
			n,
			( count ) =>
				sprintf(
					/* translators: %d: number of files with malicious code */
					_n(
						'%d file contains malicious code',
						'%d files contain malicious code',
						count
					),
					count
				),
			__( 'Malicious code detected in files' )
		),
	[ TaskKeys.DATABASE_CONTENT ]: ( n ) =>
		countedOr(
			n,
			( count ) =>
				sprintf(
					/* translators: %d: number of database findings */
					_n(
						'%d malicious or spam entry found in the database',
						'%d malicious or spam entries found in the database',
						count
					),
					count
				),
			__( 'Malicious or spam content detected in the database' )
		),
	[ TaskKeys.ADMIN_USERNAME ]: ( n, details ) => {
		if ( Number.isInteger( n ) && n > 1 ) {
			return sprintf(
				/* translators: %d: number of administrators named "admin" */
				_n(
					'%d administrator is named "admin"',
					'%d administrators are named "admin"',
					n
				),
				n
			);
		}
		const lines = {
			both: __(
				'Administrator username and display name are both “admin”'
			),
			login: __( 'An administrator uses “admin” as the username' ),
			display: __( 'An administrator uses “admin” as the display name' ),
		};
		if ( details?.login && details?.display_name ) {
			return lines.both;
		}
		return details?.display_name ? lines.display : lines.login;
	},
	[ TaskKeys.SUSPICIOUS_ADMINS ]: ( n ) =>
		countedOr(
			n,
			( count ) =>
				sprintf(
					/* translators: %d: number of administrator findings */
					_n(
						'%d suspicious or inactive administrator',
						'%d suspicious or inactive administrators',
						count
					),
					count
				),
			__( 'Suspicious or inactive administrators were found' )
		),
	[ TaskKeys.WEAK_PASSWORDS ]: ( n ) =>
		countedOr(
			n,
			( count ) =>
				sprintf(
					/* translators: %d: number of accounts with a weak password */
					_n(
						'%d user has a weak password',
						'%d users have weak passwords',
						count
					),
					count
				),
			__( 'Some users have weak passwords' )
		),
	[ TaskKeys.EXPOSED_FILES ]: ( n ) =>
		countedOr(
			n,
			( count ) =>
				sprintf(
					/* translators: %d: number of publicly reachable files */
					_n(
						'%d sensitive file can be accessed publicly',
						'%d sensitive files can be accessed publicly',
						count
					),
					count
				),
			__( 'Sensitive files are publicly accessible' )
		),
	[ TaskKeys.TWO_FACTOR ]: () =>
		__( 'Two-factor authentication is disabled for administrators' ),
	[ TaskKeys.BRUTE_FORCE ]: () => __( 'Brute force protection is off' ),
	[ TaskKeys.XMLRPC ]: () => __( 'Sign-in through XML-RPC is allowed' ),
	[ TaskKeys.SITE_HARDENING ]: ( n ) =>
		countedOr(
			n,
			( count ) =>
				sprintf(
					/* translators: %d: number of Site hardening features switched off */
					_n(
						'%d hardening feature is still off',
						'%d hardening features are still off',
						count
					),
					count
				),
			__( 'Some site hardening protections are disabled' )
		),
	[ TaskKeys.SECURITY_HEADERS ]: ( n ) =>
		countedOr(
			n,
			( count ) =>
				sprintf(
					/* translators: %d: number of missing or misconfigured headers */
					_n(
						'%d security header is missing or has a non-recommended value',
						'%d security headers are missing or have non-recommended values',
						count
					),
					count
				),
			__( 'Recommended security headers are missing' )
		),
	[ TaskKeys.HTTPS ]: () =>
		__( 'HTTPS is disabled or HTTP does not redirect to HTTPS' ),
	[ TaskKeys.TLS_HSTS ]: () =>
		__( 'TLS versions older than 1.2 are allowed or HSTS is disabled' ),
	[ TaskKeys.FIREWALL ]: () =>
		__( 'Firewall rules log matching requests without blocking them' ),
	[ TaskKeys.BLOCKLISTS ]: () =>
		__( 'Site domain or server IP appears on a blocklist' ),
	[ TaskKeys.SCHEDULED_SCAN ]: () => __( 'Scheduled scans are off' ),
	[ TaskKeys.SCAN_REPORTS ]: () => __( 'Scan reports by email are off' ),
};

// A done task's line: what is now true.
const DONE = {
	[ TaskKeys.VULNERABILITIES ]: __(
		'No known vulnerabilities detected in WordPress, plugins or themes'
	),
	[ TaskKeys.CORE_UPDATES ]: __( 'WordPress is up to date' ),
	[ TaskKeys.DURABL_UPDATE ]: __( 'Durabl is up to date' ),
	[ TaskKeys.PLUGIN_UPDATES ]: __( 'Plugins are up to date' ),
	[ TaskKeys.THEME_UPDATES ]: __( 'Themes are up to date' ),
	[ TaskKeys.PHP_VERSION ]: __( 'The PHP version is supported' ),
	[ TaskKeys.MODIFIED_FILES ]: __(
		'WordPress, plugin and theme files match official releases'
	),
	[ TaskKeys.MALWARE ]: __( 'No malicious code detected in files' ),
	[ TaskKeys.DATABASE_CONTENT ]: __(
		'No malicious or spam content detected in the database'
	),
	[ TaskKeys.ADMIN_USERNAME ]: __( 'No administrator is named "admin"' ),
	[ TaskKeys.SUSPICIOUS_ADMINS ]: __(
		'No suspicious or inactive administrators'
	),
	[ TaskKeys.WEAK_PASSWORDS ]: __( 'No weak passwords found' ),
	[ TaskKeys.EXPOSED_FILES ]: __(
		'No sensitive files are publicly accessible'
	),
	[ TaskKeys.TWO_FACTOR ]: __(
		'Two-factor authentication is required for administrators'
	),
	[ TaskKeys.BRUTE_FORCE ]: __( 'Brute force protection is on' ),
	[ TaskKeys.XMLRPC ]: __( 'Sign-in through XML-RPC is blocked' ),
	[ TaskKeys.SITE_HARDENING ]: __( 'All hardening features are on' ),
	[ TaskKeys.SECURITY_HEADERS ]: __(
		'Security headers are set as recommended'
	),
	[ TaskKeys.HTTPS ]: __( 'SSL is enabled on your site' ),
	[ TaskKeys.TLS_HSTS ]: __( 'TLS 1.2 or newer is required and HSTS is on' ),
	[ TaskKeys.FIREWALL ]: __( 'Firewall rules block attacks' ),
	[ TaskKeys.BLOCKLISTS ]: __(
		'Your domain and server IP are not on blocklists'
	),
	[ TaskKeys.SCHEDULED_SCAN ]: __( 'Scans run on a schedule' ),
	[ TaskKeys.SCAN_REPORTS ]: __( 'Scan reports are sent by email' ),
};

// A task whose source has not answered yet: what is still to be checked.
const UNCHECKED = {
	[ TaskKeys.VULNERABILITIES ]: __(
		'Vulnerabilities have not been checked yet'
	),
	[ TaskKeys.CORE_UPDATES ]: __(
		'WordPress updates have not been checked yet'
	),
	[ TaskKeys.DURABL_UPDATE ]: __(
		'Durabl updates have not been checked yet'
	),
	[ TaskKeys.PLUGIN_UPDATES ]: __(
		'Plugin updates have not been checked yet'
	),
	[ TaskKeys.THEME_UPDATES ]: __( 'Theme updates have not been checked yet' ),
	[ TaskKeys.PHP_VERSION ]: __( 'The PHP version has not been checked yet' ),
	[ TaskKeys.MODIFIED_FILES ]: __(
		'File integrity has not been checked yet'
	),
	[ TaskKeys.MALWARE ]: __( 'Files have not been checked for malware yet' ),
	[ TaskKeys.DATABASE_CONTENT ]: __(
		'The database has not been checked for spam yet'
	),
	[ TaskKeys.ADMIN_USERNAME ]: __(
		'Administrator names have not been checked yet'
	),
	[ TaskKeys.SUSPICIOUS_ADMINS ]: __(
		'Administrators have not been checked yet'
	),
	[ TaskKeys.WEAK_PASSWORDS ]: __( 'Passwords have not been checked yet' ),
	[ TaskKeys.EXPOSED_FILES ]: __(
		'Sensitive files have not been checked yet'
	),
	[ TaskKeys.TWO_FACTOR ]: __(
		'Two-factor authentication could not be checked'
	),
	[ TaskKeys.BRUTE_FORCE ]: __(
		'Brute-force protection could not be checked'
	),
	[ TaskKeys.XMLRPC ]: __( 'XML-RPC sign-in could not be checked' ),
	[ TaskKeys.SITE_HARDENING ]: __( 'Hardening has not been checked yet' ),
	[ TaskKeys.SECURITY_HEADERS ]: __(
		'Security headers have not been checked yet'
	),
	[ TaskKeys.HTTPS ]: __( 'HTTPS could not be checked' ),
	[ TaskKeys.TLS_HSTS ]: __( 'TLS and HSTS could not be checked' ),
	[ TaskKeys.FIREWALL ]: __( 'The firewall mode could not be read' ),
	[ TaskKeys.BLOCKLISTS ]: __( 'Blocklists have not been checked yet' ),
	[ TaskKeys.SCHEDULED_SCAN ]: __( 'The scan schedule could not be read' ),
	[ TaskKeys.SCAN_REPORTS ]: __( 'Scan report settings could not be read' ),
};

/**
 * A task's line. A key this build has no copy for (a task the server added
 * later) reads as a generic line for its state, never as an empty row.
 *
 * @param {Object} task a task from `GET /security-tasks`
 * @return {string} the line the block lists it under
 */
export const taskTitle = ( task ) => {
	const fallback = {
		open: __( 'A security task needs attention' ),
		done: __( 'Security task completed' ),
		unchecked: __( 'Security task not checked yet' ),
	};
	if ( TaskStates.DONE === task.state ) {
		return DONE[ task.key ] ?? fallback.done;
	}
	if ( TaskStates.OPEN !== task.state ) {
		return UNCHECKED[ task.key ] ?? fallback.unchecked;
	}
	if ( task.details?.title ) {
		return task.details.title;
	}
	return (
		OPEN[ task.key ]?.( task.count ?? null, task.details ) ?? fallback.open
	);
};

// Tasks whose ignored findings return by themselves once their file changes. A
// database-content rule is keyed by its row and match, so only "Stop ignoring" lifts it.
const CONTENT_BOUND = new Set( [ TaskKeys.MALWARE, TaskKeys.MODIFIED_FILES ] );

// Tasks whose `count` is not the number of findings (known advisories, not components).
const NOT_FINDING_COUNT = new Set( [ TaskKeys.VULNERABILITIES ] );

/**
 * The confirmation a Dismiss asks for: what is hidden, where it goes and how it
 * comes back. Every sentence is translated whole; the table picks which apply.
 *
 * @param {Object} task a task from `GET /security-tasks`
 * @param {string} line the line the block lists it under
 * @return {{title: string, body: string[], confirmLabel: string}} the dialog's copy
 */
export const dismissCopy = ( task, line ) => {
	const counted =
		Number.isInteger( task.count ) && ! NOT_FINDING_COUNT.has( task.key );
	const n = counted ? task.count : 0;
	const moved = {
		counted: sprintf(
			/* translators: 1: the security task's line, 2: number of findings */
			_n(
				'“%1$s”: %2$d finding moves to Scan Results → Ignored Results',
				'“%1$s”: %2$d findings move to Scan Results → Ignored Results',
				n
			),
			line,
			n
		),
		uncounted: sprintf(
			/* translators: %s: the security task's line */
			__( '“%s”: its findings move to Scan Results → Ignored Results.' ),
			line
		),
	};
	const restore = __(
		'Select “Stop ignoring” there to list a finding again'
	);
	const changes = __(
		'A dismissed finding also returns by itself when its file or content changes'
	);

	return {
		title: __( 'Dismiss this task?' ),
		body: [
			counted ? moved.counted : moved.uncounted,
			restore,
			...( CONTENT_BOUND.has( task.key ) ? [ changes ] : [] ),
		],
		confirmLabel: __( 'Dismiss' ),
	};
};

// The fix each open task's title leads to, named in its hover card.
const FIX_LABEL = {
	[ TaskKeys.VULNERABILITIES ]: __( 'Update vulnerable components' ),
	[ TaskKeys.CORE_UPDATES ]: __( 'Update WordPress' ),
	[ TaskKeys.DURABL_UPDATE ]: __( 'Update Durabl' ),
	[ TaskKeys.PLUGIN_UPDATES ]: __( 'Update plugins' ),
	[ TaskKeys.THEME_UPDATES ]: __( 'Update themes' ),
	[ TaskKeys.PHP_VERSION ]: __( 'Update PHP' ),
	[ TaskKeys.MODIFIED_FILES ]: __( 'Restore files' ),
	[ TaskKeys.MALWARE ]: __( 'Review files' ),
	[ TaskKeys.DATABASE_CONTENT ]: __( 'Review content' ),
	[ TaskKeys.ADMIN_USERNAME ]: __( 'Review administrators' ),
	[ TaskKeys.SUSPICIOUS_ADMINS ]: __( 'Review administrators' ),
	[ TaskKeys.WEAK_PASSWORDS ]: __( 'Review users' ),
	[ TaskKeys.EXPOSED_FILES ]: __( 'Review files' ),
	[ TaskKeys.TWO_FACTOR ]: __( 'Enable 2FA' ),
	[ TaskKeys.BRUTE_FORCE ]: __( 'Enable protection' ),
	[ TaskKeys.XMLRPC ]: __( 'Block XML-RPC sign-in' ),
	[ TaskKeys.SITE_HARDENING ]: __( 'Review hardening' ),
	[ TaskKeys.SECURITY_HEADERS ]: __( 'Fix headers' ),
	[ TaskKeys.HTTPS ]: __( 'Enable HTTPS' ),
	[ TaskKeys.TLS_HSTS ]: __( 'Configure TLS' ),
	[ TaskKeys.FIREWALL ]: __( 'Enable blocking' ),
	[ TaskKeys.BLOCKLISTS ]: __( 'Review listings' ),
	[ TaskKeys.SCHEDULED_SCAN ]: __( 'Schedule scans' ),
	[ TaskKeys.SCAN_REPORTS ]: __( 'Turn on reports' ),
};

// The one-click fix a task's chevron opens instead, by its `action.type`.
const ACTION_LABEL = {
	block_access: __( 'Block access' ),
	rename_user: __( 'Rename user' ),
};

/**
 * @param {Object}  task      a task from `GET /security-tasks`
 * @param {boolean} hasDialog the chevron opens the task's one-click dialog
 * @return {string} the name of the fix its chevron opens
 */
export const fixLabel = ( task, hasDialog = false ) => {
	const fallback = __( 'Open' );
	if ( TaskStates.OPEN !== task.state ) {
		return fallback;
	}
	return (
		( hasDialog && ACTION_LABEL[ task.action?.type ] ) ||
		FIX_LABEL[ task.key ] ||
		fallback
	);
};
