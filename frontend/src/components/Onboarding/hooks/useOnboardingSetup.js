import { useSyncExternalStore } from '@wordpress/element';
import { canManageNetwork } from 'lib/networkScope';
import {
	closeSetupDrawer,
	isSetupDrawerOpen,
	openSetupDrawer,
	subscribeSetupDrawer,
} from '../setupDrawer';

/**
 * The setup banner and drawer every admin page carries. Only a screen that
 * manages the network gets them — the steps and their writes are the
 * installation's.
 */
export const useOnboardingSetup = () => {
	const open = useSyncExternalStore(
		subscribeSetupDrawer,
		isSetupDrawerOpen
	);

	return {
		visible: !! canManageNetwork(),
		open,
		handleReviewSetup: openSetupDrawer,
		handleClose: closeSetupDrawer,
	};
};
