import { useSyncExternalStore } from '@wordpress/element';
import {
	isSetupDrawerOpen,
	openSetupDrawer,
	subscribeSetupDrawer,
} from '../setupDrawer';
import { useSetupSources } from './useSetupSources';

/**
 * The Dashboard's "Setup checklist" button: offered once the onboarding
 * status has loaded, and opens the setup drawer the page shell mounts. It leaves
 * the banner's `dismissed` flag alone — a banner closed with its cross stays
 * closed. `remaining` is the drawer's own count of the steps not done yet,
 * none while a step's source is still being read.
 */
export const useOnboardingReopen = () => {
	const { onboarding, loading, progress } = useSetupSources();
	const open = useSyncExternalStore(
		subscribeSetupDrawer,
		isSetupDrawerOpen
	);

	return {
		isLoading: onboarding.isLoading,
		isError: onboarding.isError,
		remaining: loading ? 0 : progress.total - progress.done,
		open,
		handleOpen: openSetupDrawer,
	};
};
