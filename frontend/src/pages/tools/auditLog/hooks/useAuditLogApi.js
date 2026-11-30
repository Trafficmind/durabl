import {
	keepPreviousData,
	useMutation,
	useQuery,
	useQueryClient,
} from '@tanstack/react-query';
import {
	exportAuditLog,
	getAuditEvents,
	getAuditSettings,
	updateAuditSettings,
} from '@api';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';

/** Data hooks for the Audit Log tab. */
export const useAuditSettingsQuery = () =>
	useQuery( {
		queryKey: queryKeys.auditSettings(),
		queryFn: getAuditSettings,
	} );

export const useSaveAuditSettingsMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: updateAuditSettings,
		onSuccess: ( data ) =>
			queryClient.setQueryData( queryKeys.auditSettings(), data ),
		meta: { successToast: __( 'Changes saved' ) },
	} );
};

// A filter or page change keeps the previous page on screen until the next
// one arrives.
export const useAuditEventsQuery = ( params ) =>
	useQuery( {
		queryKey: queryKeys.auditEvents( params ),
		queryFn: () => getAuditEvents( params ),
		placeholderData: keepPreviousData,
	} );

export const useExportAuditLogMutation = () =>
	useMutation( {
		mutationFn: exportAuditLog,
		meta: { successToast: __( 'Audit log exported' ) },
	} );
