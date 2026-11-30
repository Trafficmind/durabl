import { useMutation, useQueryClient } from '@tanstack/react-query';
import { resetSettings } from '@api';
import { __ } from 'lib/i18n';

/**
 * Reset the Durabl settings (`POST /settings/reset`). It writes the settings of
 * many screens at once, so every query is re-read afterwards — after a failure
 * too, since the parts before and after a failed one are written.
 */
export const useResetSettingsMutation = () => {
	const queryClient = useQueryClient();

	return useMutation( {
		mutationFn: resetSettings,
		meta: { successToast: __( 'Settings reset to defaults' ) },
		onSettled: () => queryClient.invalidateQueries(),
	} );
};
