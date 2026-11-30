import { BlockAccessDialog } from './components/BlockAccessDialog';
import { InstallUpdatesDialog } from './components/InstallUpdatesDialog';
import { RenameUserDialog } from './components/RenameUserDialog';
import { SetupStepDialog } from './components/SetupStepDialog';

/**
 * The one-click fixes of Security Tasks rows, by their `action.type` — the scan's
 * own finding dialogs, the shared Getting started steps and the update install —
 * handed to the shared block by the pages that render it, so the block itself does
 * not reach into the scanner page.
 */
export const SECURITY_TASK_DIALOGS = {
	block_access: BlockAccessDialog,
	rename_user: RenameUserDialog,
	setup_step: SetupStepDialog,
	install_updates: InstallUpdatesDialog,
};
