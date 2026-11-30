import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { downloadDiagnostics, getQuickActionRoles, runQuickAction } from '@api';
import { ErrorKind, errorKind } from 'lib/apiError';
import { queryKeys } from 'lib/queryKeys';

// A run refused because the site is not in a state for it (a scan already running,
// no linked domain) is reported by the caller as a warning, not as a failure.
export const isRefusedRun = ( error ) =>
	ErrorKind.PRECONDITION === errorKind( error );

/**
 * Runs a quick action. A failure is reported by the shared mutation toast, except a
 * refused run ({@link isRefusedRun}), which the caller reports; the success toast is
 * the caller's too, since it reads the action's report. A started scan
 * refreshes the scan status, so an open Vulnerability Scanner starts polling.
 */
export const useRunQuickActionMutation = () => {
	const queryClient = useQueryClient();

	return useMutation( {
		mutationFn: ( { key, args } ) => runQuickAction( key, args ),
		meta: { skipErrorToast: isRefusedRun },
		onSuccess: ( entry, { key } ) => {
			if ( 'run_scan' === key ) {
				queryClient.invalidateQueries( {
					queryKey: queryKeys.scanStatus(),
				} );
			}
		},
	} );
};

/** Fetches the diagnostics report; the caller saves it. */
export const useDownloadDiagnosticsMutation = () =>
	useMutation( { mutationFn: downloadDiagnostics } );

/**
 * The admin roles for the Reset passwords picker, read only while it is open.
 *
 * @param {boolean} enabled Whether the picker is open.
 */
export const useQuickActionRolesQuery = ( enabled ) =>
	useQuery( {
		queryKey: queryKeys.quickActionRoles(),
		queryFn: getQuickActionRoles,
		enabled,
	} );
