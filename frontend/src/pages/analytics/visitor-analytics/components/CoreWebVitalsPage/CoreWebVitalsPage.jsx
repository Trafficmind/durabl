import { CoreWebVitalsSummary } from './components/CoreWebVitalsSummary';
import { CoreWebVitalsTrend } from './components/CoreWebVitalsTrend';
import { LCPElementsTable } from './components/LCPElementsTable';
import { PerformanceBreakdown } from './components/PerformanceBreakdown';

export const CoreWebVitalsPage = ( { period, isInitialized = false } ) => {
	return (
		<>
			<CoreWebVitalsSummary
				period={ period }
				isInitialized={ isInitialized }
			/>

			<CoreWebVitalsTrend
				period={ period }
				isInitialized={ isInitialized }
			/>

			<LCPElementsTable
				period={ period }
				isInitialized={ isInitialized }
			/>

			<PerformanceBreakdown
				period={ period }
				isInitialized={ isInitialized }
			/>
		</>
	);
};
