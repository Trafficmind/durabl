import {
	useQuery,
	useMutation,
	useQueryClient,
	keepPreviousData,
} from '@tanstack/react-query';
import {
	getCdnSettings,
	setCdnEnabled,
	setCdnLinkReplacement,
	getCdnFiles,
	getCdnSyncStatus,
	getCdnRefreshStatus,
	getCdnScanStatus,
	startCdnScan,
	startCdnRefresh,
	getCdnStorage,
	generateCdnCredentials,
	refreshCdnCredentials,
	setCdnCustomHost,
	verifyCdnCustomHost,
	deleteCdnCustomHost,
	deleteCdnStorage,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
import { usePageGate } from 'hooks/useFeatureGate';
import {
	buildPreviewCdnSettings,
	buildPreviewCdnFiles,
	buildPreviewCdnSyncStatus,
	buildPreviewCdnIdleProgress,
	buildPreviewCdnStorage,
} from './previewCdnControl';
import { customHostPollInterval } from '../components/CdnCustomHost/hooks/customHost';

/**
 * While the CDN page is locked these reads are disabled, so each serves a
 * sample payload through `placeholderData` rather than leaving the toggles,
 * counters, file table and credential cards blank (see `lib/premiumPreview`).
 * The mutations are untouched — a locked tab's controls are inert anyway.
 *
 * Where `placeholderData` already held `keepPreviousData`, the preview takes
 * precedence: that option only matters while paging between real pages, which
 * cannot happen when the query never runs.
 */

export const useCdnSettingsQuery = () => {
	const { enabled, preview } = usePageGate( 'cdn' );
	return useQuery( {
		queryKey: queryKeys.cdnSettings(),
		queryFn: getCdnSettings,
		enabled,
		placeholderData: preview ? buildPreviewCdnSettings : undefined,
	} );
};

export const useCdnFilesQuery = ( params ) => {
	const { enabled, preview } = usePageGate( 'cdn' );
	return useQuery( {
		queryKey: queryKeys.cdnFiles( params ),
		queryFn: () => getCdnFiles( params ),
		// v5: keep the current page's rows on screen while the next page loads so
		// paging/sorting/filtering doesn't blank the table (v4's `keepPreviousData:
		// true` is a no-op here).
		placeholderData: preview
			? () => buildPreviewCdnFiles( params )
			: keepPreviousData,
		enabled,
	} );
};

// File counters by sync status. Their own `state` is always `idle`, so the
// caller says when to poll them: every 3s while a scan or a push runs.
export const useCdnSyncStatusQuery = ( {
	enabled = true,
	polling = false,
} = {} ) => {
	const { enabled: allowed, preview } = usePageGate( 'cdn' );
	return useQuery( {
		queryKey: queryKeys.cdnSyncStatus(),
		queryFn: getCdnSyncStatus,
		refetchInterval: polling ? 3000 : false,
		enabled: enabled && allowed,
		placeholderData: preview ? buildPreviewCdnSyncStatus : undefined,
	} );
};

// Background SFTP-push progress. Polls every 3s while the push is running, then
// stops once it reaches complete/error/idle.
export const useCdnRefreshStatusQuery = ( { enabled = true } = {} ) => {
	const { enabled: allowed, preview } = usePageGate( 'cdn' );
	return useQuery( {
		queryKey: queryKeys.cdnRefreshStatus(),
		queryFn: getCdnRefreshStatus,
		refetchInterval: ( query ) =>
			query.state.data?.data?.state === 'running' ? 3000 : false,
		enabled: enabled && allowed,
		// Idle, so the progress block stays hidden: a fabricated in-flight
		// transfer would be misleading, and a 'running' state would also start
		// the 3s poll against a query that can only 402.
		placeholderData: preview ? buildPreviewCdnIdleProgress : undefined,
	} );
};

// Background scan progress. Same polling contract as the refresh status.
export const useCdnScanStatusQuery = ( { enabled = true } = {} ) => {
	const { enabled: allowed, preview } = usePageGate( 'cdn' );
	return useQuery( {
		queryKey: queryKeys.cdnScanStatus(),
		queryFn: getCdnScanStatus,
		refetchInterval: ( query ) =>
			query.state.data?.data?.state === 'running' ? 3000 : false,
		enabled: enabled && allowed,
		placeholderData: preview ? buildPreviewCdnIdleProgress : undefined,
	} );
};

export const useSetCdnEnabledMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( params ) => setCdnEnabled( params ),
		// Enabling provisions (or reattaches) the storage descriptor server-side —
		// SFTP credentials (`cdn_user`) and the delivery `host` — and may reset the
		// sync state; disabling keeps them. Invalidate every query fed by that
		// state so the SFTP-credentials card, the CDN host and the sync counts
		// refresh without a page reload. Enabling also starts the first scan and
		// upload, so their progress is read again to start polling.
		onSuccess: () => {
			qc.invalidateQueries( { queryKey: queryKeys.cdnSettings() } );
			qc.invalidateQueries( { queryKey: queryKeys.cdnStorage() } );
			qc.invalidateQueries( { queryKey: queryKeys.cdnSyncStatus() } );
			qc.invalidateQueries( { queryKey: queryKeys.cdnScanStatus() } );
			qc.invalidateQueries( { queryKey: queryKeys.cdnRefreshStatus() } );
		},
	} );
};

