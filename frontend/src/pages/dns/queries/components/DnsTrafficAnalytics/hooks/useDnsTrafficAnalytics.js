import { useMemo } from '@wordpress/element';
import useMediaQuery from 'lib/useMediaQuery';
import { DNS_QUERIES_TABS } from '../../../constants';
import { evenAxisTicks } from '../../../chartConfig';
import { deriveChart } from './dnsTrafficChart';
import { useDnsQueryBreakdownQuery } from '../../../hooks/useDnsQueriesApi';
import { transformDnsTabsData } from '../../../hooks/transformDnsTabsData';

// Time labels along the X axis: seven fit the desktop plot; below 768px they
// run into each other, four still fit at 375px.
const X_TICKS = 7;
const X_TICKS_NARROW = 4;

export const useDnsTrafficAnalytics = ( { type, period, isInitialized } ) => {
	const options = useMemo(
		() =>
			DNS_QUERIES_TABS.map( ( tab ) => ( {
				value: tab.type,
				label: tab.title,
			} ) ),
		[]
	);

	const xTickCount = useMediaQuery( 'md' ) ? X_TICKS : X_TICKS_NARROW;

	const { data: breakdown, isError } = useDnsQueryBreakdownQuery( {
		type,
		period,
		isInitialized,
	} );

	const liveChart = useMemo( () => {
		const rows = Array.isArray( breakdown ) ? breakdown : [];
		const data = transformDnsTabsData( rows, period );
		const seriesKeys = data.length
			? Object.keys( data[ 0 ] ).filter(
					( key ) =>
						! [ 'name', 'timestamp', 'sortTime' ].includes( key )
			  )
			: [];
		return deriveChart(
			data,
			seriesKeys,
			evenAxisTicks( data, xTickCount )
		);
	}, [ breakdown, period, xTickCount ] );

	return { options, ...liveChart, unavailable: isError };
};
