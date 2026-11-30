import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getBotDetectionDomain,
	getDomainBotDetectionActions,
	unlockDomainBotDetectionAction,
	createDomainBotDetectionAction,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
import { usePageGate } from 'hooks/useFeatureGate';
import {
	buildPreviewBotDetectionDomain,
	buildPreviewBotDetectionActions,
} from './previewLogs';

/**
 * Data layer for the Bot Detection Logs tab — TanStack query wrappers grouped by area.
 *
 * Locked: both queries are disabled and serve sample payloads through
 * `placeholderData` (see `lib/premiumPreview`). The domain fixture is what
 * makes the table populate at all — the actions query stays gated on a
 * resolved domain name, so without it the logs list would still come up empty.
 */

/**
 * Current domain for the logs view (normalized to a single-item array).
 */
export const useBotDetectionDomainApi = () => {
	const { enabled, preview } = usePageGate( 'aiBotDetection' );
	const { data, isLoading, error } = useQuery( {
		queryKey: queryKeys.botDetectionDomain(),
		queryFn: getBotDetectionDomain,
		select: ( response ) =>
			response?.data?.name ? [ { name: response.data.name } ] : [],
		enabled,
		placeholderData: preview ? buildPreviewBotDetectionDomain : undefined,
	} );

	const domains = data ?? [];
	return { domains, currentDomain: domains[ 0 ], isLoading, error };
};

/**
 * Paginated bot-detection actions (the logs table). Skipped until a domain
 * resolves (the endpoint requires one).
 * @param {Object}  params
 * @param {boolean} enabled
 */
export const useBotDetectionActionsQuery = ( params, enabled ) => {
	const { enabled: allowed, preview } = usePageGate( 'aiBotDetection' );
	return useQuery( {
		queryKey: queryKeys.botDetectionActions( params ),
		queryFn: () => getDomainBotDetectionActions( params ),
		enabled: enabled && allowed,
		placeholderData: preview
			? () => buildPreviewBotDetectionActions( params )
			: undefined,
	} );
};

/**
 * Unlock (remove) an active bot-detection action by id; refreshes the list.
 */
export const useBotDetectionUnlockApi = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { id } ) => unlockDomainBotDetectionAction( { id } ),
		meta: { successToast: __( 'Action removed' ) },
		onSuccess: () =>
			queryClient.invalidateQueries( {
				queryKey: [ 'botDetectionActions' ],
			} ),
	} );
};

/**
 * Create a manual bot-detection action (block/unblock an IP for a domain);
 * refreshes the list.
 */
export const useCreateBotDetectionActionMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => createDomainBotDetectionAction( payload ),
		// A create failure is a form-field problem: the hook marks the IP
		// field and says why in its bubble rather than toasting.
		meta: { skipErrorToast: true },
		onSuccess: () =>
			queryClient.invalidateQueries( {
				queryKey: [ 'botDetectionActions' ],
			} ),
	} );
};
