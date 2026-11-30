import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getVpnPromoCodes, revealVpnPromoCode } from '@api';
import { ErrorKind, errorKind } from 'lib/apiError';
import { queryKeys } from 'lib/queryKeys';

import {
	accessStateOrThrow,
	isAccessState,
	refetchIntervalFor,
} from '../promoCodeAccess';

/**
 * The installation's codes. Reading them registers the site's key first when
 * it needs registering; a key that cannot be used yet comes back as an access
 * state, which is kept as the query's data (`accessStateOrThrow`), so the
 * offer draws it, the page's error banner never sees it and a re-read in
 * flight leaves it on screen. The pending one is read again every 30 seconds.
 * Every other failure stays the query's error.
 */
export const useVpnPromoCodesQuery = () =>
	useQuery( {
		queryKey: queryKeys.vpnPromoCodes(),
		queryFn: () => getVpnPromoCodes().catch( accessStateOrThrow ),
		refetchInterval: ( query ) => refetchIntervalFor( query.state ),
	} );

/**
 * Reveals one code. The answer replaces the code in the list at once and the
 * list is read again for its totals; a 404 means the list is stale, so it is
 * read again too. An access state (the key handed back or refused) is read
 * again without a toast, so the offer shows that state instead.
 */
export const useRevealVpnPromoCodeMutation = () => {
	const qc = useQueryClient();
	const reload = () =>
		qc.invalidateQueries( { queryKey: queryKeys.vpnPromoCodes() } );

	return useMutation( {
		mutationFn: ( id ) => revealVpnPromoCode( id ),
		onSuccess: ( code ) => {
			qc.setQueryData( queryKeys.vpnPromoCodes(), ( current ) =>
				current
					? {
							...current,
							codes: current.codes.map( ( entry ) =>
								entry.id === code.id ? code : entry
							),
					  }
					: current
			);
			reload();
		},
		onError: ( error ) => {
			if (
				ErrorKind.NOT_FOUND === errorKind( error ) ||
				isAccessState( error )
			) {
				reload();
			}
		},
		meta: { skipErrorToast: isAccessState },
	} );
};
