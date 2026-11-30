import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getScanSettings,
	updateScanSettings,
	restoreScanSettingsDefaults,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

export const useScanSettings = () => {
	const qc = useQueryClient();

	// The upload check's status reports its coverage (`covers_uploads`,
	// `covers_non_code`) from the saved scan settings — scanned paths,
	// exclusions, file content scanning, the non-code switch — so every write
	// here makes that answer stale too.
	const settingsWritten = () => {
		qc.invalidateQueries( { queryKey: queryKeys.scanSettings() } );
		qc.invalidateQueries( { queryKey: queryKeys.uploadValidation() } );
	};

	const settingsQuery = useQuery( {
		queryKey: queryKeys.scanSettings(),
		queryFn: getScanSettings,
	} );

	// A write refused with 409 means a scan started between the last status poll
	// and this save. `useScanSettingsPage` handles that itself — it locks the
	// form and shows the active-scan warning, which says more than the toast
	// would — so that one failure stays silent and every other one toasts.
	const scanStartedMidEdit = ( err ) => err?.data?.status === 409;

	const saveMutation = useMutation( {
		mutationFn: ( payload ) => updateScanSettings( payload ),
		meta: {
			skipErrorToast: scanStartedMidEdit,
			successToast: __( 'Scan settings saved' ),
		},
		onSuccess: settingsWritten,
	} );

	const restoreMutation = useMutation( {
		mutationFn: restoreScanSettingsDefaults,
		meta: {
			skipErrorToast: scanStartedMidEdit,
			successToast: __( 'Scan settings restored' ),
		},
		onSuccess: settingsWritten,
	} );

	return { settingsQuery, saveMutation, restoreMutation };
};
