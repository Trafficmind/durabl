import { useMutation, useQueryClient } from '@tanstack/react-query';
import { updateConsent } from '@api';
import { useConsentsQuery } from 'hooks/useConsents';
import { queryKeys } from 'lib/queryKeys';

// The read is shared with the screens that point here for a missing consent
// (`hooks/useConsents`); this module stays the card's one import surface.
export const useCustomerAgreementsQuery = () => useConsentsQuery();

export const useUpdateCustomerAgreementMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: ( { agreement, granted } ) =>
			updateConsent( agreement, granted ),
		onMutate: async ( { agreement, granted } ) => {
			const queryKey = queryKeys.customerAgreements();

			await qc.cancelQueries( { queryKey } );
			const previous = qc.getQueryData( queryKey );

			qc.setQueryData( queryKey, ( current ) => ( {
				...( current ?? {} ),
				[ agreement ]: {
					...( current?.[ agreement ] ?? {} ),
					granted,
				},
			} ) );

			return { previous, hadPrevious: undefined !== previous };
		},
		onError: ( err, variables, context ) => {
			if ( context?.hadPrevious ) {
				qc.setQueryData(
					queryKeys.customerAgreements(),
					context.previous
				);
				return;
			}

			qc.removeQueries( {
				queryKey: queryKeys.customerAgreements(),
				exact: true,
			} );
		},
		// No onSettled invalidation of the consents: consent is a boolean the
		// server stores verbatim, so the optimistic update already matches the
		// saved state. The IP reputation switch also starts or stops the layer
		// whose state its row shows, so that read is refreshed.
		onSuccess: ( data, { agreement } ) => {
			if ( 'ip_blacklist' === agreement ) {
				qc.invalidateQueries( {
					queryKey: queryKeys.firewallStatus(),
				} );
			}
		},
	} );
};

// The data-collection flag is shared with Visitor Analytics' Visitor Sessions header, so
// its query and mutation live in a shared data hook rather than under this page. Re-exported
// here so this module stays the one import surface for the card's hooks.
export {
	useMetricStatusQuery,
	useUpdateMetricStatusMutation,
} from 'hooks/useMetricStatus';

// The IP reputation row shows the layer's state from the firewall status, the same
// read the Dashboard score uses.
export { useFirewallStatusQuery } from 'hooks/useFirewallStatus';
