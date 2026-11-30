import { __ } from 'lib/i18n';

/**
 * The range a page opens on. Frontend mirror of PHP's
 * `AnalyticsPeriod::DEFAULT_PERIOD`, which every period-aware REST route
 * already declares as its `default` — so a page that hardcodes a different one
 * silently disagrees with the response it gets before the user touches the
 * selector.
 */
export const DEFAULT_PERIOD = '24h';

export const getPeriodOptions = () => [
	{ value: '30m', label: __( 'Last 30 minutes' ) },
	{ value: '6h', label: __( 'Last 6 hours' ) },
	{ value: '12h', label: __( 'Last 12 hours' ) },
	{ value: '24h', label: __( 'Last 24 hours' ) },
	{ value: '7d', label: __( 'Last 7 days' ) },
	{ value: '30d', label: __( 'Last 30 days' ) },
];
