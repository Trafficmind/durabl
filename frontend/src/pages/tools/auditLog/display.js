import { __ } from 'lib/i18n';
import { RETENTION_DAYS } from 'lib/auditLog';

/**
 * The words the Recent events table, its open record and the settings drawer
 * print for the routes' keys. Each is translated on its own and looked up,
 * never chosen between by a ternary (frontend CLAUDE.md → i18n).
 */

// `lib/auditLog` CATEGORIES.
export const CATEGORY_LABEL = {
	authentication: __( 'Authentication' ),
	users: __( 'Users & permissions' ),
	updates: __( 'Plugins, themes & updates' ),
	firewall: __( 'Firewall' ),
	settings: __( 'Site settings' ),
	multisite: __( 'Multisite' ),
	content: __( 'Content' ),
};

// `lib/auditLog` recordSource().
export const SOURCE_LABEL = {
	admin: __( 'WP Admin' ),
	ajax: __( 'AJAX' ),
	rest: __( 'REST API' ),
	xmlrpc: __( 'XML-RPC' ),
	login: __( 'Login page' ),
	cron: __( 'WP-Cron' ),
	cli: __( 'WP-CLI' ),
	site: __( 'Front end' ),
};

// `lib/auditLog` RETENTION_DAYS, keyed by days.
export const RETENTION_LABEL = {
	30: __( '30 days' ),
	90: __( '90 days' ),
	180: __( '180 days' ),
	365: __( '1 year' ),
	730: __( '2 years' ),
};

// The settings drawer's retention period choices, in `RETENTION_DAYS` order.
export const RETENTION_OPTIONS = RETENTION_DAYS.map( ( days ) => ( {
	value: days,
	label: RETENTION_LABEL[ days ],
} ) );

// `lib/auditLog` HISTORY_RANGES: the ranges past the page-header periods.
export const HISTORY_RANGE_LABEL = {
	'90d': __( 'Last 90 days' ),
	'180d': __( 'Last 180 days' ),
	'365d': __( 'Last year' ),
	'730d': __( 'Last 2 years' ),
};
