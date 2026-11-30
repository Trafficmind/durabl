import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getChallengeSettings, updateChallengeSettings } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

export const useChallengeSettingsQuery = () =>
	useQuery( {
		queryKey: queryKeys.challengeSettings(),
		queryFn: async () => {
			// No `.catch()` here: swallowing the rejection resolved the query
			// *successfully* with an empty result, so react-query never recorded an
			// error — the page banner stayed silent and the table said "No data"
			// for a 500. The shape guard below still handles a 200 that is not the
			// payload we expect.
			const result = await getChallengeSettings();
			if ( ! result || typeof result !== 'object' ) {
				throw {
					code: 'invalid_challenge_settings_response',
					message: __( 'Unexpected server response' ),
				};
			}
			return result;
		},
	} );

export const useUpdateChallengeSettingsMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( enabled ) => updateChallengeSettings( { enabled } ),
		// The endpoint returns the freshly-persisted settings, so write them
		// straight into the cache instead of invalidating — otherwise every
		// toggle fires a second, redundant GET for data we already have.
		onSuccess: ( data ) => {
			queryClient.setQueryData( queryKeys.challengeSettings(), data );
		},
	} );
};
