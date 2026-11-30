import { __ } from 'lib/i18n';

import { DEFAULT_PERIOD } from 'constants/periods';
import { PageCard } from 'components/PageCard';
import {
	FileTextIcon,
	HardDriveAltIcon,
	DatabaseIcon,
	RefreshCwIcon,
} from 'assets/icons';
import { CdnStatCard } from '../components/CdnStatCard';
import { CdnActivityChart } from '../components/CdnActivityChart';
import { CdnBandwidthChart } from '../components/CdnBandwidthChart';
import { useCdnStatistics } from './hooks/useCdnStatistics';
import { PageContainer } from 'components/PageContainer';

import styles from './styles.module.css';

const KPI_ICONS = {
	files: <FileTextIcon size={ 18 } />,
	volumes: <HardDriveAltIcon size={ 18 } strokeWidth={ 1.3 } />,
	size: <DatabaseIcon size={ 18 } strokeWidth={ 1.3 } />,
	refresh: <RefreshCwIcon size={ 18 } viewBox="-1.75 -1.75 18 18" />,
};

const CdnStatistics = ( { period = DEFAULT_PERIOD } ) => {
	const { kpis, activityData, bandwidthData, isError } =
		useCdnStatistics( period );

	// No loading swap: the tiles render dashed placeholders and the charts
	// their No-Data state at full height, so the page doesn't jump on reload.
	return (
		<>
			<PageCard
				className={ styles.card }
				contentClassName={ styles.tiles }
				divided={ false }
				title={ __( 'Traffic source' ) }
				subtitle={ __(
					'Track storage, file synchronization and bandwidth usage'
				) }
			>
				{ kpis.map( ( kpi ) => (
					<CdnStatCard
						key={ kpi.key }
						icon={ KPI_ICONS[ kpi.key ] }
						label={ kpi.label }
						value={ kpi.value }
					/>
				) ) }
			</PageCard>

			<PageContainer>
				<CdnActivityChart
					data={ activityData }
					unavailable={ isError }
				/>
				<CdnBandwidthChart
					data={ bandwidthData }
					unavailable={ isError }
				/>
			</PageContainer>
		</>
	);
};

export default CdnStatistics;
