import { __ } from 'lib/i18n';

import { PageHeader } from 'components/PageHeader';
import { AnalyticsSourceNote } from 'components/AnalyticsSourceNote';
import { canManageNetwork } from 'lib/networkScope';
import { QuickSettings } from './overview/components/QuickSettings';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { AnalyticsOverview } from './overview/index';
import AdvancedTraffic from './real-time-http/index';
import { SecurityEvents } from './security-events/index';
import { VisitorAnalytics } from './visitor-analytics/index';
import { useAnalytics } from './hooks/useAnalytics';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';

const TABS = [
	{ key: 'overview', label: __( 'Overview' ) },
	{ key: 'realtime', label: __( 'Real-time HTTP' ) },
	{ key: 'security', label: __( 'Security Events' ) },
	{ key: 'visitors', label: __( 'Visitor Analytics' ) },
];

// Tab keys double as the `?subpage=` slug used to deep-link a tab.
const TAB_KEYS = TABS.map( ( tab ) => tab.key );

// Overview is being rebuilt for the new design; the other tabs keep their
// existing implementations for now.
const renderTab = ( key, period ) => {
	switch ( key ) {
		case 'overview':
			return <AnalyticsOverview period={ period } />;
		case 'realtime':
			return <AdvancedTraffic period={ period } />;
		case 'security':
			return <SecurityEvents period={ period } />;
		case 'visitors':
			return <VisitorAnalytics period={ period } />;
		default:
			return null;
	}
};

export const Analytics = () => {
	const { activeTab, setActiveTab, period, setPeriod } =
		useAnalytics( TAB_KEYS );

	return (
		<PageContainer direction="column">
			<PageHeader
				title={ __( 'HTTP Traffic' ) }
				subtitle={ __(
					'Monitor incoming traffic and security events'
				) }
				period={ period }
				onPeriodChange={ setPeriod }
				note={ <AnalyticsSourceNote withLocal="partial" /> }
				actions={
					<>
						{ /* Overview only, and mount-gated: its switches write to
						     the shared edge zone, and the gate keeps their
						     queries from running too. */ }
						{ activeTab === 'overview' && canManageNetwork() && (
							<QuickSettings />
						) }
					</>
				}
				printClass={
					activeTab === 'security' || activeTab === 'visitors'
						? 'printable-content'
						: undefined
				}
			>
				<SegmentedTabs
					tabs={ TABS }
					activeKey={ activeTab }
					onSelect={ setActiveTab }
					label={ __( 'HTTP Traffic sections' ) }
				/>
			</PageHeader>

			<PageErrorBanner />

			{ renderTab( activeTab, period ) }
		</PageContainer>
	);
};
