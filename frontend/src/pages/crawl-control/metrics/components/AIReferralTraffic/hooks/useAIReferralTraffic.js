import { useState, useMemo } from '@wordpress/element';
import { useAIReferralTrafficQuery } from '../../../hooks/useMetricsApi';
import { useCrawlersSummaryQuery } from '../../../../hooks/useCrawlersApi';
import { AI_REFERRAL_TRAFFIC_FILTER } from '../../../constants';
import { buildFilterParams } from '../../../../utils';
import { referralCards } from './referralCards';

export const useAIReferralTraffic = ( { filters, period } ) => {
	const [ trafficFilter, setTrafficFilter ] = useState(
		AI_REFERRAL_TRAFFIC_FILTER.SOURCES
	);

	const params = {
		domainId: null,
		limit: 5,
		period,
		metric_type: trafficFilter,
		...buildFilterParams( filters ),
	};

	const isSourcesTrafficFilter =
		trafficFilter === AI_REFERRAL_TRAFFIC_FILTER.SOURCES;

	const referralQuery = useAIReferralTrafficQuery( params );
	const items = referralQuery.data?.data;
	// Only a report that answered may read as a period without referrals.
	const answered = ! referralQuery.isError && Array.isArray( items );
	const measured =
		answered && items.some( ( item ) => ( item?.series ?? [] ).length > 0 );

	// A period without referrals keeps its operator cards: the crawler summary
	// (the Overview's read, same parameters) names the companies, and is read
	// only once the report has answered without a series.
	const summaryQuery = useCrawlersSummaryQuery(
		{ domainId: null, period, ...buildFilterParams( filters ) },
		{ enabled: answered && ! measured }
	);
	const companyStats = answered
		? summaryQuery.data?.data?.company_stats
		: null;

	const cards = useMemo(
		() =>
			referralCards(
				items,
				( Array.isArray( companyStats ) ? companyStats : [] ).map(
					( company ) => company?.company
				)
			),
		[ items, companyStats ]
	);

	return {
		unavailable: referralQuery.isError,
		isSourcesTrafficFilter,
		setFilterToSources: () =>
			setTrafficFilter( AI_REFERRAL_TRAFFIC_FILTER.SOURCES ),
		setFilterToDestinations: () =>
			setTrafficFilter( AI_REFERRAL_TRAFFIC_FILTER.DESTINATIONS ),
		cards,
	};
};
