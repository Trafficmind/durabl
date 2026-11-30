import { __, sprintf } from 'lib/i18n';
import {
	ActivityIcon,
	BanIcon,
	ChartColumnIcon,
	DatabaseIcon,
	FileTextIcon,
	GlobeIcon,
	KeyRoundIcon,
	LockIcon,
	LogInIcon,
	RefreshCwIcon,
	ShieldAlertIcon,
	ShieldCheckIcon,
	ShieldOffIcon,
	TimerIcon,
	UnplugIcon,
	UserRoundPlusIcon,
	UserRoundXIcon,
} from 'assets/icons';

/**
 * What the Email notifications tab says about each catalogue entry (Figma
 * "Durabl Email Notifications"): the group cards' titles and each event's icon,
 * name, description and inline parameter controls. The catalogue itself — which
 * events exist, their switches and parameter bounds — is the backend's
 * (`EventCatalogue`); an id this file does not know is not drawn.
 *
 * A control is `{ param, kind }` (`select` with `options`, `number` with a
 * `suffix`, `roles`) or `{ text }` for the words between controls.
 */

const SEVERITY_OPTIONS = [
	{ value: 'low', label: __( 'Low' ) },
	{ value: 'medium', label: __( 'Medium' ) },
	{ value: 'high', label: __( 'High' ) },
	{ value: 'critical', label: __( 'Critical' ) },
];

const DEVICE_OPTIONS = [
	{ value: 'new', label: __( 'a new device' ) },
	{ value: 'any', label: __( 'any device' ) },
];

const FREQUENCY_OPTIONS = [
	{ value: 'daily', label: __( 'Daily' ) },
	{ value: 'weekly', label: __( 'Weekly' ) },
	{ value: 'monthly', label: __( 'Monthly' ) },
];

const FREQUENCY = {
	lead: __( 'Frequency' ),
	controls: [
		{
			param: 'frequency',
			kind: 'select',
			options: FREQUENCY_OPTIONS,
			label: __( 'Frequency' ),
		},
	],
};

export const GROUP_VIEWS = {
	scanner: {
		title: __( 'Vulnerability Scanner' ),
		subtitle: __( 'Alerts for scan results and site reputation' ),
	},
	firewall: {
		title: __( 'Web Firewall' ),
		subtitle: __( 'Alerts for firewall status and blocked traffic' ),
	},
	login: {
		title: __( 'Login Security' ),
		subtitle: __( 'Alerts for sign-ins and user accounts' ),
	},
	site: {
		title: __( 'Site' ),
		subtitle: __( 'Alerts for SSL, backups and plugin status' ),
	},
	reports: {
		title: __( 'Reports' ),
		subtitle: __( 'Scheduled summaries sent to the recipients' ),
	},
};

