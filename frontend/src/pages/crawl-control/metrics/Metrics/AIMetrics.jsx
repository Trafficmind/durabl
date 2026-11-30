import MetricsSection from '../../common/MetricsSection';
import AIReferralTraffic from '../components/AIReferralTraffic';
import AllowedTrafficOverTimeSection from '../components/AllowedTrafficOverTimeSection';
import StatusCodeTraffic from '../components/StatusCodeTraffic';
import PathsTableSection from '../components/PathsTableSection';
import { useAIMetrics } from './hooks/useAIMetrics';

export const AIMetrics = ( { period, filters } ) => {
	const { totalRequestsStats } = useAIMetrics( { period, filters } );

	return (
		<>
			<MetricsSection
				totalRequestsStats={ totalRequestsStats }
				period={ period }
			/>

			<AIReferralTraffic filters={ filters } period={ period } />

			<AllowedTrafficOverTimeSection
				filters={ filters }
				period={ period }
			/>

			<StatusCodeTraffic filters={ filters } period={ period } />

			<PathsTableSection filters={ filters } period={ period } />
		</>
	);
};
