import { __ } from 'lib/i18n';

// Shared "top-N" selector options for every Core Web Vitals card (Summary,
// Trend, Performance Breakdown) — sent as the `items` query param.
export const CWV_ITEMS_OPTIONS = [
	{ value: '5', label: __( 'Show 5' ) },
	{ value: '10', label: __( 'Show 10' ) },
	{ value: '15', label: __( 'Show 15' ) },
];
