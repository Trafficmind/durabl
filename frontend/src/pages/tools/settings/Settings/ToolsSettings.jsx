import {
	UnsavedChangesBar,
	UnsavedChangesProvider,
} from 'components/UnsavedChanges';
import { ClientIpDetection } from '../components/ClientIpDetection';
import { LiveTrafficCard } from '../components/LiveTrafficCard';
import { MaintenancePage } from '../components/MaintenancePage';

/**
 * Tools → Settings (Tools design, Tools-Settings board): what Live Traffic
 * records, how the visitor IP is found, and the maintenance mode page. Each
 * card keeps its own draft; the "Unsaved changes" bar saves or discards them
 * all, and leaving the tab drops them.
 */
export const ToolsSettings = () => (
	<UnsavedChangesProvider>
		<LiveTrafficCard />
		<ClientIpDetection />
		<MaintenancePage />
		<UnsavedChangesBar />
	</UnsavedChangesProvider>
);
