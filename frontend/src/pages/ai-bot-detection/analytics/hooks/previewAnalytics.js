import {
	previewSeries,
	previewTotal,
	previewDistribution,
} from 'lib/premiumPreview';
import { PREVIEW_COUNTRIES } from 'lib/previewConstants';

// Bot scores bucket 0-100 in tens; real traffic clusters at the clean end, so
// the preview leans that way and tapers into the "likely bot" tail.
const SCORE_BUCKETS = [
	'0-10',
	'10-20',
	'20-30',
	'30-40',
	'40-50',
	'50-60',
	'60-70',
	'70-80',
	'80-90',
	'90-100',
];
const SCORE_SHAPE = [ 4, 7, 12, 19, 28, 24, 17, 11, 6, 3 ];

const COUNTRY_CODES = PREVIEW_COUNTRIES;

// Rotate a label list left by `by`, keeping every label exactly once.
const rotate = ( labels, by ) => [
	...labels.slice( by % labels.length ),
	...labels.slice( 0, by % labels.length ),
];

/**
 * Sample analytics for a locked AI Bot Detection page — the same shape
 * `normalizeAnalytics` produces, so every consumer downstream (MetricsCards,
 * RequestsTrend, ScoreDistribution, BlockedByCountry) derives from it exactly
 * as it would from live data.
 *
 * Only ever rendered behind the blurred upsell overlay; see `lib/premiumPreview`.
 *
 * @param {string} period selected range key (e.g. '24h').
 */
export const buildPreviewAnalytics = ( period ) => {
	// The series are index-zipped by `useRequestsTrend`, so they must
	// share a bucket count — `previewSeries` guarantees that (same period).
	const processedSeries = previewSeries( period, {
		min: 320,
		max: 2400,
		seed: 1,
	} );
	const blockedSeries = previewSeries( period, {
		min: 12,
		max: 180,
		seed: 2,
	} );
	const challengedSeries = previewSeries( period, {
		min: 24,
		max: 310,
		seed: 3,
	} );
	const rateLimitedSeries = previewSeries( period, {
		min: 8,
		max: 120,
		seed: 4,
	} );

	const blockedTotal = previewTotal( blockedSeries );
	const challengedTotal = previewTotal( challengedSeries );
	const rateLimitedTotal = previewTotal( rateLimitedSeries );
	const processedTotal = previewTotal( processedSeries );

	// One distribution per action, as the panel sends them; the country map and
	// Top Countries sum them through `countryRequestTotal()`. `previewDistribution`
	// always decays down its label order, so each action gets the list rotated —
	// same countries, a different ranking, each summing exactly to its own total.
	const byCountry = ( total, rotation ) =>
		Object.fromEntries(
			previewDistribution( rotate( COUNTRY_CODES, rotation ), total ).map(
				( { label, value } ) => [ label, value ]
			)
		);
	const blocked = byCountry( blockedTotal, 0 );
	const challenged = byCountry( challengedTotal, 2 );
	const rateLimited = byCountry( rateLimitedTotal, 3 );
	const logged = byCountry( processedTotal, 4 );

	return {
		processed_requests: processedTotal,
		blocked: blockedTotal,
		challenged: challengedTotal,
		rate_limited: rateLimitedTotal,
		trend_processed: { direction: 'up', percent: 12 },
		trend_blocked: { direction: 'down', percent: 8 },
		trend_challenged: { direction: 'up', percent: 5 },
		trend_rate_limited: { direction: 'down', percent: 3 },
		processed_series: processedSeries,
		blocked_series: blockedSeries,
		challenged_series: challengedSeries,
		rate_limited_series: rateLimitedSeries,
		score_distribution: SCORE_BUCKETS.map( ( bucket, index ) => ( {
			bucket,
			count: SCORE_SHAPE[ index ] * 37,
		} ) ),
		// `total` keeps its legacy meaning — the blocked count — beside the
		// per-action counts `countryRequestTotal()` adds up.
		blocked_by_country: COUNTRY_CODES.map( ( code ) => ( {
			country_code: code,
			total: blocked[ code ],
			blocked: blocked[ code ],
			challenged: challenged[ code ],
			rate_limited: rateLimited[ code ],
			logged: logged[ code ],
		} ) ),
	};
};
