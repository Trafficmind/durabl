import { formatChartTime } from 'lib/utils';

export const transformCacheData = ( data, period ) => {
	if (
		! data ||
		typeof data !== 'object' ||
		Object.keys( data ).length === 0
	) {
		return [];
	}

	const pointsByPeriod = {};

	Object.entries( data ).forEach( ( [ seriesKey, seriesData ] ) => {
		if ( ! seriesData?.data?.length ) {
			return;
		}

		const { data: items } = seriesData;

		items.forEach( ( item ) => {
			const timestamp = item.period;
			if ( ! timestamp ) {
				return;
			}

			pointsByPeriod[ timestamp ] = pointsByPeriod[ timestamp ] || {
				timestamp,
				sortTime: new Date( timestamp ).getTime(),
			};

			pointsByPeriod[ timestamp ][ seriesKey ] =
				( pointsByPeriod[ timestamp ][ seriesKey ] || 0 ) +
				Number( item.value ?? 0 );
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

export const formatBytesUnit = ( bytes ) => {
	if ( bytes >= 1024 ** 3 ) {
		return { unit: 'GB', factor: 1024 ** 3 };
	}
	if ( bytes >= 1024 ** 2 ) {
		return { unit: 'MB', factor: 1024 ** 2 };
	}
	if ( bytes >= 1024 ) {
		return { unit: 'KB', factor: 1024 };
	}
	return { unit: 'B', factor: 1 };
};
