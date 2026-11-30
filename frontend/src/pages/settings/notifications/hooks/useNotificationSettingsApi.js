import { useMutation, useQueryClient } from '@tanstack/react-query';
import { updateNotificationSettings, sendNotificationTest } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';
import { useNotificationSettingsQuery } from '../../hooks/useNotificationSettingsQuery';

/**
 * Data layer for the notification settings (`/notification-settings`). Pure
 * TanStack wrappers — no form state or business logic. A save writes the
 * returned payload straight into the cache; the test send is a fire-and-report
 * action that never touches the cache.
 */
export const useNotificationSettingsApi = () => {
	const queryClient = useQueryClient();

	const query = useNotificationSettingsQuery();

	const updateMutation = useMutation( {
		mutationFn: updateNotificationSettings,
		// Every failed save takes the shared error toast, the validator's own
		// reason read out of core's `rest_invalid_param` wrapper by
		// lib/queryClient.
		meta: {
			successToast: __( 'Notification settings saved' ),
		},
		onSuccess: ( fresh ) =>
			queryClient.setQueryData( queryKeys.notificationSettings(), fresh ),
	} );

	const testMutation = useMutation( {
		mutationFn: sendNotificationTest,
		// The test send has its own inline result (sent / failed) + a 422
		// "no recipients" field error, so skip the generic error toast.
		meta: { skipErrorToast: true },
		// The send records its outcome as the last delivery the card shows.
		onSettled: () =>
			queryClient.invalidateQueries( {
				queryKey: queryKeys.notificationSettings(),
			} ),
	} );

	return { query, updateMutation, testMutation };
};
