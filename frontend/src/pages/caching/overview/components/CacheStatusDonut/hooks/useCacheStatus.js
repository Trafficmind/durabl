import { useMemo } from '@wordpress/element';
import { cacheStatusLabel } from 'lib/mappings';
import { formatBytes, formatNumberShort } from 'lib/utils';
import { useCachePerformanceQuery } from '../../../hooks/useCacheOverviewApi';
import { dataUnavailable } from '../../../hooks/dataUnavailable';
import { STATUS_COLORS, STATUS_ORDER } from '../../../tokens';

/**
 * Cache-status donut: requests (or transferred bytes, per the Key Metrics
 * view-mode tabs) grouped by cache status, ordered and coloured by the fixed
 * Figma status palette. Also exposes the largest slice for the centre label.
 * @param period
 * @param viewMode 'requests' | 'transfer'
 */
export const useCacheStatus = ( period, viewMode = 'requests' ) => {
	const query = useCachePerformanceQuery( { period } );

	const rows = useMemo(
		() => query.data?.data?.cache_status ?? [],
		[ query.data ]
	);

	const view = useMemo( () => {
		const isTransfer = viewMode === 'transfer';
		const format = isTransfer ? formatBytes : formatNumberShort;
		const counts = {};
		rows.forEach( ( item ) => {
			const key = item.label || 'none';
			const metric = isTransfer ? item.size : item.count;
			counts[ key ] = ( counts[ key ] || 0 ) + ( metric || 0 );
		} );

		const totalCount = Object.values( counts ).reduce(
			( sum, n ) => sum + n,
			0
		);

		const items = STATUS_ORDER.filter( ( key ) => counts[ key ] > 0 ).map(
			( key ) => ( {
				key,
				name: cacheStatusLabel( key ),
				value: counts[ key ],
				valueText: format( counts[ key ] ),
				percentText: totalCount
					? `${ ( ( counts[ key ] / totalCount ) * 100 ).toFixed(
							1
					  ) }%`
					: '',
				color: STATUS_COLORS[ key ],
			} )
		);

		const top = items.reduce(
			( best, cur ) => ( cur.value > ( best?.value ?? -1 ) ? cur : best ),
			null
		);

		return { items, top, isLoading: query.isLoading };
	}, [ rows, viewMode, query.isLoading ] );

	// The verdict rides alongside the memo rather than inside it: it is not
	// derived from the rows, and folding it in would re-run the shaping on
	// every status change.
	return { ...view, unavailable: dataUnavailable( query ) };
};
