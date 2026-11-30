import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getOnboarding, updateOnboardingDismissed } from '@api';
import { queryKeys } from 'lib/queryKeys';

/**
 * First-run status, read by the setup banner, the setup drawer and the reopen button.
 */
export const useOnboardingQuery = () =>
	useQuery( {
		queryKey: queryKeys.onboarding(),
		queryFn: getOnboarding,
		// Every step is done on another screen — often in another tab, while
		// this one sits idle and polls nothing. Coming back to the tab re-reads
		// even inside the default staleTime, so a scan that finished meanwhile
		// is not shown as pending.
		refetchOnWindowFocus: 'always',
	} );

/**
 * The write answers with the full status, so the response replaces the cache —
 * it is the server's answer, not an optimistic guess.
 */
export const useDismissOnboardingMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: updateOnboardingDismissed,
		meta: { onboardingStatus: true },
		onSuccess: ( data ) =>
			queryClient.setQueryData( queryKeys.onboarding(), data ),
	} );
};
