import { useMemo } from '@wordpress/element';
import { useCacheDynamicQuery } from '../../../hooks/useCacheOverviewApi';
import { dataUnavailable } from '../../../hooks/dataUnavailable';
import { formatAxisTime, uniqueAxisNames } from '../../../formatAxis';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';

const SERIES_NAME = 'Requests';

const transform = ( data, period ) => {
	if ( ! Array.isArray( data ) || data.length === 0 ) {
		return [];
	}

	const byPeriod = {};
	data.forEach( ( entry ) => {
		if ( ! entry.period ) {
			return;
		}
		byPeriod[ entry.period ] = byPeriod[ entry.period ] || {
			timestamp: entry.period,
			sortTime: new Date( entry.period ).getTime(),
		};
		byPeriod[ entry.period ][ SERIES_NAME ] =
			( byPeriod[ entry.period ][ SERIES_NAME ] || 0 ) +
			Number( entry.total ?? 0 );
	} );

	return uniqueAxisNames(
		Object.values( byPeriod )
			.map( ( point ) => ( {
				name: formatAxisTime( point.timestamp, period ),
				...point,
			} ) )
			.sort( ( a, b ) => a.sortTime - b.sortTime )
	);
};

/**
 * Dynamic-cache timeline: total dynamic (proxy) requests over the selected
 * period as a single blue area series.
 *
 * @param {string} period selected range key
 */
export const useDynamicCacheTimeline = ( period ) => {
	const query = useCacheDynamicQuery( { period } );
	const rawData = useMemo( () => query.data?.data ?? [], [ query.data ] );

	const data = useMemo( () => {
		const points = transform( rawData, period );
		const hasData = hasNonZeroValue( points, [ SERIES_NAME ] );
		return hasData ? points : [];
	}, [ rawData, period ] );

	return {
		data,
		seriesName: SERIES_NAME,
		isLoading: query.isLoading,
		unavailable: dataUnavailable( query ),
	};
};
