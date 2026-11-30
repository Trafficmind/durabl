import { useState } from '@wordpress/element';

/**
 * Business hook for the Audit Log tab: whether its settings drawer is open.
 */
export const useToolsAuditLog = () => {
	const [ settingsOpen, setSettingsOpen ] = useState( false );

	return {
		settingsOpen,
		openSettings: () => setSettingsOpen( true ),
		closeSettings: () => setSettingsOpen( false ),
	};
};
