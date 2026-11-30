import { __ } from 'lib/i18n';

import { QuickSettings as QuickSettingsPanel } from 'components/QuickSettings';
import { useAISettings } from './hooks/useAISettings';

/**
 * Crawl Control Overview's Quick settings: Markdown for Agents and Managed
 * robots.txt. The rows carry no edge-configuration note (Figma): a switch the
 * edge cannot take yet is disabled, and Robots.txt states the prerequisite.
 *
 * Both write to the bound zone (`PUT /ai-crawlers/markdown` and `/robots`, each
 * `Scope::NETWORK`), so the page mounts this only for a screen that manages the
 * network. It is a component rather than an inline `{ network && … }` so the
 * gate also keeps `useAISettings()`'s two queries from running — gating inside
 * the component would not.
 */
export const QuickSettings = () => {
	const {
		markdown,
		isMarkdownToggling,
		handleMarkdownToggle,
		policyEnabled,
		isPolicyToggling,
		handlePolicyToggle,
	} = useAISettings();

	// Both switches keep their position until the save is confirmed, so they
	// grey at once on the click to show that it was taken.
	return (
		<QuickSettingsPanel
			rows={ [
				{
					key: 'markdown',
					title: __( 'Markdown for Agents' ),
					description: __( 'Serve Markdown to compatible AI agents' ),
					label: __( 'Edge preference' ),
					toggle: {
						active: !! markdown,
						// Not read yet (or the read failed): neutral, not "off".
						unknown: null === markdown,
						disabled: isMarkdownToggling,
						disabledLookDelayed: false,
						onToggle: handleMarkdownToggle,
						label: __( 'Toggle Markdown for Agents' ),
					},
				},
				{
					key: 'robots',
					title: __( 'Managed robots.txt' ),
					description: __( 'Manage robots.txt preferences' ),
					label: __( 'Edge preference' ),
					toggle: {
						active: !! policyEnabled,
						unknown: null === policyEnabled,
						disabled: isPolicyToggling,
						disabledLookDelayed: false,
						onToggle: handlePolicyToggle,
						label: __( 'Toggle Managed robots.txt' ),
					},
				},
			] }
		/>
	);
};
