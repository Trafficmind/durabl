import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getCdnConfig, saveCdnConfig } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
import { usePageGate } from 'hooks/useFeatureGate';
import { buildPreviewCdnConfig } from './previewCdnConfig';

/**
 * Data hooks for the CDN → Settings config blob. Thin TanStack wrappers only —
 * the wire ↔ form mapping and all UI state live in the business hook
 * (`useCdnSettings`).
 *
 * Lives at the page root (not inside `settings/`) because it has two consumers:
 * the Settings sub-tab reads + saves it, and the CDN page shell
 * (`Cdn.jsx`) subscribes to `useCdnConfigQuery` on mount so the config is already
 * cached by the time the operator switches to Settings — the toggles paint their
 * real state straight away instead of flashing the defaults while a cold fetch
 * resolves.
 */

export const useCdnConfigQuery = () => {
	const { enabled, preview } = usePageGate( 'cdn' );
	return useQuery( {
		queryKey: queryKeys.cdnConfig(),
		queryFn: getCdnConfig,
		enabled,
		placeholderData: preview ? buildPreviewCdnConfig : undefined,
	} );
};

export const useSaveCdnConfigMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( config ) => saveCdnConfig( config ),
		meta: { successToast: __( 'CDN settings saved' ) },
		// The PUT echoes back the normalised config; seed the cache from it so the
		// form reflects exactly what took effect (clamped numbers included), then
		// invalidate to reconcile.
		onSuccess: ( result ) => {
			qc.setQueryData( queryKeys.cdnConfig(), { data: result?.data } );
			qc.invalidateQueries( { queryKey: queryKeys.cdnConfig() } );
		},
	} );
};
