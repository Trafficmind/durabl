import { __ } from 'lib/i18n';

import { QuickSettings as QuickSettingsPanel } from 'components/QuickSettings';
import { useModeCards } from './hooks/useModeCards';

/**
 * Analytics Overview's Quick settings (Figma): Under Attack Mode, Development
 * Mode, and a link to the DNS records. On a plan without caching,
 * Development Mode links to the Caching page instead of a switch. All three
 * act on the shared edge zone, so the page mounts this only for a screen that
 * manages the network —
 * a component rather than an inline `{ network && … }` so the gate also keeps
 * `useModeCards()`'s queries from running.
 */
export const QuickSettings = () => {
	const {
		underAttack,
		underAttackNote,
		toggleUnderAttack,
		underAttackDisabled,
		developmentMode,
		developmentModeLocked,
		cachingUrl,
		toggleDevelopmentMode,
		developmentModeDisabled,
		underAttackUnknown,
		developmentModeUnknown,
		dnsUrl,
	} = useModeCards();

	return (
		<QuickSettingsPanel
			rows={ [
				{
					key: 'under-attack',
					title: __( 'Under Attack Mode' ),
					description: __( 'Mitigate an ongoing attack' ),
					// While the local firewall does not follow the cloud yet,
					// the value written here is not the one running locally.
					note: underAttackNote,
					toggle: {
						active: !! underAttack,
						unknown: underAttackUnknown,
						disabled: underAttackDisabled,
						onToggle: toggleUnderAttack,
						label: __( 'Under Attack Mode' ),
					},
				},
				{
					key: 'development',
					title: __( 'Development mode' ),
					description: __( 'Skip cache while testing' ),
					// Not in the plan: the Caching page's upsell says so.
					link: developmentModeLocked
						? { label: __( 'Manage' ), href: cachingUrl }
						: undefined,
					toggle: developmentModeLocked
						? undefined
						: {
								active: !! developmentMode,
								unknown: developmentModeUnknown,
								disabled: developmentModeDisabled,
								onToggle: toggleDevelopmentMode,
								label: __( 'Development mode' ),
						  },
				},
				{
					key: 'dns-records',
					title: __( 'DNS records' ),
					description: __( 'Manage DNS records and inspect queries' ),
					link: { label: __( 'Manage' ), href: dnsUrl },
				},
			] }
		/>
	);
};
