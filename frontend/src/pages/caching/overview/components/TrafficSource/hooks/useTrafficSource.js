import { useMemo } from '@wordpress/element';
import { cacheStatusLabel } from 'lib/mappings';
import { useCacheContentTypeQuery } from '../../../hooks/useCacheOverviewApi';
import { dataUnavailable } from '../../../hooks/dataUnavailable';
import { STATUS_COLORS, TRAFFIC_STATUS_ORDER } from '../../../tokens';
import { shortContentType } from '../../../contentTypes';
import { normalizeContentTypeStatistics } from './normalizeContentTypeStatistics';

/**
 * Traffic source: one bar per content type, sized by total requests and
 * coloured by that content type's dominant cache status.
 * @param period
 */
export const useTrafficSource = ( period ) => {
	const query = useCacheContentTypeQuery( { period } );
	const rawData = useMemo(
		() => normalizeContentTypeStatistics( query.data?.data ),
		[ query.data ]
	);

	const view = useMemo( () => {
		const byContentType = {};
		const statusesPresent = new Set();

		rawData.forEach( ( item ) => {
			const ct = item.content_type || 'other';
			const st = item.system_type;
			const total = Number( item.total ) || 0;
			byContentType[ ct ] = byContentType[ ct ] || {
				total: 0,
				perStatus: {},
			};
			byContentType[ ct ].total += total;
			if ( st ) {
				byContentType[ ct ].perStatus[ st ] =
					( byContentType[ ct ].perStatus[ st ] || 0 ) + total;
				statusesPresent.add( st );
			}
		} );

		// Filter to content types that actually carried requests — like the
		// sibling cache-status donut's `counts[key] > 0` filter — so a content
		// type present in the payload only at 0 doesn't count as data and
		// doesn't render as an invisible zero-height bar.
		const bars = Object.entries( byContentType )
			.filter( ( [ , { total } ] ) => total > 0 )
			.map( ( [ name, { total, perStatus } ] ) => {
				const dominant = Object.keys( perStatus ).reduce(
					( best, cur ) =>
						perStatus[ cur ] > ( perStatus[ best ] ?? -1 )
							? cur
							: best,
					null
				);
				return {
					name: shortContentType( name ),
					value: total,
					color: STATUS_COLORS[ dominant ] || STATUS_COLORS.proxy,
				};
			} );

		// With no data at all there's nothing present to filter down to — fall
		// back to the full fixed status set by name (unlike a dynamic top-N
		// breakdown, every cache-status category is always known).
		const legend =
			statusesPresent.size > 0
				? TRAFFIC_STATUS_ORDER.filter( ( key ) =>
						statusesPresent.has( key )
				  ).map( ( key ) => ( {
						key,
						color: STATUS_COLORS[ key ],
						text: cacheStatusLabel( key ),
				  } ) )
				: TRAFFIC_STATUS_ORDER.map( ( key ) => ( {
						key,
						color: STATUS_COLORS[ key ],
						text: cacheStatusLabel( key ),
				  } ) );

		return { bars, legend, isLoading: query.isLoading };
	}, [ rawData, query.isLoading ] );

	// The verdict rides alongside the memo rather than inside it: it is not
	// derived from the rows, and folding it in would re-run the shaping on
	// every status change.
	return { ...view, unavailable: dataUnavailable( query ) };
};