export const EVENT_VIEWS = {
	'scan.new_issues': {
		Icon: ShieldAlertIcon,
		title: __( 'New scan issues' ),
		description: __(
			'A scan finds new issues at or above the selected severity'
		),
		lead: __( 'Severity threshold' ),
		controls: [
			{
				param: 'min_severity',
				kind: 'select',
				options: SEVERITY_OPTIONS,
				label: __( 'Severity threshold' ),
			},
		],
	},
	'scan.core_files': {
		Icon: FileTextIcon,
		title: __( 'Core file changes' ),
		description: __(
			'WordPress core files differ from the official release'
		),
	},
	'scan.failed': {
		Icon: TimerIcon,
		title: __( 'Scan failed' ),
		description: __( 'A scheduled scan fails or times out' ),
	},
	'scan.ip_blocklisted': {
		Icon: ShieldCheckIcon,
		title: __( 'Server IP blocklisted' ),
		description: __(
			'The server IP address is listed on a spam or malware blocklist'
		),
	},
	'firewall.disabled': {
		Icon: ShieldOffIcon,
		title: __( 'Firewall turned off' ),
		description: __( 'The firewall mode is changed to Off' ),
	},
	'firewall.attack_threshold': {
		Icon: ActivityIcon,
		title: __( 'Attack threshold exceeded' ),
		description: __(
			'Blocked attacks exceed the threshold within the time window'
		),
		lead: __( 'Attack threshold' ),
		controls: [
			{
				param: 'attacks',
				kind: 'number',
				suffix: __( 'attacks' ),
				label: __( 'Number of attacks' ),
			},
			{ text: __( 'per' ) },
			{
				param: 'minutes',
				kind: 'number',
				suffix: __( 'minutes' ),
				label: __( 'Time window in minutes' ),
			},
		],
	},
	'firewall.ip_blocked': {
		Icon: BanIcon,
		title: __( 'IP address blocked' ),
		// Neutral on purpose: a rate limiting rule bans it locally, AI Bot Detection at the edge.
		description: __( 'An IP address is banned' ),
	},
	'login.sign_in': {
		Icon: LogInIcon,
		title: __( 'User sign-in' ),
		description: __( 'A user with a selected role signs in' ),
		lead: __( 'Notify when' ),
		controls: [
			{ param: 'roles', kind: 'roles', label: __( 'Roles' ) },
			{ text: __( 'sign in on' ) },
			{
				param: 'device',
				kind: 'select',
				options: DEVICE_OPTIONS,
				label: __( 'Devices' ),
			},
		],
	},
	'login.ip_locked_out': {
		Icon: UserRoundXIcon,
		title: __( 'IP address locked out' ),
		description: __( 'An IP address reaches the failed sign-in limit' ),
	},
	'login.two_factor_failed': {
		Icon: LockIcon,
		title: __( 'Failed 2FA attempts' ),
		description: __(
			'Sign-ins to an account are paused after repeated incorrect 2FA codes'
		),
	},
	'login.password_compromised': {
		Icon: ShieldAlertIcon,
		title: __( 'Compromised password' ),
		description: __(
			'A sign-in is blocked because the password was found in a data breach'
		),
	},
	'login.new_admin': {
		Icon: UserRoundPlusIcon,
		title: __( 'New administrator' ),
		description: __(
			'A user is created with or granted the Administrator role'
		),
	},
	'login.password_reset': {
		Icon: KeyRoundIcon,
		title: __( 'Password reset request' ),
		description: __(
			'A password reset is requested for an existing account'
		),
	},
	'site.ssl_expiring': {
		Icon: LockIcon,
		title: __( 'SSL certificate expiring' ),
		description: __(
			'The SSL certificate expires in 14 days, and again 3 days before'
		),
	},
	'site.backup_failed': {
		Icon: DatabaseIcon,
		title: __( 'Backup failed' ),
		description: __( 'A scheduled database backup fails' ),
	},
	'site.plugin_deactivated': {
		Icon: UnplugIcon,
		title: __( 'Durabl deactivated' ),
		description: __( 'The Durabl plugin is deactivated' ),
	},
	'site.plugin_updated': {
		Icon: RefreshCwIcon,
		title: __( 'Durabl updated' ),
		description: __( 'Durabl is updated' ),
	},
	'report.firewall': {
		Icon: ChartColumnIcon,
		title: __( 'Firewall report' ),
		description: __( 'Blocked requests, top rules and top IP addresses' ),
		...FREQUENCY,
	},
	'report.traffic': {
		Icon: GlobeIcon,
		title: __( 'Traffic report' ),
		description: __( 'Requests, visitors and response codes' ),
		...FREQUENCY,
	},
};

// Where the firewall runs decides who evaluates the two blocked-request events:
// the local pipeline does not exist behind the Trafficmind edge, so Trafficmind
// watches that traffic itself. Both notes are translated unconditionally and the
// protection picks one: the minifier folds a ternary between two `__()` calls
// into one call the extractor cannot read.
const EDGE_NOTES = {
	edge: __( 'Evaluated by Trafficmind for traffic served through the edge' ),
	mixed: __(
		'Evaluated by Trafficmind for sites served through the edge. Only sites served locally are evaluated here'
	),
};

// What an event shown inactive needs (the backend's `requires`), by its id.
export const REQUIREMENT_NOTES = {
	site_reputation: __( 'Requires the site reputation check' ),
};

/**
 * An event's description, with where it is evaluated added for an event the
 * local firewall pipeline is the source of while some or all traffic is served
 * through the edge.
 *
 * @param {string}  description the event's own description
 * @param {boolean} atEdge      the catalogue marks the event `evaluated_at_edge`
 * @param {string}  protection  `local`, `edge` or `mixed`
 * @return {string} the description to show
 */
export const describeEvent = ( description, atEdge, protection ) => {
	const note = atEdge ? EDGE_NOTES[ protection ] : undefined;
	if ( ! note ) {
		return description;
	}

	/* translators: 1: what the event does, 2: where the event is evaluated */
	return sprintf( __( '%1$s. %2$s' ), description, note );
};
