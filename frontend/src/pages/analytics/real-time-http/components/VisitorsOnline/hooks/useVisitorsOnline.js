import { useMemo } from '@wordpress/element';
import { ONLINE_CHART_POINTS } from 'lib/onlineChart';
import { useDomainOnlineWidgetApi } from '../../../hooks/useRealTimeHttpApi';

// A fully-padded flat sparkline (not `[]`) — so SimpleColumnGraphic renders
// invisible zero-height bars instead of falling back to its own "No data
// available" text crammed next to the headline value.
const EMPTY_BARS = Array( ONLINE_CHART_POINTS )
	.fill( 0 )
	.map( ( _, index ) => ( { name: `pad-${ index }`, value: 0 } ) );

const EMPTY = { onlineNow: '0', bars: EMPTY_BARS, pages: [] };

/**
 * Visitors Online card view-model. Reuses the shared `traffic:online` data
 * hook: total → headline (distinct visitors, last 5 minutes), chart →
 * sparkline (requests per minute), list → Most Active Pages.
 * @param {Object}  root0
 * @param {boolean} root0.isInitialized
 */
export const useVisitorsOnline = ( { isInitialized = true } = {} ) => {
	const { data, isLoading, unavailable } = useDomainOnlineWidgetApi( {
		isInitialized,
	} );

	const shaped = useMemo( () => {
		if ( ! data || typeof data !== 'object' ) {
			return EMPTY;
		}

		const chart =
			data.chart && typeof data.chart === 'object' ? data.chart : {};
		const recent = Object.keys( chart )
			.sort()
			.slice( -ONLINE_CHART_POINTS )
			.map( ( time ) => ( {
				name: time,
				value: Number( chart[ time ] ?? 0 ),
			} ) );
		// Left-pad to a constant bar count (10px + 6px gap → a 122px block) so
		// the sparkline keeps its width on a short payload.
		const bars = [
			...Array( Math.max( 0, ONLINE_CHART_POINTS - recent.length ) )
				.fill( 0 )
				.map( ( _, index ) => ( {
					name: `pad-${ index }`,
					value: 0,
				} ) ),
			...recent,
		];

		const list = Array.isArray( data.list ) ? data.list : [];

		return {
			onlineNow: Number( data.total ?? 0 ).toLocaleString(),
			bars,
			pages: list.map( ( item ) => ( {
				path: item.label,
				views: item.total,
			} ) ),
		};
	}, [ data ] );

	return { ...shaped, isLoading, unavailable };
};
