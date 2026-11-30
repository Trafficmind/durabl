import dayjs from 'dayjs';
import { formatChartTime } from 'lib/utils';
import { __ } from 'lib/i18n';

export const transformAllowedMetricForAreaChart = ( raw = [], period ) => {
	if ( ! Array.isArray( raw ) || raw.length === 0 ) {
		return [];
	}

	const seriesByPeriod = {};

	raw.forEach( ( item ) => {
		const label = item?.label || __( 'Unknown' );
		const stats = Array.isArray( item?.stats ) ? item.stats : [];

		stats.forEach( ( stat ) => {
			const p = stat?.period;
			if ( ! p ) {
				return;
			}

			seriesByPeriod[ p ] = seriesByPeriod[ p ] || {};
			seriesByPeriod[ p ][ label ] =
				( seriesByPeriod[ p ][ label ] || 0 ) +
				Number( stat?.value || 0 );
		} );
	} );

	const allSeriesNames = new Set();
	Object.values( seriesByPeriod ).forEach( ( periodData ) => {
		Object.keys( periodData ).forEach( ( key ) =>
			allSeriesNames.add( key )
		);
	} );

	const seriesNames = Array.from( allSeriesNames );

	return Object.entries( seriesByPeriod )
		.map( ( [ periodStr, values ] ) => {
			const date = dayjs( periodStr );
			if ( ! date.isValid() ) {
				return null;
			}
			const entry = {
				name: formatChartTime( periodStr, period ),
				timestamp: periodStr,
				sortTime: date.valueOf(),
			};
			seriesNames.forEach( ( series ) => {
				entry[ series ] = values[ series ] || 0;
			} );
			return entry;
		} )
		.filter( Boolean )
		.sort( ( a, b ) => a.sortTime - b.sortTime );
};
