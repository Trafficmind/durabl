import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import {
	formatChartTime,
	formatNumberShort,
	CHART_ACCENT,
	token,
} from 'lib/utils';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';

const PROCESSED_COLOR = CHART_ACCENT;
const CHALLENGED_COLOR = token( 'bg-caution' );
const BLOCKED_COLOR = token( 'bg-critical' );
const RATE_LIMITED_COLOR = token( 'bg-pink' );

export const COLOR_BY_LABEL = {
	processed: PROCESSED_COLOR,
	challenged: CHALLENGED_COLOR,
	blocked: BLOCKED_COLOR,
	rate_limited: RATE_LIMITED_COLOR,
};

/**
 * @param {Object} root0
 * @param {Object} root0.analytics `useBotDetectionAnalyticsApi`'s normalized payload
 * @param {string} root0.period    selected period, for the chart's date-formatted X axis
 */
export const useRequestsTrend = ( { analytics, period } ) => {
	// The series in the KPI cards' order: Logged, Challenged, Blocked, Rate
	// limited. The chart draws its areas and lists its tooltip rows in the
	// order of these keys, and the legend below follows it.
	const trendAreaChartData = useMemo(
		() =>
			analytics.processed_series.map( ( item, index ) => ( {
				name: formatChartTime( item.period, period ),
				processed: item.value || 0,
				challenged: analytics.challenged_series[ index ]?.value || 0,
				blocked: analytics.blocked_series[ index ]?.value || 0,
				rate_limited:
					analytics.rate_limited_series[ index ]?.value || 0,
			} ) ),
		[ analytics, period ]
	);

	const hasTrendData = hasNonZeroValue( trendAreaChartData, [
		'processed',
		'challenged',
		'blocked',
		'rate_limited',
	] );

	// Stacked legend: the name over its figure (AreaChartCard), with the raw
	// figure as `count` so "+N More" shows the sum of the outcomes it hides.
	const legend = useMemo(
		() => [
			{
				key: 'processed',
				color: PROCESSED_COLOR,
				text: __( 'Logged' ),
				value: formatNumberShort( analytics.processed_requests || 0 ),
				count: analytics.processed_requests || 0,
			},
			{
				key: 'challenged',
				color: CHALLENGED_COLOR,
				text: __( 'Challenged' ),
				value: formatNumberShort( analytics.challenged || 0 ),
				count: analytics.challenged || 0,
			},
			{
				key: 'blocked',
				color: BLOCKED_COLOR,
				text: __( 'Blocked' ),
				value: formatNumberShort( analytics.blocked || 0 ),
				count: analytics.blocked || 0,
			},
			{
				key: 'rate_limited',
				color: RATE_LIMITED_COLOR,
				text: __( 'Rate limited' ),
				value: formatNumberShort( analytics.rate_limited || 0 ),
				count: analytics.rate_limited || 0,
			},
		],
		[
			analytics.processed_requests,
			analytics.challenged,
			analytics.blocked,
			analytics.rate_limited,
		]
	);

	return {
		legend,
		trendAreaChartData,
		colorByLabel: COLOR_BY_LABEL,
		hasTrendData,
	};
};
