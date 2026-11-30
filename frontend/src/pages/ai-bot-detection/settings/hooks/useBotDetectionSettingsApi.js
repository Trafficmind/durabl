import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getAiBotClientSettings,
	updateAiBotClientSettings,
	getBotBlacklistCategories,
	setBotBlacklistCategoriesStatus,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
import { usePageGate } from 'hooks/useFeatureGate';
import { RATE_LIMIT_DEFAULTS } from '../constants';

// Exported for its unit test.
export const mapSettingsResponse = ( data ) => ( {
	mode: data?.mode || 'default',
	scoring_rule: {
		threshold: Number( data?.scoring_rule?.threshold ) || 60,
		action: data?.scoring_rule?.action || 'challenge',
		duration: Number( data?.scoring_rule?.duration ) || 1800,
		enabled:
			typeof data?.scoring_rule?.enabled === 'boolean'
				? data.scoring_rule.enabled
				: data?.mode !== 'disabled',
		rate_limit_threshold:
			Number( data?.scoring_rule?.rate_limit_threshold ) ||
			RATE_LIMIT_DEFAULTS.threshold,
		rate_limit_interval_ms:
			Number( data?.scoring_rule?.rate_limit_interval_ms ) ||
			RATE_LIMIT_DEFAULTS.intervalMs,
	},
	modules: Array.isArray( data?.modules )
		? data.modules.map( ( module ) => ( {
				code: module.code,
				name: module.name,
				enabled: Boolean( module.enabled ),
				weight: Number( module.weight ) || 1,
				use_custom_rules:
					module.code === 'coraza'
						? Boolean( module.use_custom_rules )
						: undefined,
		  } ) )
		: [],
} );

/**
 * Data layer for AI bot detection settings: reads the saved settings and
 * exposes the update mutation. Server-shape mapping lives here so the form
 * business hook only deals with the normalized model.
 */
export const useBotDetectionSettingsApi = () => {
	const queryClient = useQueryClient();
	const { enabled } = usePageGate( 'aiBotDetection' );

	const query = useQuery( {
		queryKey: queryKeys.botDetectionSettings(),
		queryFn: getAiBotClientSettings,
		select: ( response ) => mapSettingsResponse( response?.data ),
		enabled,
	} );

	const mutation = useMutation( {
		mutationFn: updateAiBotClientSettings,
		meta: { successToast: __( 'Bot detection settings saved' ) },
		onSuccess: () =>
			queryClient.invalidateQueries( {
				queryKey: queryKeys.botDetectionSettings(),
			} ),
	} );

	return {
		settings: query.data,
		isLoading: query.isLoading,
		loadError: query.isError,
		loadErrorDetail: query.error,
		refetch: query.refetch,
		save: mutation.mutateAsync,
		isSaving: mutation.isPending,
		saveError: mutation.isError,
		resetSave: mutation.reset,
	};
};

/**
 * Paginated blacklist categories for the Categories panel.
 * @param {Object} params
 */
export const useBotBlacklistCategoriesQuery = ( params ) => {
	const { enabled } = usePageGate( 'aiBotDetection' );
	return useQuery( {
		queryKey: queryKeys.botBlacklistCategories( params ),
		queryFn: () => getBotBlacklistCategories( params ),
		enabled,
	} );
};

/**
 * Toggle the enabled status of one or more bot-blacklist categories.
 */
export const useSetBotBlacklistCategoriesStatusMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => setBotBlacklistCategoriesStatus( payload ),
		onSuccess: () =>
			queryClient.invalidateQueries( {
				queryKey: [ 'botBlacklistCategories' ],
			} ),
	} );
};
