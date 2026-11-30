import { __ } from 'lib/i18n';

import { InfoToggle } from 'components/InfoToggle';
import { useDataCollection } from './hooks/useDataCollection';

/**
 * The "Data Collection" control in the Visitor Sessions header: the consent that gates
 * Durabl's own RUM beacon.
 *
 * **The network administrator's, so Visitor Sessions mounts it under
 * `canManageNetwork()`.** The flag is one answer for the whole installation
 * (`durabl_metric_status`, network-scoped) and both verbs of
 * `/analytics/web/metric-status` demand `manage_network_options`, while Analytics is a page
 * a blog administrator has too. It is a component rather than an inline `{ network && … }`
 * for the same reason as Crawl Control's `QuickSettings`: the gate has to keep
 * `useDataCollection()`'s query from running, which gating inside the component would not.
 *
 * The twin control — the same flag, the same query key — is the checkbox on
 * Settings → General → Privacy and data.
 */
export const DataCollectionToggle = () => {
	const { enabled, unknown, isSaving, handleToggle } = useDataCollection();

	return (
		<InfoToggle
			active={ enabled }
			unknown={ unknown }
			disabled={ isSaving }
			onToggle={ handleToggle }
			label={ __( 'Data collection' ) }
			size="lg"
			// One whole text, wrapped by the tooltip's own CSS — never a body glued
			// from line fragments a translator cannot reorder.
			tooltip={ __(
				"When enabled, visitors' browsers measure page-load timing and Core Web Vitals. Summarized visit counts are kept either way. On a host served through the Trafficmind edge, the edge measures page performance and this site's own collector stays off."
			) }
			toggleLabel={ __( 'Toggle data collection' ) }
		/>
	);
};