export const useDeleteCdnStorageMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: deleteCdnStorage,
		meta: { successToast: __( 'CDN storage deleted' ) },
		// The descriptor and delivery go with the storage: the toggles, the host,
		// the credentials card and the counters all read that state.
		onSuccess: () => {
			qc.invalidateQueries( { queryKey: queryKeys.cdnSettings() } );
			qc.invalidateQueries( { queryKey: queryKeys.cdnStorage() } );
			qc.invalidateQueries( { queryKey: queryKeys.cdnSyncStatus() } );
		},
	} );
};

export const useSetCdnLinkReplacementMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( params ) => setCdnLinkReplacement( params ),
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.cdnSettings() } ),
	} );
};

// ── Storage descriptor + SFTP credentials ──────────────────────────────────
// One query feeds the SFTP-credentials, data-center sync-status and custom-host
// blocks, and backs up the CDN host when the settings read carries none; the
// credential mutations regenerate `cdn_user`, so they invalidate this key.
export const useCdnStorageQuery = () => {
	const { enabled, preview } = usePageGate( 'cdn' );
	return useQuery( {
		queryKey: queryKeys.cdnStorage(),
		queryFn: getCdnStorage,
		enabled,
		// While the panel moves the custom host's status on its own (DNS
		// re-checks, certificate issuance), the card follows it.
		refetchInterval: ( query ) =>
			customHostPollInterval(
				query.state.data?.data?.custom_host?.status
			),
		placeholderData: preview ? buildPreviewCdnStorage : undefined,
	} );
};

// The custom host mutations answer the `custom_host` resource (the delete
// answers none), which is written straight into the storage read: the card
// shows what the server said without another round trip to the panel.
const useStoreCustomHost = () => {
	const qc = useQueryClient();
	return ( customHost ) =>
		qc.setQueryData( queryKeys.cdnStorage(), ( previous ) =>
			previous?.data
				? {
						...previous,
						data: { ...previous.data, custom_host: customHost },
				  }
				: previous
		);
};

export const useSetCdnCustomHostMutation = () => {
	const store = useStoreCustomHost();
	return useMutation( {
		mutationFn: ( params ) => setCdnCustomHost( params ),
		meta: { successToast: __( 'Custom domain saved' ) },
		onSuccess: ( result ) => store( result?.data ?? null ),
	} );
};

export const useVerifyCdnCustomHostMutation = () => {
	const store = useStoreCustomHost();
	return useMutation( {
		mutationFn: verifyCdnCustomHost,
		onSuccess: ( result ) => store( result?.data ?? null ),
	} );
};

export const useDeleteCdnCustomHostMutation = () => {
	const store = useStoreCustomHost();
	return useMutation( {
		mutationFn: deleteCdnCustomHost,
		meta: { successToast: __( 'Custom domain removed' ) },
		onSuccess: () => store( null ),
	} );
};

export const useGenerateCdnCredentialsMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: generateCdnCredentials,
		meta: { successToast: __( 'SFTP credentials generated' ) },
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.cdnStorage() } ),
	} );
};

export const useRefreshCdnCredentialsMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( params ) => refreshCdnCredentials( params ),
		meta: { successToast: __( 'SFTP credentials regenerated' ) },
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.cdnStorage() } ),
	} );
};

export const useStartCdnScanMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: startCdnScan,
		// The scan now runs in the background; seed the poll from the 202 response
		// so the progress UI shows "running" immediately, then let refetchInterval
		// take over. The counts + file table are refreshed once it finishes (see
		// the completion effect in useCdnControl).
		onSuccess: ( result ) => {
			qc.setQueryData( queryKeys.cdnScanStatus(), result );
			qc.invalidateQueries( { queryKey: queryKeys.cdnScanStatus() } );
		},
	} );
};

export const useStartCdnRefreshMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: startCdnRefresh,
		// Seed the poll from the 202 response so the progress UI shows "running"
		// immediately, then let refetchInterval take over.
		onSuccess: ( result ) => {
			qc.setQueryData( queryKeys.cdnRefreshStatus(), result );
			qc.invalidateQueries( { queryKey: queryKeys.cdnRefreshStatus() } );
		},
	} );
};
