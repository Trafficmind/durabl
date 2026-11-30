import { formatNumberShort } from 'lib/utils';
import { KpiCard, KpiLayouts } from 'components/KpiCard';
import { TrendBadge } from 'components/TrendBadge';
import { PageContainer } from 'components/PageContainer';
import kpiGrid from 'assets/kpiGrid.module.css';
import { useMetricsCards } from './hooks/useMetricsCards';

/**
 * The metric cards (Figma 10914:85008): Logged requests, Challenged, Blocked
 * and Rate limited, each the shared stacked KPI card — the tinted icon, the
 * label and the change against the previous period on one row, the value under
 * them and the sparkline across the card in the tile's tone.
 *
 * @param {Object} props
 * @param {Object} props.analytics `useBotDetectionAnalyticsApi`'s normalized payload
 * @param {string} props.period    selected period, threaded into the sparkline's date formatting
 */
const MetricsCards = ( { analytics, period } ) => {
	const { metrics } = useMetricsCards( { analytics } );

	return (
		<PageContainer wrap="wrap" className={ kpiGrid.content }>
			{ metrics.map(
				( {
					key,
					Icon,
					iconTone,
					title,
					totalNumber,
					trend,
					chartData,
					placeholderVariant,
				} ) => (
					<KpiCard
						key={ key }
						Icon={ Icon }
						iconTone={ iconTone }
						label={ title }
						value={ formatNumberShort( totalNumber ) }
						series={ chartData }
						period={ period }
						delta={
							trend && <TrendBadge trend={ trend } size="lg" />
						}
						layout={ KpiLayouts.STACKED }
						emptyPlaceholder
						placeholderVariant={ placeholderVariant }
						basis="250px"
					/>
				)
			) }
		</PageContainer>
	);
};

export default MetricsCards;
