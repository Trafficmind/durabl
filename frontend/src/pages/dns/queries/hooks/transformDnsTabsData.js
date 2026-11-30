import { __ } from 'lib/i18n';
import { formatChartTime } from 'lib/utils';

export const transformDnsTabsData = ( data, period ) => {
	if ( ! Array.isArray( data ) || data.length === 0 ) {
		return [];
	}

	const pointsByPeriod = {};
	data.forEach( ( entry ) => {
		const refererKey = Object.keys( entry ).find(
			( k ) => typeof entry[ k ] === 'string' && k !== 'period'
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
			pointsByPeriod[ p ] = pointsByPeriod[ p ] || {
				timestamp: p,
				sortTime: new Date( p ).getTime(),
			};
			pointsByPeriod[ p ][ seriesName ] =
				( pointsByPeriod[ p ][ seriesName ] || 0 ) +
				Number( item.count ?? 0 );
		} );
	} );

	return Object.values( pointsByPeriod )
		.map( ( point ) => ( {
			name: formatChartTime( point.timestamp, period ),
			timestamp: point.timestamp,
			sortTime: point.sortTime,
			...point,
		} ) )
		.sort( ( a, b ) => a.sortTime - b.sortTime );
};
