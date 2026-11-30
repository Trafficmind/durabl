import { useMemo } from '@wordpress/element';
import { useDnsQueryStatisticsQuery } from '../../../hooks/useDnsQueriesApi';
import { buildDnsKeyMetrics } from './dnsKeyMetrics';

export const useDnsKeyMetrics = ( { period, isInitialized } ) => {
	const { data } = useDnsQueryStatisticsQuery( {
		period,
		isInitialized,
	} );

	return useMemo( () => buildDnsKeyMetrics( data ), [ data ] );
};
