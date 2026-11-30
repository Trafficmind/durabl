import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getSettings, updateSettings } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

export const useOwaspSettingsQuery = () =>
	useQuery( {
		queryKey: queryKeys.owaspSettings(),
		queryFn: async () => {
			// No `.catch()` here: swallowing the rejection resolved the query
			// *successfully* with an empty result, so react-query never recorded an
			// error — the page banner stayed silent and the table said "No data"
			// for a 500.
			const result = await getSettings();
			// A malformed-but-200 response is as unusable as a failed request —
			// surface it the same way so the page shows "failed to load" instead
			// of a plausible-looking default.
			if ( ! result || typeof result !== 'object' || ! result.mode ) {
				throw {
					code: 'invalid_owasp_settings_response',
					message: __( 'Unexpected server response' ),
				};
			}
			return result;
		},
	} );

export const useUpdateOwaspSettingsMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( data ) => updateSettings( data ),
		// The endpoint already returns the freshly-persisted settings, so write
		// them straight into the cache instead of invalidating (which would
		// just re-fetch the same data we already have). The rules list is NOT
		// invalidated here: only a paranoia-level change alters which rules are
		// effectively enabled (backend: enabled = COALESCE(override, paranoia
		// default)), and the caller invalidates it in that one case.
		onSuccess: ( data ) => {
			queryClient.setQueryData( queryKeys.owaspSettings(), data );
		},
	} );
};
