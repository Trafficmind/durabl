import { formatNumberShort } from 'lib/utils';
import { KpiCard } from 'components/KpiCard';
import { TrendBadge } from 'components/TrendBadge';
import MiniChart from 'components/MiniChart';
import { PlaceholderCurve } from 'components/ChartPlaceholder';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { useMetricsSection } from './hooks/useMetricsSection';
import { PageContainer } from 'components/PageContainer';
import { TruncatedLabel } from 'components/TruncatedLabel';

import styles from './styles.module.css';

// One decorative curve per card so the empty row doesn't read as four copies of
// the same shape (mirrors the AI-bot-detection metrics cards).
const PLACEHOLDER_VARIANTS = [ 'rise', 'hump', 'ripple', 'valley' ];

// The chart band under the value: Figma's 118px body less the label row (26),
// the value (29) and the two 8px gaps.
const CHART_HEIGHT = 47;

// Four standalone KPI tiles (Figma 10914:83459). The shared KpiCard draws the
// card; its body is the design's own: the label with the trend at the row's
// end, the value under it and a full-width chart below both, where the card's
// default layout puts the sparkline beside the value.
const MetricsSection = ( { totalRequestsStats, period } ) => {
	const { metrics } = useMetricsSection( { totalRequestsStats } );

	return (
		<PageContainer className={ styles.cardRow }>
			{ metrics.map(
				(
					{ icon: Icon, title, totalNumber, trend, chartData },
					index
				) => (
					<KpiCard key={ title } basis="340px">
						<div className={ styles.body }>
							<div className={ styles.head }>
								<div className={ styles.labelRow }>
									<span className={ styles.iconBox }>
										<Icon size={ 18 } />
									</span>
									<TruncatedLabel
										bare
										className={ styles.label }
										text={ title }
									/>
								</div>
								<TrendBadge
									trend={ trend }
									hideSame
									size="lg"
								/>
							</div>
							<span className={ styles.value }>
								{ formatNumberShort( totalNumber ) }
							</span>
							<div className={ styles.chart }>
								{ hasNonZeroValue( chartData, [ 'value' ] ) ? (
									<MiniChart
										data={ chartData }
										period={ period }
										width="100%"
										height={ CHART_HEIGHT }
										tooltipLabel={ title }
									/>
								) : (
									<PlaceholderCurve
										variant={
											PLACEHOLDER_VARIANTS[
												index %
													PLACEHOLDER_VARIANTS.length
											]
										}
									/>
								) }
							</div>
						</div>
					</KpiCard>
				)
			) }
		</PageContainer>
	);
};

export default MetricsSection;
