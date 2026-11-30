import { useQuery } from '@tanstack/react-query';
import { getVolumeByCountry } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * Visits per country, the Top Countries metric: every country, not a top-N,
 * so a consumer can fold the rest into "Other". Consumers reading the same
 * period share one cache entry; the key carries every request param, so it
 * never shares one with a read of another metric or a `limit`.
 * @param root0
 * @param root0.period selected range key (e.g. '24h')
 */
export const useVisitsByCountryQuery = ( { period } ) =>
	useQuery( {
		queryKey: queryKeys.volumeByCountry( { period, metric: 'visits' } ),
		queryFn: () => getVolumeByCountry( { period, metric: 'visits' } ),
	} );
