import { __ } from 'lib/i18n';

export const getScoreVariant = ( score ) => {
	if ( score >= 90 ) {
		return 'good';
	}
	if ( score >= 50 && score <= 89 ) {
		return 'average';
	}
	return 'poor';
};

// A median response time, the edge's or the origin's, on four steps: up to
// 100 ms reads as instant (the RAIL model's response budget), 200 ms is
// PageSpeed Insights' server target, and above 600 ms Lighthouse fails the
// "Reduce initial server response time" audit. That audit times the document
// as the browser receives it, which on a proxied site is the edge's answer, so
// one scale serves both. Rated at whole milliseconds, the precision the card
// prints, so "200 ms" never reads as over the target. A missing value has no
// rating.
export const RESPONSE_TIME_EXCELLENT_MS = 100;
export const RESPONSE_TIME_GOOD_MS = 200;
export const RESPONSE_TIME_POOR_MS = 600;

export const getResponseTimeVariant = ( ms ) => {
	if ( typeof ms !== 'number' || Number.isNaN( ms ) ) {
		return null;
	}
	const whole = Math.round( ms );
	if ( whole <= RESPONSE_TIME_EXCELLENT_MS ) {
		return 'excellent';
	}
	if ( whole <= RESPONSE_TIME_GOOD_MS ) {
		return 'good';
	}
	if ( whole <= RESPONSE_TIME_POOR_MS ) {
		return 'average';
	}
	return 'poor';
};

export const getAuditSeverity = ( score ) => {
	if ( score === null || score === undefined ) {
		return 'info';
	}
	if ( score >= 0.9 ) {
		return 'good';
	}
	if ( score >= 0.5 ) {
		return 'average';
	}
	return 'poor';
};

export const STATUS_LABELS = {
	success: __( 'Success' ),
	in_process: __( 'In progress' ),
	waiting: __( 'Waiting' ),
	error: __( 'Error' ),
};

export const SOURCE_LABELS = {
	manual: __( 'Manual' ),
	scheduled: __( 'Scheduled' ),
};

// The run history's filters (Figma 12776:223519). The periods are
// `runs.js`'s `PERIOD_DAYS`; "All time" keeps every run the drawer read.
export const PERIOD_OPTIONS = [
	{ value: '7d', label: __( 'Last 7 days' ) },
	{ value: '30d', label: __( 'Last 30 days' ) },
	{ value: '90d', label: __( 'Last 90 days' ) },
	{ value: 'all', label: __( 'All time' ) },
];

// The run statuses the run history's status filter offers, in its order.
// `STATUS_LABELS` only names a status; a status it names is not offered for
// that reason alone.
export const FILTERABLE_STATUSES = [
	'success',
	'in_process',
	'waiting',
	'error',
];

export const STATUS_OPTIONS = [
	{ value: 'all', label: __( 'All statuses' ) },
	...FILTERABLE_STATUSES.map( ( value ) => ( {
		value,
		label: STATUS_LABELS[ value ],
	} ) ),
];

export const AUDIT_ID = {
	FIRST_PAINT: 'first-contentful-paint',
	LARGEST_PAINT: 'largest-contentful-paint',
	SPEED_INDEX: 'speed-index',
	INTERACTIVE: 'interactive',
	LAYOUT_SHIFT: 'cumulative-layout-shift',
	TOTAL_BLOCKING_TIME: 'total-blocking-time',
};

export const METRICS = [
	{
		id: AUDIT_ID.FIRST_PAINT,
		title: __( 'First paint' ),
	},
	{
		id: AUDIT_ID.LARGEST_PAINT,
		title: __( 'Largest paint' ),
	},
	{
		id: AUDIT_ID.SPEED_INDEX,
		title: __( 'Speed index' ),
	},
	{
		id: AUDIT_ID.INTERACTIVE,
		title: __( 'Interactive time' ),
	},
	{
		id: AUDIT_ID.TOTAL_BLOCKING_TIME,
		title: __( 'Blocking time' ),
	},
	{
		id: AUDIT_ID.LAYOUT_SHIFT,
		title: __( 'Layout shift' ),
	},
];
