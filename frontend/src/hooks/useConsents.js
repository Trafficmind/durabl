import { useQuery } from '@tanstack/react-query';
import { getConsents } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * Every consent with its record (`GET /consent`), shared by Settings → General's
 * Privacy and data card and the screens that say a check waits for a consent
 * (Login Security's Brute Force Protection card). One query key, so a switch on
 * Privacy and data updates every reader.
 *
 * The route is network-scoped: mount a reader only on a screen the network
 * administrator alone is served, or the read earns a 403.
 *
 * @param {Object} [options] Extra react-query options merged over the defaults.
 */
export const useConsentsQuery = ( options = {} ) =>
	useQuery( {
		queryKey: queryKeys.customerAgreements(),
		queryFn: getConsents,
		...options,
	} );
