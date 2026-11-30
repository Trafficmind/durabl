import { kpiDelta } from 'lib/kpiDelta';

/**
 * Visits or page views card: the window's sum and its sparkline, with the change
 * against the window right before it. A `null` baseline (a period the backend does
 * not compare, or one it has no history for yet) shows no change.
 *
 * @param {Array<{period: string, count: number}>} items     Per-interval counts.
 * @param {number|null}                            prevTotal The same sum a window back.
 * @return {Object} Card fields.
 */
export const summarizeCounts = ( items, prevTotal = null ) => {
	const value = items.reduce( ( sum, item ) => sum + item.count, 0 );

	return {
		value,
		data: items.map( ( item ) => ( {
			period: item.period,
			value: item.count,
		} ) ),
		isLoading: false,
		...kpiDelta( value, prevTotal ),
	};
};

// The buckets that hold a sample; an empty one is `null` locally.
const sampled = ( items ) =>
	Array.isArray( items )
		? items.filter( ( item ) => item.count !== null )
		: [];

// The headline is the mean of the buckets, two or more of them: one point draws
// no curve and says nothing about a period.
const bucketMean = ( items ) =>
	items.length < 2
		? null
		: parseFloat(
				(
					items.reduce( ( sum, item ) => sum + item.count, 0 ) /
					items.length
				).toFixed( 2 )
		  );

/**
 * Page load time card: the mean of the buckets and its sparkline. The change is the
 * same mean over the previous window's series (`prev_items`), folded by the same
 * rule, so both sides of it mean the same thing; a faster page is the gain.
 *
 * With no real series it borrows the visits series' period buckets, with the value
 * zeroed, so MiniChart draws on real dates instead of its generic placeholder
 * points (which have no date, so the tooltip would have to suppress its title).
 *
 * @param {Array} data          The page-load summary: `[{ time_type, items, prev_items }]`.
 * @param {Array} fallbackItems The visits series, `[{ period }]`.
 * @return {Object} Card fields.
 */
export const summarizePageLoad = ( data, fallbackItems = [] ) => {
	const pageLoadData = data.find(
		( item ) => item.time_type === 'Page load'
	);
	const items = sampled( pageLoadData?.items );
	const avg = bucketMean( items );

	if ( null === avg ) {
		return {
			value: 0,
			data: fallbackItems.map( ( item ) => ( {
				period: item.period,
				value: 0,
			} ) ),
			isLoading: false,
		};
	}

	return {
		value: avg,
		data: items.map( ( item ) => ( {
			period: item.period,
			value: item.count,
		} ) ),
		isLoading: false,
		...kpiDelta( avg, bucketMean( sampled( pageLoadData?.prev_items ) ), {
			lowerIsBetter: true,
		} ),
	};
};
