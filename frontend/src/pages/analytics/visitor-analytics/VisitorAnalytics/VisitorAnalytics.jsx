import { __ } from 'lib/i18n';

import { VisitorKpis } from '../components/VisitorKpis';
import { VisitorSessions } from '../components/VisitorSessions';
import { VisitorCountrySection } from '../components/VisitorCountrySection';
import { VisitSourcesBreakdown } from '../components/VisitSourcesBreakdown';
import { CoreWebVitalsPage } from '../components/CoreWebVitalsPage';
import { useVisitorAnalytics } from './hooks/useVisitorAnalytics';
import { PageContainer } from 'components/PageContainer';

// Every section title reflects the selected KPI; only the titles change — the
// new design is otherwise identical across Visits / Page Views / Page load
// time. Wording matches the legacy per-metric detail pages.
const VIEW_LABELS = {
	visits: {
		session: __( 'Visitor sessions' ),
		sessionSubtitle: __(
			'Track visitor sessions by the selected category'
		),
		mapTitle: __( 'Overall visits' ),
		mapSubtitle: __( 'View visitor sessions by region' ),
		rankTitle: __( 'Visitor activity' ),
		rankSubtitle: __( 'See which countries generate the most visits' ),
		breakdownTitle: __( 'Visit source breakdown' ),
		breakdownSubtitle: __(
			'Compare visitor sessions across key categories'
		),
		emptyTitle: __( 'No visits yet' ),
		emptyDescription: __(
			'Visits will appear when your site receives traffic'
		),
	},
	page_views: {
		session: __( 'Page Views' ),
		sessionSubtitle: __(
			'Track where views originate and how users connect to reveal engagement across every touchpoint'
		),
		mapTitle: __( 'Overall Page Views' ),
		mapSubtitle: __( 'Worldwide page views distribution' ),
		rankTitle: __( 'View Count' ),
		rankSubtitle: __( 'Top countries by page views' ),
		breakdownTitle: __( 'View Sources Breakdown' ),
		breakdownSubtitle: __(
			'Analyze page views across different dimensions'
		),
		emptyTitle: __( 'No page views yet' ),
		emptyDescription: __(
			'Page views will appear when your site receives traffic'
		),
	},
	page_load_time: {
		session: __( 'Load Time Insights' ),
		sessionSubtitle: __(
			'Track end-user load times and detect performance issues across the entire delivery path, from edge to origin'
		),
		mapTitle: __( 'Overall Load Time' ),
		mapSubtitle: __( 'Worldwide load time distribution' ),
		rankTitle: __( 'Load Time Distribution' ),
		rankSubtitle: __( 'Top countries by load time' ),
		breakdownTitle: __( 'Source-Based Performance' ),
		breakdownSubtitle: __(
			'Analyze load time across different dimensions'
		),
		emptyTitle: __( 'No load time data yet' ),
		emptyDescription: __(
			'Page load times will appear when your site receives traffic'
		),
	},
};

/**
 * Visitor Analytics tab. Period + Print live in the shared page header. The KPI
 * row is always shown; Visits is selected on load. Selecting Visits, Page Views
 * or Page load time keeps the new dashboard (only the Visitor Sessions title
 * changes); selecting Core Web Vitals shows the legacy Core Web Vitals page.
 * @param {Object} root0
 * @param {string} root0.period page-level selected period.
 */
export const VisitorAnalytics = ( { period } ) => {
	const {
		isInitialized,
		viewMode,
		setViewMode,
		vitals,
		visitsCount,
		viewsCount,
		pageLoadCount,
	} = useVisitorAnalytics( { period } );

	const labels = VIEW_LABELS[ viewMode ] ?? VIEW_LABELS.visits;

	return (
		<PageContainer direction="column">
			<VisitorKpis
				visits={ visitsCount }
				pageViews={ viewsCount }
				pageLoadTime={ pageLoadCount }
				vitals={ vitals }
				period={ period }
				activeView={ viewMode }
				onSelectView={ setViewMode }
			/>

			{ viewMode === 'core_web_vitals' ? (
				<CoreWebVitalsPage
					period={ period }
					isInitialized={ isInitialized }
				/>
			) : (
				<>
					<VisitorSessions
						period={ period }
						title={ labels.session }
						subtitle={ labels.sessionSubtitle }
						emptyTitle={ labels.emptyTitle }
						emptyDescription={ labels.emptyDescription }
						metric={ viewMode }
						isInitialized={ isInitialized }
					/>

					<VisitorCountrySection
						period={ period }
						metric={ viewMode }
						isInitialized={ isInitialized }
						mapTitle={ labels.mapTitle }
						mapSubtitle={ labels.mapSubtitle }
						rankTitle={ labels.rankTitle }
						rankSubtitle={ labels.rankSubtitle }
						rankEmptyTitle={ labels.emptyTitle }
						rankEmptyDescription={ labels.emptyDescription }
					/>

					<VisitSourcesBreakdown
						period={ period }
						title={ labels.breakdownTitle }
						subtitle={ labels.breakdownSubtitle }
						metric={ viewMode }
						isInitialized={ isInitialized }
					/>
				</>
			) }
		</PageContainer>
	);
};
