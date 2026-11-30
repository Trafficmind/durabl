import { __ } from 'lib/i18n';

import { ColumnGraphic } from 'components/graphics/ColumnGraphic';
import { ColumnChartPlaceholder } from 'components/ChartPlaceholder';
import { chartAxisProps } from '../../tokens';
import { useAxisFontSize } from '../../hooks/useAxisFontSize';
import { useIsMobile } from '../../hooks/useIsMobile';
import { ChartLegend } from 'components/ChartLegend';
import { useTrafficSource } from './hooks/useTrafficSource';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

// Figma: a 273px chart block under the 16px legend line; 272 here so the card
// stays level with Dynamic cache timeline (391px: 87 + 16 + 16 + 272).
const CHART_HEIGHT = 272;

// The one series is each content type's request count: the tooltip names it,
// not the series key `value`.
const REQUESTS = __( 'Requests' );
const tooltipName = () => REQUESTS;

export const TrafficSource = ( { period, basis } ) => {
	const { bars, legend, unavailable } = useTrafficSource( period );
	const axisFontSize = useAxisFontSize();
	const isMobile = useIsMobile();

	return (
		<PageCard
			basis={ basis }
			title={ __( 'Traffic source' ) }
			className={ styles.block }
			contentClassName={ styles.card }
		>
			{ /* Stacked: Figma spaces the entries 32px either side of a
			     hairline; the items carry no figure, so it stays one line. */ }
			<ChartLegend
				items={ legend }
				isEmpty={ bars.length === 0 }
				stacked
			/>

			{ bars.length === 0 ? (
				<div className={ styles.chartWrap }>
					<ColumnChartPlaceholder
						unavailable={ unavailable }
						title={ __( 'No traffic sources yet' ) }
						description={ __(
							'Traffic sources will appear here once your site receives requests'
						) }
						height={ CHART_HEIGHT }
					/>
				</div>
			) : (
				<div className={ styles.chartWrap }>
					<ColumnGraphic
						data={ bars }
						seriesKeys={ [ 'value' ] }
						getTooltipName={ tooltipName }
						cellColorKey="color"
						formatterType="number"
						height={ CHART_HEIGHT }
						barSize={ 20 }
						barRadius={ [ 8, 8, 0, 0 ] }
						scale="point"
						// Figma's five grid lines: about five intervals from 0,
						// the top one 10% over the tallest bar.
						useCalculatedYDomain
						customTickInterval={ 0 }
						margin={ {
							top: 8,
							right: 0,
							// The SVG ends just under the labels, and never
							// above their descenders (the "g" of img, the "j"
							// of js and json): the SVG clips what passes its
							// edge. The mobile type scale needs less room.
							bottom: isMobile ? 0 : 4,
						} }
						// The labels 16.5px under the plot, as on the app's
						// other charts. The 5px offset this card had pushed
						// them 3px lower and their descenders past the SVG.
						dyXAxis={ 2 }
						XAxisTickMargin={ 12 }
						showReferenceLine={ false }
						{ ...chartAxisProps( axisFontSize ) }
					/>
				</div>
			) }
		</PageCard>
	);
};
