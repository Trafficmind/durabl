import { __, sprintf } from 'lib/i18n';
import { formatNumberShort } from 'lib/utils';
import { browserLabel } from 'lib/mappings';
import { kpiDelta } from 'lib/kpiDelta';
import { bucketTotal } from '../../../trafficShare';

// Sparkline series for a KPI card: the over-time `{period, value}` points from
// a threats-top bucket's `data` array. Missing/empty data yields an empty
// series, which the card renders as a flat sparkline.
const toSeries = ( bucket ) =>
	Array.isArray( bucket?.data )
		? bucket.data.map( ( point ) => ( {
				period: point?.period,
				value: point?.value ?? 0,
		  } ) )
		: [];

// A tile's change against the window of the same length right before it. The
// backend sends `prev_total: null` where it has no such window (a period it does
// not compare, a failed read of it, or a panel that does not send it), which
// reads as no change at all, never as zero. A
// country's or a browser's baseline is that same label's count a window back,
// whatever led then. Threats and blocked requests are counts of attacks, so a
// fall in them is the gain (`lowerIsBetter`); the arrow still follows the change.
const change = ( bucket, options ) =>
	kpiDelta( bucketTotal( bucket ), bucket?.prev_total ?? null, options );

const FEWER_IS_BETTER = { lowerIsBetter: true };

/**
 * Security Events KPI row view-model. Shapes the shared threats-top statistic
 * into the four KPI cards: Threats counts blocked and challenged requests,
 * Blocked only the refused ones, and the top country and browser are the
 * leaders of the window. Each shows its change against the previous period.
 *
 * @param {Object|undefined} res The threats-top answer.
 * @return {{threats: Object, country: Object, browser: Object, blocked: Object}} Card fields.
 */
export const buildSecurityKpis = ( res ) => {
	const countBucket = res?.count;
	const blockedBucket = res?.blocked;
	const count = countBucket?.total ?? 0;
	const blockedCount = bucketTotal( blockedBucket );
	const lastMonth = countBucket?.last_month_total ?? 0;
	const country = res?.country;
	const browser = res?.browser;
	const hasData = count > 0;

	return {
		threats: {
			value: formatNumberShort( count ),
			descriptor: sprintf(
				// translators: %s: threats detected in the last month
				__( '%s detected this month' ),
				formatNumberShort( lastMonth )
			),
			...change( countBucket, FEWER_IS_BETTER ),
			series: toSeries( countBucket ),
		},
		country: {
			code: country?.label ?? '',
			value: hasData ? ( country?.label ?? 'N/A' ).toUpperCase() : 'N/A',
			...change( country ),
			series: toSeries( country ),
		},
		browser: {
			value: hasData && browser ? browserLabel( browser.label ) : 'N/A',
			// Raw token for the brand-logo lookup (falls back to a globe).
			iconKey: hasData && browser ? browser.label : '',
			...change( browser ),
			series: toSeries( browser ),
		},
		blocked:
			null === blockedCount
				? {
						// A panel without the bucket: unknown, not zero blocked.
						value: '–',
						descriptor: __( 'Not available' ),
						series: [],
				  }
				: {
						value: formatNumberShort( blockedCount ),
						...change( blockedBucket, FEWER_IS_BETTER ),
						descriptor: sprintf(
							// translators: %s: number of blocked requests
							__( '%s blocked requests' ),
							formatNumberShort( blockedCount )
						),
						series: toSeries( blockedBucket ),
				  },
	};
};
