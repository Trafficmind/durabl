import { useMemo } from '@wordpress/element';
import {
	useDismissOnboardingMutation,
	useOnboardingQuery,
} from 'hooks/useOnboardingApi';
import { buildOnboardingSteps, onboardingProgress } from '../onboardingSteps';

const adminUrls = window.durabl?.adminUrls ?? {};

/**
 * The compact setup banner at the top of the dashboard. Reads the same cached
 * status as the setup drawer.
 *
 * Shown while the setup is unfinished — the same "N of M" the drawer counts —
 * until the operator closes it with its cross. Closing sets the onboarding
 * `dismissed` flag for good; the Dashboard's "Setup checklist" button
 * still opens the drawer.
 */
export const useOnboardingBanner = () => {
	const query = useOnboardingQuery();
	const dismiss = useDismissOnboardingMutation();

	const progress = useMemo(
		() =>
			onboardingProgress(
				buildOnboardingSteps( query.data?.steps, adminUrls )
			),
		[ query.data ]
	);

	return {
		visible:
			! query.isLoading &&
			! query.isError &&
			! query.data?.dismissed &&
			progress.done < progress.total,
		progress,
		remaining: progress.total - progress.done,
		busy: dismiss.isPending,
		handleDismiss: () => dismiss.mutate( true ),
	};
};
