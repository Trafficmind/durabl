import SummarySection from '../components/SummarySection';
import MetricsSection from '../../common/MetricsSection';
import CrawlersSection from '../components/CrawlersSection';
import { useAIOverview } from './hooks/useAIOverview';

export const CrawlControlOverview = ( { period, filters, onTabSelect } ) => {
	const {
		summaryUnavailable,
		crawlersUnavailable,
		totalRequestsStats,
		companyStats,
		mostCrawledPath,
		topStatusCode,
		isSummaryLoading,
		isTotalStatsLoading,
	} = useAIOverview( { period, filters } );
	const topReferralCompany = companyStats.reduce(
		( top, company ) =>
			company.total_referrals > ( top?.total_referrals ?? 0 )
				? company
				: top,
		null
	);

	return (
		<>
			{ /* Standalone KPI tiles (Figma): no titled card and no "View
			     all" — the Metrics tab is in the tab bar above. */ }
			<MetricsSection
				totalRequestsStats={ totalRequestsStats }
				period={ period }
			/>
			<SummarySection
				totalRequests={
					totalRequestsStats?.total_requests?.total_requests ?? 0
				}
				trendTotal={ totalRequestsStats?.trend_total }
				topCrawlerCompany={ companyStats?.[ 0 ] }
				topReferralCompany={ topReferralCompany }
				mostCrawledPath={ mostCrawledPath }
				topStatusCode={ topStatusCode }
				isLoading={ isSummaryLoading || isTotalStatsLoading }
				unavailable={ summaryUnavailable }
			/>

			<CrawlersSection
				crawlersSummary={ companyStats }
				isLoading={ isSummaryLoading }
				unavailable={ crawlersUnavailable }
				onArrowClick={ () => onTabSelect?.( 'crawlers' ) }
				onCardClick={ ( company ) =>
					onTabSelect?.( 'metrics', { company } )
				}
			/>
		</>
	);
};
