import { useMemo } from '@wordpress/element';
import { formatChartTime } from 'lib/utils';
import { formatCount } from 'lib/format';
import { useBotDetectionAnalyticsApi } from '../../../ai-bot-detection/analytics/hooks/useBotDetectionAnalyticsApi';

const TREND_KEYS = [ 'processed', 'challenged', 'blocked' ];

/**
 * Real AI-bot analytics for the dashboard's Requests Trend card. Obtains the
 * data the same way the AI Bot Detection page does — the shared
 * `useBotDetectionAnalyticsApi` data hook (react-query dedupes it against that
 * page's own query by key) — then shapes it for the card. While loading / on
 * error the shared hook yields an empty analytics payload, so the chart falls
 * back to its own NoData state. While the edge serves none of the sites
 * (`notProxied`, TM-2909) there is nothing measured to draw, so the card says
 * so instead of drawing zeros.
 *
 * @param {Object} root0
 * @param {string} root0.period selected dashboard period, e.g. '24h'
 */
export const useDashboardBotAnalytics = ( { period } ) => {
	const { analytics, notProxied, error } = useBotDetectionAnalyticsApi( {
		period,
	} );

	// Processed / challenged / blocked over time — the row shape the
	// RequestsTrend area chart consumes (mirrors the AI Bot Detection tab).
	const requestsTrend = useMemo(
		() =>
			analytics.processed_series.map( ( item, index ) => ( {
				name: formatChartTime( item.period, period ),
				processed: item.value || 0,
				blocked: analytics.blocked_series[ index ]?.value || 0,
				challenged: analytics.challenged_series[ index ]?.value || 0,
			} ) ),
		[ analytics, period ]
	);

	// Each series summed over the period — the figure under its legend label,
	// and the raw sum "+N More" adds up for the series it hides.
	const { requestsTrendTotals, requestsTrendCounts } = useMemo( () => {
		const totals = {};
		const counts = {};
		for ( const key of TREND_KEYS ) {
			counts[ key ] = requestsTrend.reduce(
				( sum, row ) => sum + row[ key ],
				0
			);
			totals[ key ] = formatCount( counts[ key ] );
		}
		return { requestsTrendTotals: totals, requestsTrendCounts: counts };
	}, [ requestsTrend ] );

	// On failure the chart shows "Data unavailable" rather than the zeros this
	// hook shapes — but only with nothing left to draw: it shows its
	// placeholder only when empty.
	return {
		requestsTrend,
		requestsTrendTotals,
		requestsTrendCounts,
		notProxied,
		unavailable: !! error,
	};
};
