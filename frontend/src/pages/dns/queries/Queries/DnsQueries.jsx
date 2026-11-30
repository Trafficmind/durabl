import DnsKeyMetrics from '../components/DnsKeyMetrics';
import DnsTrafficAnalytics from '../components/DnsTrafficAnalytics';
import DnsQueriesOverview from '../components/DnsQueriesOverview';
import DnsGlobalTrafficMap from '../components/DnsGlobalTrafficMap';
import DnsTrafficBreakdown from '../components/DnsTrafficBreakdown';
import { useDnsQueries } from './hooks/useDnsQueries';
import { PageContainer } from 'components/PageContainer';

const DnsQueries = ( { period, items, onItemsChange } ) => {
	const { unavailable, analyticsData, isInitialized, key, setKey } =
		useDnsQueries( { period, items } );

	return (
		<PageContainer direction="column" className="printable-content">
			<DnsKeyMetrics period={ period } isInitialized={ isInitialized } />

			<DnsTrafficAnalytics
				type={ key }
				onTypeChange={ setKey }
				period={ period }
				isInitialized={ isInitialized }
			/>

			<DnsGlobalTrafficMap
				datacenterCounts={ analyticsData.datacenter_counts || [] }
				unavailable={ unavailable }
			/>

			<DnsTrafficBreakdown
				transportProtocol={ analyticsData.transport_protocol || [] }
				ipVersion={ analyticsData.ip_version_counts || [] }
				responseCode={ analyticsData.response_code || [] }
				unavailable={ unavailable }
			/>

			<DnsQueriesOverview
				data={ analyticsData }
				items={ items }
				handleItemsChange={ onItemsChange }
				unavailable={ unavailable }
			/>
		</PageContainer>
	);
};

export default DnsQueries;
