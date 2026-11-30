import classNames from 'classnames';
import { PageContainer } from 'components/PageContainer';
import { HttpTrafficKpis } from '../components/HttpTrafficKpis';
import { TrafficBreakdown } from '../components/TrafficBreakdown';
import { TrafficCountrySection } from '../components/TrafficCountrySection';
import { TrafficDistribution } from '../components/TrafficDistribution';
import { VisitorsOnline } from '../components/VisitorsOnline';
import { useAdvancedTraffic } from './hooks/useAdvancedTraffic';
import s from '../styles.module.css';

const AdvancedTraffic = ( { period } ) => {
	const { range, metric, setMetric, isInitialized } = useAdvancedTraffic( {
		period,
	} );

	return (
		<PageContainer
			direction="column"
			className={ classNames( 'printable-content', s.content ) }
		>
			<HttpTrafficKpis
				period={ range }
				isInitialized={ isInitialized }
				activeMetric={ metric }
				onSelectMetric={ setMetric }
			/>

			<PageContainer wrap="wrap" className={ s.distRow }>
				<TrafficDistribution
					period={ range }
					metric={ metric }
					isInitialized={ isInitialized }
				/>
				<VisitorsOnline isInitialized={ isInitialized } />
			</PageContainer>

			<TrafficCountrySection
				period={ range }
				metric={ metric }
				isInitialized={ isInitialized }
			/>

			<TrafficBreakdown
				period={ range }
				metric={ metric }
				isInitialized={ isInitialized }
			/>
		</PageContainer>
	);
};

export default AdvancedTraffic;
