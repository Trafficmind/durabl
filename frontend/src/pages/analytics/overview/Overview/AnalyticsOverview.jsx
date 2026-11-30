import { PageContainer } from 'components/PageContainer';
import { RequestsByCountry } from '../components/RequestsByCountry';
import { RequestAnalytics } from '../components/RequestAnalytics';
import { TrafficActivity } from '../components/TrafficActivity';
import { DataTransferAnalytics } from '../components/DataTransferAnalytics';
import { useOverview } from './hooks/useOverview';

export const AnalyticsOverview = ( { period } ) => {
	const {
		isInitialized,
		bandwidthUnlocked,
		bandwidthUpgradeReason,
		bandwidthUpgradeCapability,
		bandwidthShowPreview,
	} = useOverview();

	return (
		<PageContainer direction="column">
			{ /* Traffic Analytics left, Top Countries right (Figma). The mode
			     switches live in the header's Quick settings. */ }
			<PageContainer>
				<RequestAnalytics
					period={ period }
					isInitialized={ isInitialized }
				/>
				<RequestsByCountry
					period={ period }
					isInitialized={ isInitialized }
				/>
			</PageContainer>

			<TrafficActivity
				period={ period }
				isInitialized={ isInitialized }
			/>

			<DataTransferAnalytics
				period={ period }
				isInitialized={ isInitialized }
				locked={ ! bandwidthUnlocked }
				upgradeReason={ bandwidthUpgradeReason }
				upgradeCapability={ bandwidthUpgradeCapability }
				showPreview={ bandwidthShowPreview }
			/>
		</PageContainer>
	);
};
