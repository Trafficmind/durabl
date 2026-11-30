import { __ } from 'lib/i18n';

import { PageHeader } from 'components/PageHeader';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { DisabledFieldset } from 'components/DisabledFieldset';
import { PremiumUpsellModal } from 'components/PremiumUpsellModal';
import { useGate } from 'hooks/useFeatureGate';
import { useGatedPageLicenseSync } from 'lib/licenseSync';
import { PAGE_GATES } from 'lib/pageGates';
import { CacheOverview, CachingOverviewIntro } from './overview';
import CacheConfiguration, { PageCachingNotices } from './configuration';
import CacheRules from './rules';
import { useCaching } from './hooks/useCaching';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';
import {
	EdgePendingNotice,
	showsEdgePendingNotice,
} from 'components/EdgePendingNotice';

import styles from './caching.module.css';

// Tab keys double as the `?subpage=` slug used to deep-link a tab
// (e.g. `?page=durabl-caching&subpage=configuration`). The first is the
// default tab and carries no param.
const TABS = [
	{ key: 'overview', label: __( 'Overview' ) },
	{ key: 'configuration', label: __( 'Configuration' ) },
	{ key: 'rules', label: __( 'Rules' ) },
];

const TAB_KEYS = TABS.map( ( tab ) => tab.key );

// Per-tab header copy. Overview mirrors the Figma design exactly; the other
// tabs reuse the same header shell with their own title/subtitle.
const HEADER = {
	overview: {
		title: __( 'Caching Overview' ),
		subtitle: __(
			'Cache eligible pages at the Trafficmind edge to reduce repeat requests to your origin server'
		),
	},
	configuration: {
		title: __( 'Cache Configuration' ),
		subtitle: __( 'Configure caching to improve content delivery' ),
	},
	rules: {
		title: __( 'Caching Rules' ),
		subtitle: __(
			'Create and manage rules for caching or bypassing content'
		),
	},
};

const renderTab = ( key, period ) => {
	switch ( key ) {
		case 'overview':
			return <CacheOverview period={ period } />;
		case 'configuration':
			return <CacheConfiguration />;
		case 'rules':
			return <CacheRules />;
		default:
			return null;
	}
};

export const Caching = () => {
	const { activeTab, setActiveTab, period, setPeriod } =
		useCaching( TAB_KEYS );
	const { unlocked, reason, capability, loading } = useGate(
		PAGE_GATES.caching.requires
	);
	// A gated screen always re-reads the license, so a just-bought (or
	// cancelled) add-on shows here without the page-load sync's 60s window.
	useGatedPageLicenseSync();

	if ( loading ) {
		return null;
	}

	const header = HEADER[ activeTab ] ?? HEADER.overview;
	const isOverview = activeTab === 'overview';
	const tabLocked = ! unlocked;
	const tabReason = tabLocked ? reason : null;

	return (
		<PageContainer direction="column">
			{ /* The intro is the paywall's pitch (Caching · Paywall design), above the header on every tab while locked: a subscriber goes straight to the tabs. */ }
			{ /* Only Overview has a period to pick, so the other tabs pass none and the card draws no period chip. */ }
			{ ! unlocked && (
				<CachingOverviewIntro
					period={ isOverview ? period : undefined }
				/>
			) }

			<PageHeader
				title={ header.title }
				subtitle={ header.subtitle }
				period={ period }
				onPeriodChange={ setPeriod }
				showPeriod={ isOverview }
				printClass={ isOverview ? 'printable-content' : undefined }
				printDisabled={ ! unlocked }
				className={ styles.header }
			>
				<SegmentedTabs
					tabs={ TABS }
					activeKey={ activeTab }
					onSelect={ setActiveTab }
					label={ __( 'Caching tabs' ) }
					page
					inset
				/>
			</PageHeader>

			<PageErrorBanner feature={ __( 'Caching' ) } />

			{ /* Configuration and Rules write the edge zone; Overview is a report (TM-2909). */ }
			{ showsEdgePendingNotice( 'caching', { unlocked, activeTab } ) && (
				<EdgePendingNotice />
			) }

			{ /* Page caching's edge rule notices sit with the page's other notices, not inside its card. */ }
			{ unlocked && 'configuration' === activeTab && (
				<PageCachingNotices />
			) }

			{ /* A plain block, as on DNS: the gated height it reserves for the overlay leaves the tab's cards at their own height. */ }
			<div
				className={ `${ styles.gateWrap }${
					tabReason ? ` ${ styles.gateWrapGated }` : ''
				}` }
			>
				<PageContainer direction="column">
					<DisabledFieldset disabled={ tabLocked }>
						{ renderTab( activeTab, period ) }
					</DisabledFieldset>
				</PageContainer>
				{ tabReason && (
					<PremiumUpsellModal
						reason={ tabReason }
						capability={ capability }
						title={ __( 'Unlock Smart Caching' ) }
						subtitle={ __(
							'Improve content delivery and reduce origin load'
						) }
						features={ [
							__( 'Smart edge caching' ),
							__( 'Advanced cache analytics' ),
							__( 'Custom caching rules' ),
							__( 'Automatic caching and refresh' ),
							__( 'One-click cache purge' ),
						] }
					/>
				) }
			</div>
		</PageContainer>
	);
};
