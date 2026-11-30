import { __ } from 'lib/i18n';

import { PageHeader } from 'components/PageHeader';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { DisabledFieldset } from 'components/DisabledFieldset';
import { NetworkReadOnly } from 'components/NetworkReadOnly';
import { PremiumUpsellModal } from 'components/PremiumUpsellModal';
import { useGate } from 'hooks/useFeatureGate';
import { useGatedPageLicenseSync } from 'lib/licenseSync';
import { useTabbedPage } from 'hooks/useTabbedPage';
import { PAGE_GATES } from 'lib/pageGates';
import { BotDetectionSettings } from './settings';
import { BotDetectionLogs } from './logs';
import { BotDetectionAnalytics } from './analytics';
import { AiBotDetectionIntro } from './components/AiBotDetectionIntro';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';
import {
	EdgePendingNotice,
	showsEdgePendingNotice,
} from 'components/EdgePendingNotice';

import styles from './styles.module.css';

const TABS = [
	{ key: 'analytics', label: __( 'Analytics' ) },
	{ key: 'logs', label: __( 'Logs' ) },
	{ key: 'settings', label: __( 'Settings' ) },
];

// Tab keys double as the `?subpage=` slug used to deep-link a tab
// (e.g. `?page=durabl-ai-bot-detection&subpage=logs`). The first is the
// default tab and carries no param.
const TAB_KEYS = TABS.map( ( tab ) => tab.key );

// Each tab swaps the shared header's title/subtitle; only Analytics has a
// time dimension, so it's the only one that shows the period pill.
const HEADER_BY_TAB = {
	settings: {
		title: __( 'AI Bot Detection Settings' ),
		subtitle: __( 'Configure how Durabl handles automated traffic' ),
		showPeriod: false,
	},
	logs: {
		title: __( 'AI Bot Detection Logs' ),
		subtitle: __( 'Review actions applied to requests from IP addresses' ),
		showPeriod: false,
	},
	analytics: {
		title: __( 'AI Bot Detection Analytics' ),
		subtitle: __(
			'Review logged, blocked, challenged and rate-limited requests'
		),
		showPeriod: true,
	},
};

const renderTab = ( key, period ) => {
	switch ( key ) {
		case 'settings':
			return <BotDetectionSettings />;
		case 'logs':
			return <BotDetectionLogs />;
		case 'analytics':
			return <BotDetectionAnalytics period={ period } />;
		default:
			return null;
	}
};

export const AiBotDetection = () => {
	const { activeTab, setActiveTab, period, setPeriod } = useTabbedPage(
		TAB_KEYS,
		{ withPeriod: true }
	);
	const header = HEADER_BY_TAB[ activeTab ];
	const { unlocked, reason, capability, loading } = useGate(
		PAGE_GATES.aiBotDetection.requires
	);
	// A gated screen always re-reads the license, so a just-bought (or
	// cancelled) add-on shows here without the page-load sync's 60s window.
	useGatedPageLicenseSync();

	if ( loading ) {
		return null;
	}

	const tabs = (
		<SegmentedTabs
			tabs={ TABS }
			activeKey={ activeTab }
			onSelect={ setActiveTab }
			label={ __( 'AI Bot Detection tabs' ) }
		/>
	);

	return (
		<PageContainer direction="column">
			{ /* Unlocked, the Analytics tab opens on how the feature works (the
			     design's Analytics board); locked, the intro sits under the
			     header beside the upsell. */ }
			{ ! reason && 'analytics' === activeTab && <AiBotDetectionIntro /> }

			<PageHeader
				title={ header.title }
				subtitle={ header.subtitle }
				period={ period }
				onPeriodChange={ setPeriod }
				showPeriod={ header.showPeriod }
			>
				{ ! reason && tabs }
			</PageHeader>

			{ reason && <AiBotDetectionIntro /> }
			{ reason && tabs }

			<PageErrorBanner feature={ __( 'AI Bot Detection' ) } />

			{ /* Settings writes the edge zone (TM-2909). */ }
			{ showsEdgePendingNotice( 'aiBotDetection', {
				unlocked,
				activeTab,
			} ) && <EdgePendingNotice /> }

			<PageContainer
				direction="column"
				className={ `${ styles.tabContent }${
					reason ? ` ${ styles.tabContentGated }` : ''
				}` }
			>
				<DisabledFieldset disabled={ ! unlocked }>
					<NetworkReadOnly>
						{ renderTab( activeTab, period ) }
					</NetworkReadOnly>
				</DisabledFieldset>
				{ reason && (
					<PremiumUpsellModal
						reason={ reason }
						capability={ capability }
						title={ __( 'Unlock AI Bot Detection' ) }
						subtitle={ __(
							'Detect and mitigate malicious bot traffic'
						) }
						features={ [
							__( 'AI-powered detection' ),
							__( 'Traffic analytics' ),
							__( 'Detection logs' ),
							__( 'Custom rules' ),
							__( 'Bot mitigation' ),
						] }
					/>
				) }
			</PageContainer>
		</PageContainer>
	);
};
