import { useState } from '@wordpress/element';
import { __ } from 'lib/i18n';

import { PageHeader } from 'components/PageHeader';
import { CrawlReportSourceNote } from 'components/CrawlReportSourceNote';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { useTabbedPage } from 'hooks/useTabbedPage';
import { canManageNetwork } from 'lib/networkScope';
import { tabsForScope } from 'lib/tabScope';
import { HeaderFilters } from './common/HeaderFilters';
import { CrawlControlOverview } from './overview';
import { QuickSettings } from './overview/components/QuickSettings';
import { AICrawlers } from './crawlers';
import { AIMetrics } from './metrics';
import { RobotsTXT } from './robots';
import { AICrawlSettings } from './settings';
import { EMPTY_FILTERS } from './constants';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';

import styles from './styles.module.css';

const TABS = [
	{ key: 'overview', label: __( 'Overview' ) },
	{ key: 'crawlers', label: __( 'Crawlers' ) },
	{ key: 'metrics', label: __( 'Metrics' ) },
	{ key: 'robots', label: __( 'Robots.txt' ) },
	{ key: 'settings', label: __( 'Settings' ) },
];

// Tab keys double as the `?subpage=` slug used to deep-link a tab
// (e.g. `?page=durabl-crawl-control&subpage=robots`). Overview, the first
// tab, is the default and carries no param.
// What a subsite keeps: the reporting. Robots.txt and Settings describe the zone
// rather than a blog — a subfolder network serves exactly one `robots.txt`, at
// the network root, and the crawler response policy is written to the shared
// edge — and their routes require `manage_network_options` for reads too, so
// mounting either here would only fetch a 403.
const SUBSITE_TABS = [ 'overview', 'crawlers', 'metrics' ];

const renderTab = ( key, period, filters, onTabSelect ) => {
	switch ( key ) {
		case 'overview':
			// No Filters button on Overview (its header has Quick settings), so
			// it reads none — a filter set on Metrics must not narrow it unseen.
			return (
				<CrawlControlOverview
					period={ period }
					filters={ EMPTY_FILTERS }
					onTabSelect={ onTabSelect }
				/>
			);
		case 'crawlers':
			return <AICrawlers period={ period } onTabSelect={ onTabSelect } />;
		case 'metrics':
			return <AIMetrics period={ period } filters={ filters } />;
		case 'robots':
			return <RobotsTXT period={ period } />;
		case 'settings':
			return <AICrawlSettings />;
		default:
			return null;
	}
};

export const CrawlControl = () => {
	const tabs = tabsForScope( TABS, canManageNetwork(), SUBSITE_TABS );
	// A `?subpage=` naming a tab this screen does not have falls back to the first
	// tab it does, so a bookmarked network URL cannot land a subsite on an empty page.
	const { activeTab, setActiveTab, period, setPeriod } = useTabbedPage(
		tabs.map( ( tab ) => tab.key ),
		{ withPeriod: true }
	);
	const [ filters, setFilters ] = useState( EMPTY_FILTERS );

	// "View Metrics" on a Crawlers-tab row deep-links here with a payload —
	// write straight into the same page-level filters Metrics now reads via
	// the header Filters panel, so no separate seed/consume dance is needed.
	const handleTabSelect = ( key, payload ) => {
		setActiveTab( key );
		if ( 'metrics' === key && payload ) {
			setFilters( ( prev ) => ( {
				...prev,
				...( payload.crawler && { crawler: payload.crawler } ),
				...( payload.company && { company: payload.company } ),
			} ) );
		}
	};

	return (
		<PageContainer direction="column">
			<PageHeader
				title={ __( 'Crawl Control' ) }
				subtitle={ __( 'Monitor AI crawlers and manage their access' ) }
				period={ period }
				onPeriodChange={ setPeriod }
				// Settings has no time dimension — no period selector there.
				showPeriod={ activeTab !== 'settings' }
				// The note, not an action: once the header row wraps it goes
				// above the buttons, so Quick settings stays beside the period
				// instead of on the note's line with the period wrapped below.
				note={
					<CrawlReportSourceNote
						showControl={ activeTab !== 'settings' }
					/>
				}
				afterPeriod={
					activeTab === 'overview' &&
					canManageNetwork() && <QuickSettings />
				}
				filtersContent={
					// Overview has Quick settings in its place, the Crawlers and
					// Robots.txt tabs own their own Filters button inside their
					// section, and Settings has no filters — so the page-header
					// one is Metrics' alone.
					activeTab === 'overview' ||
					activeTab === 'crawlers' ||
					activeTab === 'robots' ||
					activeTab === 'settings'
						? undefined
						: ( close ) => (
								<HeaderFilters
									period={ period }
									applied={ filters }
									onApply={ setFilters }
									onClose={ close }
								/>
						  )
				}
			>
				<SegmentedTabs
					tabs={ tabs }
					activeKey={ activeTab }
					onSelect={ handleTabSelect }
					label={ __( 'Crawl Control sections' ) }
				/>
			</PageHeader>

			<PageErrorBanner feature={ __( 'Crawl Control' ) } />

			<PageContainer direction="column" className={ styles.tabContent }>
				{ renderTab( activeTab, period, filters, handleTabSelect ) }
			</PageContainer>
		</PageContainer>
	);
};
