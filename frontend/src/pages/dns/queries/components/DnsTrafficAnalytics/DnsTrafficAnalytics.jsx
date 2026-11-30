import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/format';

import { AreaChartCard } from 'components/AreaChartCard';
import { HeaderSelect } from 'components/HeaderSelect';
import { CHART_AXIS } from '../../chartConfig';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { useDnsTrafficAnalytics } from './hooks/useDnsTrafficAnalytics';

// Figma 11025:271001: the plot under the legend is 350px.
const CHART_HEIGHT = 350;

const DnsTrafficAnalytics = ( {
	type,
	onTypeChange,
	period,
	isInitialized,
} ) => {
	const {
		options,
		data,
		seriesKeys,
		colorByLabel,
		legend,
		xTicks,
		yTicks,
		yDomain,
		unavailable,
	} = useDnsTrafficAnalytics( {
		type,
		period,
		isInitialized,
	} );
	const hasData = hasNonZeroValue( data, seriesKeys );

	// Each series over its total in the stacked legend, six before "+N More"
	// (Figma). The copy is the mockup's own.
	return (
		<AreaChartCard
			unavailable={ unavailable }
			title={ __( 'Traffic analytics' ) }
			subtitle={ __( 'DNS queries over time' ) }
			persistentActions={
				<HeaderSelect
					options={ options }
					value={ type }
					onChange={ onTypeChange }
				/>
			}
			legend={ legend }
			legendFormatCount={ formatNumberShort }
			isEmpty={ ! hasData }
			emptyTitle={ __( 'No DNS traffic yet' ) }
			emptyDescription={ __(
				'DNS traffic will appear once your site receives queries'
			) }
			height={ CHART_HEIGHT }
			data={ data }
			seriesKeys={ seriesKeys }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ {
				formatterType: 'number',
				xTicks,
				margin: { top: 0, right: 0 },
				curveType: 'natural',
				gradientOpacity: 0.06,
				yDomain,
				yTicks,
				...CHART_AXIS,
				// Keeps the hover cursor it had before AreaChartCard, whose
				// default hides it.
				hideCursor: false,
			} }
		/>
	);
};

export default DnsTrafficAnalytics;
