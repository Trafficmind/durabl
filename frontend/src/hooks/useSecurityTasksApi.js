import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { dismissSecurityTask, getSecurityTasks } from '@api';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';

// Task states follow settings and findings changed outside this screen.
const REFETCH_INTERVAL = 60_000;

/**
 * The Security Tasks of the Dashboard and the Vulnerability Scanner.
 */
export const useSecurityTasksQuery = () =>
	useQuery( {
		queryKey: queryKeys.securityTasks(),
		queryFn: getSecurityTasks,
		refetchInterval: REFETCH_INTERVAL,
	} );

/** The refusal of a dismiss whose task no longer matches what was shown. */
export const TASK_CHANGED = 'task_changed';

/**
 * Dismiss a finding task: its findings are ignored. Variables are `{ key,
 * expect }`, `expect` being the task as it was shown (`{ run_id, count }`). The
 * answer is the whole block, which replaces the cache so the row leaves the list
 * at once; the shared MutationCache re-reads it after a success. A failed
 * dismiss may still have ignored some findings, so the block is re-read then,
 * and Scan Results and the inventory whatever the outcome. A `task_changed`
 * refusal is reported by the caller, not by the shared error toast.
 */
export const useDismissSecurityTaskMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { key, expect = null } ) =>
			dismissSecurityTask( key, expect ),
		meta: {
			errorToast: __( 'The task could not be dismissed' ),
			skipErrorToast: ( error ) => TASK_CHANGED === error?.code,
		},
		onSuccess: ( data ) => {
			queryClient.setQueryData( queryKeys.securityTasks(), data );
		},
		onError: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.securityTasks(),
			} );
		},
		onSettled: () => {
			queryClient.invalidateQueries( {
				queryKey: queryKeys.scanIssuesAll(),
			} );
			queryClient.invalidateQueries( {
				queryKey: queryKeys.scanInventoryAll(),
			} );
		},
	} );
};
