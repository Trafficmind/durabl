import { useMemo, useSyncExternalStore } from '@wordpress/element';
import { useOnboardingQuery } from 'hooks/useOnboardingApi';
import { buildOnboardingSteps, onboardingProgress } from '../onboardingSteps';
import {
	isSetupDrawerOpen,
	openSetupDrawer,
	subscribeSetupDrawer,
} from '../setupDrawer';

const adminUrls = window.durabl?.adminUrls ?? {};

/**
 * The Dashboard's "Setup checklist" button: offered once the onboarding
 * status has loaded, and opens the setup drawer the page shell mounts. It leaves
 * the banner's `dismissed` flag alone — a banner closed with its cross stays
 * closed. `remaining` is the drawer's own count of the steps not done yet.
 */
export const useOnboardingReopen = () => {
	const query = useOnboardingQuery();
	const open = useSyncExternalStore(
		subscribeSetupDrawer,
		isSetupDrawerOpen
	);

	const progress = useMemo(
		() =>
			onboardingProgress(
				buildOnboardingSteps( query.data?.steps, adminUrls )
			),
		[ query.data ]
	);

	return {
		isLoading: query.isLoading,
		isError: query.isError,
		remaining: progress.total - progress.done,
		open,
		handleOpen: openSetupDrawer,
	};
};
