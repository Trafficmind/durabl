import {
	previewSeries,
	previewDistribution,
	previewTotal,
} from 'lib/premiumPreview';
import { PREVIEW_COUNTRIES } from 'lib/previewConstants';
import { STATUS_ORDER } from '../tokens';

/**
 * Sample payloads for a locked Caching Overview — one per query in
 * `useCacheOverviewApi`. Between them they light up all six cards (Key
 * Metrics, Cache Status donut, Activity Overview, Cached Requests Breakdown,
 * Dynamic Cache Timeline, Traffic Source).
 *
 * Only ever rendered behind the blurred upsell overlay; see `lib/premiumPreview`.
 */

// Every breakdown dimension the performance payload carries, as
// `label → share weight`. Ordered: `previewDistribution` decays by position,
// so the first label reads as the dominant one.
const DIMENSION_LABELS = {
	// Cache statuses must be the RAW system-type values, or the donut and the
	// traffic-source legend filter them out (they key colours off STATUS_ORDER).
	cache_status: STATUS_ORDER,
	country: PREVIEW_COUNTRIES.slice( 0, 8 ),
	device_type: [ 'desktop', 'mobile', 'tablet', 'bot', 'tv' ],
	edge_status: [ '200', '304', '301', '404', '500' ],
	content_type: [
		'text/html',
		'application/javascript',
		'text/css',
		'image/webp',
		'font/woff2',
	],
	path: [ '/', '/blog', '/products', '/pricing', '/assets/app.js' ],
	host: [ 'cdn.example.com', 'www.example.com', 'api.example.com' ],
};

// Requests-per-bucket the whole preview is scaled from — the dimension rows
// sum to roughly this so the breakdown totals agree with the headline chart.
const REQUESTS_MIN = 240;
const REQUESTS_MAX = 1850;
// Mean bytes per request, so the transfer view reads as plausible page weight.
const BYTES_PER_REQUEST = 18_400;

/**
 * `{ period, label, count, size }` rows: every label present in every bucket,
 * which is what the Activity Overview chart pivots on (it groups by `period`
 * and needs each series to span the axis) and what the Breakdown lists sum
 * over (they ignore `period` entirely).
 *
 * @param {string}        period
 * @param {Array<string>} labels
 * @param {number}        seed   decorrelates one dimension from the next.
 */
const previewDimensionRows = ( period, labels, seed ) => {
	const buckets = previewSeries( period, {
		min: REQUESTS_MIN,
		max: REQUESTS_MAX,
		seed,
	} );
	return buckets.flatMap( ( bucket ) =>
		previewDistribution( labels, bucket.value ).map(
			( { label, value } ) => ( {
				period: bucket.period,
				label,
				count: value,
				size: value * BYTES_PER_REQUEST,
			} )
		)
	);
};

/**
 * `getCachePerformanceStatistics` envelope — the `total` cached/uncached split
 * plus every breakdown dimension.
 *
 * @param {string} period
 */
export const buildPreviewCachePerformance = ( period ) => {
	const requests = previewSeries( period, {
		min: REQUESTS_MIN,
		max: REQUESTS_MAX,
		seed: 1,
	} );

	return {
		data: {
			// ~72% cache hit rate — a good-but-not-suspicious headline.
			total: requests.map( ( point ) => {
				const cached = Math.round( point.value * 0.72 );
				const uncached = point.value - cached;
				return {
					period: point.period,
					cached,
					uncached,
					cached_bytes: cached * BYTES_PER_REQUEST,
					uncached_bytes: uncached * BYTES_PER_REQUEST,
				};
			} ),
			...Object.fromEntries(
				Object.entries( DIMENSION_LABELS ).map(
					( [ dimension, labels ], index ) => [
						dimension,
						previewDimensionRows( period, labels, index + 2 ),
					]
				)
			),
		},
	};
};

/**
 * `getContentTypeCacheStatistics` envelope — one row per content-type ×
 * cache-status pair, which is what the Traffic Source bars aggregate.
 *
 * @param {string} period
 */
export const buildPreviewCacheContentType = ( period ) => {
	const buckets = previewSeries( period, {
		min: REQUESTS_MIN,
		max: REQUESTS_MAX,
		seed: 9,
	} );
	const perType = previewDistribution(
		DIMENSION_LABELS.content_type,
		previewTotal( buckets )
	);

	return {
		data: perType.flatMap( ( { label, value } ) =>
			previewDistribution( STATUS_ORDER, value ).map( ( status ) => ( {
				content_type: label,
				system_type: status.label,
				total: status.value,
			} ) )
		),
	};
};

/**
 * `getDynamicCacheStatistics` envelope — `{ period, total }` over the selected
 * period.
 *
 * @param {string} period selected range key
 */
export const buildPreviewCacheDynamic = ( period ) => ( {
	data: previewSeries( period, { min: 4200, max: 21_000, seed: 11 } ).map(
		( point ) => ( { period: point.period, total: point.value } )
	),
} );
