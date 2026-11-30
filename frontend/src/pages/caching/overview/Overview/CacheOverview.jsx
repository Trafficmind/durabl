import { DEFAULT_PERIOD } from 'constants/periods';
import { KeyMetrics } from '../components/KeyMetrics';
import { CacheStatusDonut } from '../components/CacheStatusDonut';
import { ActivityOverview } from '../components/ActivityOverview';
import { DynamicCacheTimeline } from '../components/DynamicCacheTimeline';
import { TrafficSource } from '../components/TrafficSource';
import { CachedRequestsBreakdown } from '../components/CachedRequestsBreakdown';
import { useCacheOverview } from './hooks/useCacheOverview';
import { __ } from 'lib/i18n';
import { PageContainer } from 'components/PageContainer';
import { DomainLinkNotice } from 'components/DomainLinkNotice';

import styles from './styles.module.css';

export const CacheOverview = ( { period = DEFAULT_PERIOD } ) => {
	const { viewMode, setViewMode, notProxied } = useCacheOverview( period );

	// The edge serves none of the sites yet, so it has measured nothing: each card
	// says its data is unavailable rather than "nothing cached"
	// (`dataUnavailable()`), and the notice names the step left — the same layout
	// as an unlinked domain.
	return (
		<PageContainer
			direction="column"
			className={ `printable-content ${ styles.overview }` }
		>
			{ notProxied && (
				<DomainLinkNotice
					text={ __( 'Proxy your domain to use Caching' ) }
					action={ __( 'Finish domain setup' ) }
				/>
			) }

			<div className={ styles.kpiRow }>
				<KeyMetrics
					period={ period }
					viewMode={ viewMode }
					onViewModeChange={ setViewMode }
					className={ styles.kpiTabs }
				/>
				<CacheStatusDonut period={ period } viewMode={ viewMode } />
			</div>

			<ActivityOverview period={ period } viewMode={ viewMode } />

			<PageContainer wrap="wrap">
				{ /* The design's split of the row: the timeline takes 705 of 1425px. */ }
				<DynamicCacheTimeline period={ period } basis="49.5%" />
				<TrafficSource period={ period } basis="calc(50.5% - 20px)" />
			</PageContainer>

			<CachedRequestsBreakdown period={ period } viewMode={ viewMode } />
		</PageContainer>
	);
};
