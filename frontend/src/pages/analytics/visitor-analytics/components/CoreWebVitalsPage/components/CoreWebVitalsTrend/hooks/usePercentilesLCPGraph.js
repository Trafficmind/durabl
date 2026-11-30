import { __ } from 'lib/i18n';
import { useMemo } from '@wordpress/element';
import { formatChartTime } from 'lib/utils';
import useMediaQuery from 'lib/useMediaQuery';
import { usePercentilesLCPGraphApi } from '../../../../../hooks/useVisitorAnalyticsApi';

const transformCacheData = ( data, period ) => {
	if ( ! Array.isArray( data ) || data.length === 0 ) {
		return [];
	}

	const pointsByPeriod = {};

	data.forEach( ( entry ) => {
		const refererKey = Object.keys( entry ).find(
			( key ) => typeof entry[ key ] === 'string' && key !== 'period'
		);

		if ( ! refererKey ) {
			return;
		}

		const seriesName = entry[ refererKey ] || __( 'Unknown' );

		const items = entry.items;

		if ( ! Array.isArray( items ) || items.length === 0 ) {
			return;
		}

		items.forEach( ( item ) => {
			const p = item.period;
			if ( ! p ) {
				return;
			}
			const normalizedCount = Math.max( 0, Number( item.count ?? 0 ) );

			pointsByPeriod[ p ] = pointsByPeriod[ p ] || {
				timestamp: p,
				sortTime: new Date( p ).getTime(),
			};

			pointsByPeriod[ p ][ seriesName ] =
				( pointsByPeriod[ p ][ seriesName ] || 0 ) + normalizedCount;
		} );
	} );

	return Object.values( pointsByPeriod )
		.map( ( point ) => {
			return {
				name: formatChartTime( point.timestamp, period ),
				timestamp: point.timestamp,
				sortTime: point.sortTime,
				...point,
			};
		} )
		.sort( ( a, b ) => a.sortTime - b.sortTime );
};

export const usePercentilesLCPGraph = ( { period, isInitialized = false } ) => {
	const isLgUp = useMediaQuery( 'lg' );

	const {
		data: rawData,
		isLoading,
		unavailable,
	} = usePercentilesLCPGraphApi( {
		period,
		isInitialized,
	} );

	const processedData = useMemo( () => {
		if ( ! Array.isArray( rawData ) || ! rawData.length ) {
			return [];
		}

		return rawData
			.filter( ( item ) => item && typeof item === 'object' )
			.map( ( item ) => {
				let countItems = 0;
				const totalCount =
					item.items?.length > 0
						? item.items.reduce( ( sum, i ) => {
								if ( i.count > 0 ) {
									countItems++;
									return sum + i.count;
								}
								return sum;
						  }, 0 )
						: 0;

				return {
					...item,
					total_count: countItems > 0 ? totalCount / countItems : 0,
				};
			} );
	}, [ rawData ] );

	const dataForGraphic = transformCacheData( processedData, period );

	const seriesKeys =
		dataForGraphic.length > 0
			? Object.keys( dataForGraphic[ 0 ] ).filter(
					( k ) =>
						k !== 'name' && k !== 'timestamp' && k !== 'sortTime'
			  )
			: [];

	return {
		unavailable,
		isLoading,
		processedData,
		dataForGraphic,
		seriesKeys,
		isLgUp,
	};
};
