import { useQuery } from '@tanstack/react-query';
import { useMemo } from '@wordpress/element';
import { getDomainBotDetectionAnalytics } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { usePageGate } from 'hooks/useFeatureGate';
import { buildPreviewAnalytics } from './previewAnalytics';

const ARRAY_FIELDS = [
	'processed_series',
	'blocked_series',
	'challenged_series',
	'rate_limited_series',
	'score_distribution',
	'blocked_by_country',
];

export const buildEmptyAnalytics = () => ( {
	processed_requests: 0,
	blocked: 0,
	challenged: 0,
	rate_limited: 0,
	// Vs-previous-period trend for each metric card, shaped
	// `{ direction: 'up'|'down'|'same', percent: number }` as the platform
	// sends it (a percent with two decimals, which TrendBadge rounds). Null
	// until an answer arrives and on a not-proxied one; TrendBadge then draws
	// nothing.
	trend_processed: null,
	trend_blocked: null,
	trend_challenged: null,
	trend_rate_limited: null,
	processed_series: [],
	blocked_series: [],
	challenged_series: [],
	rate_limited_series: [],
	score_distribution: [],
	blocked_by_country: [],
} );

// Mirrors `AiBotDetectionService::EDGE_NOT_PROXIED`: the zone is bound and the
// edge serves none of the sites yet, so it has measured nothing (TM-2909).
const EDGE_NOT_PROXIED = 'not_proxied';

const normalizeAnalytics = ( raw ) => {
	const merged = { ...buildEmptyAnalytics(), ...( raw || {} ) };
	ARRAY_FIELDS.forEach( ( field ) => {
		if ( ! Array.isArray( merged[ field ] ) ) {
			merged[ field ] = [];
		}
	} );
	return merged;
};

export const useBotDetectionAnalyticsApi = ( { period } ) => {
	// Locked: the query never runs, so show sample analytics behind the
	// upsell overlay rather than an all-zero page (see `lib/premiumPreview`).
	const { enabled, preview } = usePageGate( 'aiBotDetection' );
	const query = useQuery( {
		queryKey: queryKeys.botDetectionAnalytics( { period } ),
		queryFn: () => getDomainBotDetectionAnalytics( { period } ),
		// `getDomainBotDetectionAnalytics` wraps the body in `{ data }`, the
		// `edge_state` answer included.
		select: ( response ) =>
			response?.data?.edge_state === EDGE_NOT_PROXIED
				? { ...buildEmptyAnalytics(), notProxied: true }
				: normalizeAnalytics( response?.data ),
		enabled,
	} );

	// Memoised: the fixture builds fresh arrays, and every consumer memoises
	// off `analytics.*_series` identity — rebuilding each render would rerun
	// all of them (and remount the charts) on every parent update.
	const previewAnalytics = useMemo(
		() => ( preview ? buildPreviewAnalytics( period ) : null ),
		[ preview, period ]
	);

	const analytics = previewAnalytics ?? query.data ?? buildEmptyAnalytics();

	return {
		analytics,
		// The edge has measured nothing yet — not "no traffic", which the zeros
		// would say. Never on the locked sample.
		notProxied: ! previewAnalytics && true === query.data?.notProxied,
		isError: query.isError,
		// Something real (or the locked sample) is drawn: a failed refetch keeps
		// the last good answer, so an error alone does not mean an empty card.
		// The not-proxied answer is an empty payload, not data, so the cards
		// drop their controls as they do for an unavailable read.
		hasData:
			Boolean( previewAnalytics ) ||
			( undefined !== query.data && true !== query.data.notProxied ),
		isLoading: query.isLoading,
		error: query.error,
		retry: query.refetch,
	};
};
