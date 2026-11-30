import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/format';

import { AreaChartCard } from 'components/AreaChartCard';
import { ChartTooltip } from 'components/ChartTooltip';
import { useRequestsTrend, COLOR_BY_LABEL } from './hooks/useRequestsTrend';

const SERIES_LABEL = {
	processed: __( 'Logged' ),
	blocked: __( 'Blocked' ),
	challenged: __( 'Challenged' ),
	rate_limited: __( 'Rate limited' ),
};

const renderTooltip = ( { active, payload, label } ) => {
	if ( ! active || ! payload || payload.length === 0 ) {
		return null;
	}
	return (
		<ChartTooltip
			title={ label }
			mutedTitle
			rows={ payload.map( ( entry ) => ( {
				color: COLOR_BY_LABEL[ entry.dataKey ],
				text: `${ entry.value } ${
					SERIES_LABEL[ entry.dataKey ] || entry.dataKey
				}`,
			} ) ) }
		/>
	);
};

const RequestsTrend = ( { analytics, period, unavailable } ) => {
	const { legend, trendAreaChartData, colorByLabel, hasTrendData } =
		useRequestsTrend( { analytics, period } );

	return (
		<AreaChartCard
			unavailable={ unavailable }
			title={ __( 'Request activity' ) }
			subtitle={ __(
				'Compare requests by outcome during the selected period'
			) }
			legend={ legend }
			legendFormatCount={ formatNumberShort }
			isEmpty={ ! hasTrendData }
			emptyTitle={ __( 'No request data yet' ) }
			emptyDescription={ __(
				'Request activity will appear once traffic is analyzed'
			) }
			data={ trendAreaChartData }
			colorByLabel={ colorByLabel }
			standardAxes
			chartProps={ {
				formatterType: 'number',
				tooltipContent: renderTooltip,
				margin: { top: 10, right: 3, bottom: 0 },
				hideCursor: false,
				isDashedCursor: true,
			} }
		/>
	);
};

export default RequestsTrend;
