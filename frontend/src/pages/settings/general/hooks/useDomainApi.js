import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useEffect } from '@wordpress/element';
import {
	refreshDomainAssignment,
	unlinkDomainSettings,
	updateDomainSettings,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { invalidateBindingQueries } from 'lib/bindingQueries';
import { __ } from 'lib/i18n';
import { DomainAssignmentStatus } from 'lib/domainAssignmentStatus';

/**
 * Link the domain (`POST /domain-settings`) — variables `{ domain, force? }` —
 * and re-read everything the binding decides (`lib/bindingQueries`). A domain
 * that did not answer the ownership check (`domain_unverified`) is the
 * caller's, which asks whether to add it anyway, so that one failure skips the
 * shared error toast; every other failure takes it.
 */
export const useLinkDomainMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: updateDomainSettings,
		meta: {
			successToast: __( 'Domain linked' ),
			errorToast: __( 'The domain could not be linked to your account' ),
			skipErrorToast: ( error ) => 'domain_unverified' === error?.code,
		},
		onSuccess: () => invalidateBindingQueries( qc ),
	} );
};

/**
 * Unlink the domain (`DELETE /domain-settings`). A refusal the panel answers
 * keeps the binding and comes back with its own sentence, which the shared
 * mutation toast shows; the binding is read again, since a refusal can mean this
 * screen's picture of it is stale. A successful unlink re-reads everything the
 * binding decides (`lib/bindingQueries`): the other Settings tabs stay mounted.
 */
export const useUnlinkDomainMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: unlinkDomainSettings,
		meta: { successToast: __( 'Domain unlinked' ) },
		onError: () => {
			qc.invalidateQueries( { queryKey: queryKeys.domainSettings() } );
			qc.invalidateQueries( {
				queryKey: queryKeys.installationStatus(),
			} );
		},
		onSuccess: () => invalidateBindingQueries( qc ),
	} );
};

/**
 * Re-read the installation status once the domain read contradicts it: the gate
 * is closed (`registered: false`) while the cached status still calls the
 * binding active. Without this the Domain card would wait for the 60 s poll.
 *
 * @param {boolean} stale the two reads disagree
 */
export const useReconcileInstallationStatus = ( stale ) => {
	const qc = useQueryClient();

	useEffect( () => {
		if ( stale ) {
			qc.invalidateQueries( {
				queryKey: queryKeys.installationStatus(),
			} );
		}
	}, [ stale, qc ] );
};

/**
 * Re-check where the domain stands (`POST /domain-settings/assignment`, the
 * Domain menu's "Recheck nameservers"): the backend recomputes the assignment
 * and answers with it and the verdict's date, which are written into the cached
 * status and domain reads — re-reading them would repeat the zone fetch this
 * answer already paid for. Only a status that closed the gate (the panel no
 * longer links the zone) needs both reads again, which then report it. The
 * caller says whether the check ran, so there is no fixed success toast.
 */
export const useRecheckDomainMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: refreshDomainAssignment,
		onSuccess: ( data ) => {
			const assignment =
				data?.domain_assignment_status ??
				DomainAssignmentStatus.CHECKING;
			if ( DomainAssignmentStatus.NOT_REGISTERED === assignment ) {
				qc.invalidateQueries( {
					queryKey: queryKeys.domainSettings(),
				} );
				qc.invalidateQueries( {
					queryKey: queryKeys.installationStatus(),
				} );
				return;
			}
			qc.setQueryData( queryKeys.installationStatus(), ( prev ) =>
				prev ? { ...prev, domain_assignment_status: assignment } : prev
			);
			qc.setQueryData( queryKeys.domainSettings(), ( prev ) =>
				prev
					? {
							...prev,
							assignment_checked_at:
								data?.assignment_checked_at ?? null,
							assignment_check_age:
								data?.assignment_check_age ?? null,
					  }
					: prev
			);
		},
	} );
};
