import {
	ActivityIcon,
	BanIcon,
	CloudDownloadIcon,
	KeyRoundLucideIcon,
	LogOutIcon,
	RefreshCwLucideIcon,
	ScanSearchIcon,
	WordpressIcon,
	ZapIcon,
} from 'assets/icons';
import { __ } from 'lib/i18n';

// `run` actions go through `POST /quick-actions/{key}` after a confirmation,
// `download` ones fetch a file after a confirmation, `link` actions open the page
// that does the job, `soon` ones have no backend yet.
export const QuickActionKinds = {
	RUN: 'run',
	LINK: 'link',
	DOWNLOAD: 'download',
	SOON: 'soon',
};

// `destructive` marks a run that takes something away (sessions, passwords, files), whose
// confirmation is red; every other confirmation is a plain one.
export const QUICK_ACTIONS = {
	reinstall_plugins: {
		Icon: RefreshCwLucideIcon,
		kind: QuickActionKinds.RUN,
		destructive: true,
		label: __( 'Reinstall plugins' ),
	},
	reset_passwords: {
		Icon: KeyRoundLucideIcon,
		kind: QuickActionKinds.RUN,
		destructive: true,
		label: __( 'Reset passwords' ),
	},
	log_out_everyone: {
		Icon: LogOutIcon,
		kind: QuickActionKinds.RUN,
		destructive: true,
		label: __( 'Log out everyone' ),
	},
	block_ip: {
		Icon: BanIcon,
		kind: QuickActionKinds.LINK,
		urlKey: 'wafAccessRules',
		label: __( 'Block an IP address' ),
	},
	reinstall_core: {
		Icon: WordpressIcon,
		kind: QuickActionKinds.RUN,
		destructive: true,
		label: __( 'Reinstall WordPress core' ),
	},
	run_scan: {
		Icon: ScanSearchIcon,
		kind: QuickActionKinds.RUN,
		label: __( 'Run a security scan' ),
	},
	purge_edge_cache: {
		Icon: ZapIcon,
		kind: QuickActionKinds.RUN,
		label: __( 'Purge edge cache' ),
	},
	export_import_settings: {
		Icon: CloudDownloadIcon,
		kind: QuickActionKinds.LINK,
		urlKey: 'importExport',
		label: __( 'Export or import settings' ),
	},
	download_diagnostics: {
		Icon: ActivityIcon,
		kind: QuickActionKinds.DOWNLOAD,
		label: __( 'Download diagnostics' ),
	},
};

const BASE = [ 'reinstall_plugins', 'reset_passwords', 'log_out_everyone' ];
const LOGIN_SECURITY = [ ...BASE, 'block_ip', 'reinstall_core', 'run_scan' ];

// What each page's menu holds: every page the three, Login Security its six,
// Settings all nine in the design's own order.
export const QuickActionSets = {
	DEFAULT: BASE,
	LOGIN_SECURITY,
	SETTINGS: [
		'log_out_everyone',
		'reset_passwords',
		'block_ip',
		'reinstall_plugins',
		'reinstall_core',
		'run_scan',
		'purge_edge_cache',
		'export_import_settings',
		'download_diagnostics',
	],
};
