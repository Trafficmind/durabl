import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
	getDetectProxySettings,
	runDetectProxy,
	updateDetectProxySettings,
} from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * Data hooks for the Settings tab: Client IP detection.
 *
 * The settings read carries `skipErrorBanner`: the card reports its own failed
 * load, where the controls it would have filled are. A failed save or
 * detection is the shared mutation toast's, like every other write, and each
 * successful one re-reads the Dashboard checklist through the shared mutation
 * cache — its IP step derives from what this page writes.
 */
export const useDetectProxySettingsQuery = () =>
	useQuery( {
		queryKey: queryKeys.detectProxySettings(),
		queryFn: getDetectProxySettings,
		meta: { skipErrorBanner: true },
	} );

/**
 * Saves a change. The cache takes the server's answer only: the card keeps
 * its edit in a local draft, which a failed save must leave in place
 * (frontend CLAUDE.md → explicit-Save forms).
 */
export const useUpdateDetectProxySettingsMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( { patch } ) => updateDetectProxySettings( patch ),
		onSuccess: ( fresh ) =>
			queryClient.setQueryData( queryKeys.detectProxySettings(), fresh ),
	} );
};

// A detection rewrites the detected header, so the settings are read again.
export const useRunDetectProxyMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: runDetectProxy,
		onSuccess: () =>
			queryClient.invalidateQueries( {
				queryKey: queryKeys.detectProxySettings(),
			} ),
	} );
};
