import { __ } from 'lib/i18n';
import { formatBytes } from 'lib/format';

import { AreaChartCard } from 'components/AreaChartCard';
import { DonutChart } from 'components/DonutChart';
import { NoData } from 'components/NoData';
import { useDataTransferAnalytics } from './hooks/useDataTransferAnalytics';
import { PageContainer } from 'components/PageContainer';
import { PageCard } from 'components/PageCard';
import { PremiumBadge } from 'components/PremiumBadge';
import { PremiumLockSection } from 'components/PremiumLockSection';

import styles from './styles.module.css';

// Decorative axes for the empty Bandwidth chart (Figma) — same placeholder as
// the Traffic Activity Network Flow view, with bare numbers like the live axis.
const BANDWIDTH_PLACEHOLDER_Y_AXIS = [ '5', '4', '3', '2', '1', '0' ];
const BANDWIDTH_PLACEHOLDER_X_AXIS = [
	'00:00',
	'04:00',
	'08:00',
	'12:00',
	'16:00',
	'20:00',
];

// The chart's floor in the card's 400px (Figma): 16 padding + 47 header + 16
// gap + 1 divider + 16 gap + 43 stacked legend + 16 gap + 229 chart + 16
// padding. The chart fills whatever the row gives the card beyond that — when
// Bandwidth saved's subtitle wraps on a narrow screen — instead of leaving a
// band of empty card under it.
const CHART_HEIGHT = 229;

export const DataTransferAnalytics = ( {
	period,
	isInitialized = false,
	locked = false,
	upgradeReason = null,
	upgradeCapability = null,
	showPreview = false,
} ) => {
	const {
		chartUnavailable,
		savedUnavailable,
		bandwidthData,
		bandwidthSeriesKeys,
		bandwidthLegend,
		colorByLabel,
		yAxis,
		savedItems,
		savedTotal,
		savedPercent,
		isEmpty,
	} = useDataTransferAnalytics( { period, isInitialized } );

	return (
		<PageContainer>
			{ /* Only the cached/uncached share is a Caching feature. */ }
			<PremiumLockSection
				className={ styles.savedSection }
				locked={ locked }
				reason={ upgradeReason }
				capability={ upgradeCapability }
				title={ __( 'Bandwidth saved' ) }
				description={ __( 'Track cache savings' ) }
			>
				<PageCard
					title={ __( 'Bandwidth saved' ) }
					actions={ showPreview && <PremiumBadge /> }
					subtitle={ __(
						'Estimate origin bandwidth saved through caching'
					) }
					basis="auto"
					contentClassName={ styles.content }
				>
					{ savedUnavailable ? (
						// A failed read is "Data unavailable", not a confident
						// "0% Saved"; it fills what the donut and legend would, so
						// the card keeps its size.
						<div className={ styles.unavailable }>
							<div className={ styles.fill }>
								<NoData unavailable />
							</div>
						</div>
					) : (
						<DonutChart
							items={ savedItems }
							total={ savedTotal }
							centerValue={ savedPercent }
							centerLabel={ __( 'Saved' ) }
						/>
					) }
				</PageCard>
			</PremiumLockSection>

			<AreaChartCard
				title={ __( 'Bandwidth' ) }
				subtitle={ __( 'Group requests by WAF risk score' ) }
				basis="764px"
				legend={ bandwidthLegend }
				legendFormatCount={ formatBytes }
				isEmpty={ isEmpty }
				emptyTitle={ __( 'No HTTP requests yet' ) }
				emptyDescription={ __(
					'Traffic events will appear here when available'
				) }
				emptyProps={ {
					unavailable: chartUnavailable,
					yAxisLabels: BANDWIDTH_PLACEHOLDER_Y_AXIS,
					xAxisLabels: BANDWIDTH_PLACEHOLDER_X_AXIS,
				} }
				fillHeight={ CHART_HEIGHT }
				data={ bandwidthData }
				seriesKeys={ bandwidthSeriesKeys }
				colorByLabel={ colorByLabel }
				standardAxes
				chartProps={ {
					formatterType: 'bytes',
					yTickFormatter: yAxis.formatter,
					yTicks: yAxis.ticks,
					yDomain: yAxis.domain,
					margin: { top: 8, right: 0 },
				} }
			/>
		</PageContainer>
	);
};
