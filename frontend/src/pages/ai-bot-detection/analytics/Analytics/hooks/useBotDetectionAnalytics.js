import { useBotDetectionAnalyticsApi } from '../../hooks/useBotDetectionAnalyticsApi';

/**
 * `period` is owned by the page (`AiBotDetection.jsx`) since its pill now
 * lives in the shared page header, not a tab-local one — this hook just
 * threads it into the data fetch.
 *
 * `unavailable`: both charts read one analytics payload, so they share one
 * verdict — a failed read, or an edge that serves none of the sites yet and has
 * measured nothing (TM-2909), never a zero that reads as "no traffic".
 *
 * @param {Object} root0
 * @param {string} root0.period selected period, e.g. '24h'
 */
export const useBotDetectionAnalytics = ( { period } ) => {
	const { analytics, notProxied, isLoading, isError, error, retry, hasData } =
		useBotDetectionAnalyticsApi( { period } );

	return {
		analytics,
		notProxied,
		isLoading,
		isError,
		error,
		retry,
		hasData,
		unavailable: isError || notProxied,
	};
};
