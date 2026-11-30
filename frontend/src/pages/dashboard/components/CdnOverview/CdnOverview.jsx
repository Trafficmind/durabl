import { __, sprintf } from 'lib/i18n';
import { token } from 'lib/colors';

import { ColumnChartPlaceholder } from 'components/ChartPlaceholder';
import { ChartTooltip } from 'components/ChartTooltip';
import { ColumnGraphic } from 'components/graphics/ColumnGraphic';
import { PremiumBadge } from 'components/PremiumBadge';
import { StatusDot } from 'components/StatusDot';
import { useCdnOverview } from './hooks/useCdnOverview';
import { formatBytes } from 'lib/format';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

// Static status rows — labels + their indicator-dot colours from Figma.
const STATS = [
	{ key: 'volumes', label: __( 'Volumes' ), color: token( 'bg-pink' ) },
	{
		key: 'totalFiles',
		label: __( 'Total files' ),
		color: token( 'bg-caution' ),
	},
	{
		key: 'filesSize',
		label: __( 'Total size' ),
		color: token( 'bg-accent' ),
	},
	{
		key: 'refreshRequired',
		label: __( 'Refresh required' ),
		color: token( 'bg-success' ),
	},
];

const BAR_COLOR = token( 'bg-accent' );
const BAR_SIZE = 20;

const renderTooltip = ( { active, payload } ) => {
	const bar = payload?.[ 0 ]?.payload;
	if ( ! active || ! bar ) {
		return null;
	}
	return (
		<ChartTooltip
			title={ bar.label }
			mutedTitle
			dotColor={ BAR_COLOR }
			valueText={ sprintf(
				/* translators: %s: bandwidth saved in one period, e.g. "1.2 GB" */
				__( '%s Saved' ),
				formatBytes( bar.value )
			) }
		/>
	);
};

export const CdnOverview = ( {
	period,
	isInitialized = true,
	showPreview = false,
} ) => {
	const {
		volumes,
		totalFiles,
		filesSize,
		refreshRequired,
		bandwidthData,
		hasBandwidth,
		isError,
	} = useCdnOverview( { period, isInitialized, showPreview } );
	const values = { volumes, totalFiles, filesSize, refreshRequired };

	return (
		// Marks the figures below as a locked-feature sample — this card's lock
		// overlay only appears on hover, so without it the preview reads as the
		// site's own data. `showPreview`, not `!isInitialized`, so a licensed
		// site never flashes the badge while the gate is still resolving.
		<PageCard
			unavailable={ isError }
			contentClassName={ styles.card }
			title={ __( 'CDN overview' ) }
			subtitle={ __( 'Review CDN storage and bandwidth usage' ) }
			actions={ showPreview && <PremiumBadge /> }
			basis="372px"
		>
			<div className={ styles.stats }>
				{ STATS.map( ( stat ) => (
					<div key={ stat.key } className={ styles.statRow }>
						<span className={ styles.statLabelWrap }>
							<StatusDot color={ stat.color } />
							<span className={ styles.statLabel }>
								{ stat.label }
							</span>
						</span>
						<span className={ styles.statValue }>
							{ values[ stat.key ] }
						</span>
					</div>
				) ) }
			</div>

			<div className={ styles.bandwidthSection }>
				<h3 className={ styles.bandwidthTitle }>
					{ __( 'Bandwidth saved' ) }
				</h3>
				<div className={ styles.chartWrap }>
					<div className={ styles.chartFill }>
						{ hasBandwidth ? (
							<ColumnGraphic
								data={ bandwidthData }
								seriesKeys={ [ 'value' ] }
								colorByLabel={ { value: BAR_COLOR } }
								height="100%"
								barSize={ BAR_SIZE }
								barRadius={ [ 8, 8, 0, 0 ] }
								minPointSizeForZero={ 4 }
								// Bars flush to both edges, as in the design.
								scale="point"
								xAxisPadding={ {
									left: BAR_SIZE / 2,
									right: BAR_SIZE / 2,
								} }
								xDataKey="period"
								margin={ {
									top: 0,
									right: 0,
									bottom: 0,
									left: 0,
								} }
								hideXAxis
								hideYAxis
								showGrid={ false }
								showReferenceLine={ false }
								hideCursor
								tooltipContent={ renderTooltip }
							/>
						) : (
							<ColumnChartPlaceholder
								unavailable={ isError }
								compact
								yAxisLabels={ [] }
								xAxisLabels={ [] }
								title={ __( 'No bandwidth data yet' ) }
								description={ __(
									'Savings will appear after the CDN serves traffic'
								) }
							/>
						) }
					</div>
				</div>
			</div>
		</PageCard>
	);
};
