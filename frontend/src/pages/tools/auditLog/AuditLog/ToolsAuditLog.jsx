import { AuditSettingsDrawer } from '../components/AuditSettingsDrawer';
import { RecentEvents } from '../components/RecentEvents';
import { useToolsAuditLog } from './hooks/useToolsAuditLog';

export const ToolsAuditLog = () => {
	const { settingsOpen, openSettings, closeSettings } = useToolsAuditLog();

	return (
		<>
			<RecentEvents onOpenSettings={ openSettings } />
			<AuditSettingsDrawer
				open={ settingsOpen }
				onClose={ closeSettings }
			/>
		</>
	);
};
