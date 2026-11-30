import { __, sprintf } from 'lib/i18n';

import { PageHeader } from 'components/PageHeader';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { useCurrentDomain } from 'hooks/useCurrentDomain';
import { useTabbedPage } from 'hooks/useTabbedPage';
import { useOwaspGroupRequest } from 'hooks/useOwaspGroupRequest';
import { WafStatus } from './waf-status';
import WafRules from './waf-rules/WafRules';
import CustomRules from './custom-rules/CustomRules';
import RateLimiting from './rate-limiting/RateLimiting';
import Advanced from './advanced/Advanced';
import Events from './events/Events';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';

const TABS = [
	{ key: 'waf-rules', label: __( 'WAF Rules' ) },
	{ key: 'custom-rules', label: __( 'Custom Rules' ) },
	{ key: 'rate-limiting', label: __( 'Rate Limiting' ) },
	{ key: 'advanced', label: __( 'Advanced' ) },
	{ key: 'events', label: __( 'Events' ) },
];

// Tab keys double as the `?subpage=` slug used to deep-link a tab
// (e.g. `?page=durabl-waf&subpage=custom-rules`). The first is the
// default tab and carries no param.
const TAB_KEYS = TABS.map( ( tab ) => tab.key );

const renderTab = ( key, period ) => {
	switch ( key ) {
		case 'waf-rules':
			return <WafRules />;
		case 'custom-rules':
			return <CustomRules />;
		case 'rate-limiting':
			return <RateLimiting />;
		case 'advanced':
			return <Advanced />;
		case 'events':
			return <Events period={ period } />;
		default:
			return null;
	}
};

export const Waf = () => {
	const {
		activeTab,
		setActiveTab,
		period: eventsPeriod,
		setPeriod: setEventsPeriod,
	} = useTabbedPage( TAB_KEYS, { withPeriod: true } );
	useOwaspGroupRequest( () => setActiveTab( 'waf-rules' ) );
	const { domain } = useCurrentDomain();

	// Each tab swaps the shared header's title/subtitle. Only Events has a time
	// dimension, so the period pill shows there (and drives its queries); the
	// other tabs hide it.
	const headerByTab = {
		'waf-rules': {
			title: __( 'OWASP Core Rule Set' ),
			subtitle: __(
				'Manage OWASP rules to detect or block common web attacks'
			),
		},
		'custom-rules': {
			title: __( 'Custom Rules' ),
			subtitle: __( 'Create firewall rules using custom conditions' ),
		},
		'rate-limiting': {
			title: __( 'Rate Limiting' ),
			subtitle: __(
				'Limit request rates to reduce brute-force attempts and abuse'
			),
		},
		advanced: {
			title: __( 'IP Access List' ),
			subtitle: __(
				'Allow or block requests using source IP address rules'
			),
		},
		events: {
			// translators: %s: domain name
			title: sprintf( __( 'Firewall events for %s' ), domain ),
			subtitle: __( 'Review blocked, challenged and allowed requests' ),
		},
	};
	const header = headerByTab[ activeTab ];

	return (
		<PageContainer direction="column">
			<WafStatus />
			<PageHeader
				title={ header.title }
				subtitle={ header.subtitle }
				showPeriod={ activeTab === 'events' }
				period={ eventsPeriod }
				onPeriodChange={ setEventsPeriod }
			>
				<SegmentedTabs
					tabs={ TABS }
					activeKey={ activeTab }
					onSelect={ setActiveTab }
					label={ __( 'Web Firewall tabs' ) }
				/>
			</PageHeader>

			<PageErrorBanner />

			{ renderTab( activeTab, eventsPeriod ) }
		</PageContainer>
	);
};
