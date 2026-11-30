import { useMemo } from '@wordpress/element';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';

/**
 * Pairs of adjacent score buckets as one: `{ name: 'from-to', count }`. An odd
 * last bucket stands alone. A bucket label that is not `from-to` keeps its own
 * name.
 *
 * @param {Array} buckets `{ bucket: '0-10', count }[]`, in order.
 * @return {Array} `{ name, count }[]`.
 */
export const mergeScoreBuckets = ( buckets = [] ) => {
	const rows = [];
	for ( let i = 0; i < buckets.length; i += 2 ) {
		const first = buckets[ i ];
		const second = buckets[ i + 1 ];
		const from = String( first.bucket ?? i ).split( '-' )[ 0 ];
		const to = String( ( second ?? first ).bucket ?? i )
			.split( '-' )
			.pop();
		rows.push( {
			name:
				from === to ? String( first.bucket ?? i ) : `${ from }-${ to }`,
			count: ( first.count || 0 ) + ( second?.count || 0 ),
		} );
	}
	return rows;
};

/**
 * @param root0
 * @param root0.analytics
 */
export const useScoreDistribution = ( { analytics } ) => {
	// The API buckets scores in tens; the chart shows them in twenties (Figma),
	// so each pair is summed under the range it covers: 0-10 + 10-20 → 0-20.
	const scoreDistributionData = useMemo(
		() => mergeScoreBuckets( analytics.score_distribution ),
		[ analytics.score_distribution ]
	);

	const hasScoreDistributionData = hasNonZeroValue( scoreDistributionData, [
		'count',
	] );

	return { scoreDistributionData, hasScoreDistributionData };
};
