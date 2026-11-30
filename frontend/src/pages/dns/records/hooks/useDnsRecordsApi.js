import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getDnsRecords,
	addDnsRecord,
	editDnsRecord,
	deleteDnsRecord,
	bulkDeleteDnsRecords,
	exportDnsRecords,
	importDnsRecords,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
import { usePageGate } from 'hooks/useFeatureGate';
import { isTrafficmindUnavailable } from 'lib/trafficmindConnection';
import { buildPreviewDnsRecords } from './previewDnsRecords';

const invalidate = ( qc ) =>
	qc.invalidateQueries( { queryKey: queryKeys.dnsRecordsAll() } );

/**
 * Paginated DNS records (Records tab). Locked: the query is disabled, so it
 * serves sample rows through `placeholderData` rather than an empty table
 * (see `lib/premiumPreview`).
 *
 * `readOnly` is the lapsed-subscription read (`useDnsPage`'s `recordsReadOnly`):
 * the zone is still bound, so the real records are fetched behind a closed gate
 * and no sample is shown. Should the panel refuse them, the table's empty state
 * says so, so the refusal is kept off the page banner — an outage is not.
 *
 * @param {Object}  params             { _start, _end, search?, type?, proxy_status? }
 * @param {Object}  [options]
 * @param {boolean} [options.readOnly] lapsed subscription, zone still bound.
 */
export const useDnsRecordsQuery = ( params, { readOnly = false } = {} ) => {
	const { enabled, preview } = usePageGate( 'dns' );
	return useQuery( {
		queryKey: queryKeys.dnsRecords( params ),
		queryFn: () => getDnsRecords( params ),
		enabled: enabled || readOnly,
		placeholderData:
			preview && ! readOnly
				? () => buildPreviewDnsRecords( params )
				: undefined,
		meta: readOnly
			? {
					skipErrorBanner: ( error ) =>
						! isTrafficmindUnavailable( error ),
			  }
			: undefined,
	} );
};

export const useAddDnsRecordMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => addDnsRecord( payload ),
		meta: { successToast: __( 'DNS record created' ) },
		onSuccess: () => invalidate( qc ),
	} );
};

export const useEditDnsRecordMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => editDnsRecord( payload ),
		meta: { successToast: __( 'DNS record saved' ) },
		onSuccess: () => invalidate( qc ),
	} );
};

export const useDeleteDnsRecordMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => deleteDnsRecord( payload ),
		meta: { successToast: __( 'DNS record deleted' ) },
		onSuccess: () => invalidate( qc ),
	} );
};

export const useBulkDeleteDnsRecordsMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => bulkDeleteDnsRecords( payload ),
		meta: { successToast: __( 'DNS records deleted' ) },
		onSuccess: () => invalidate( qc ),
	} );
};

export const useExportDnsRecordsMutation = () =>
	useMutation( {
		mutationFn: ( payload ) => exportDnsRecords( payload ),
		meta: { successToast: __( 'DNS records exported' ) },
	} );

export const useImportDnsRecordsMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => importDnsRecords( payload ),
		onSuccess: () => invalidate( qc ),
		meta: {
			errorToast: __(
				'The DNS import file could not be read or uploaded'
			),
		},
	} );
};
