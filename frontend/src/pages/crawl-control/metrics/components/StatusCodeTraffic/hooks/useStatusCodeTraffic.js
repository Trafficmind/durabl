import { useMemo } from '@wordpress/element';
import { useAIStatusCodesTrafficQuery } from '../../../hooks/useMetricsApi';
import { formatNumberShort, getColorByIndex } from 'lib/utils';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { transformAllowedMetricForAreaChart } from '../../../utils';
import { buildFilterParams } from '../../../../utils';
import { STATUS_CLASS_COLORS } from 'lib/seriesColors';

// Empty-state legend: the fixed status classes by name (1xx–5xx are always
// known, unlike the top-5 dynamic breakdown), in their colours;
// `<ChartLegend isEmpty>` drops the figures.
const NO_DATA_LEGEND = Object.entries( STATUS_CLASS_COLORS ).map(
	( [ key, color ] ) => ( { key, color, text: key } )
);

export const useStatusCodeTraffic = ( { filters, period } ) => {
	const params = {
		domainId: null,
		limit: 5,
		period,
		...buildFilterParams( filters ),
	};

	const trafficQuery = useAIStatusCodesTrafficQuery( params );

	const orderedItems = useMemo(
		() =>
			[ ...( trafficQuery.data?.data ?? [] ) ].sort(
				( a, b ) => b.total - a.total
			),
		[ trafficQuery.data ]
	);

	const chartData = useMemo(
		() => transformAllowedMetricForAreaChart( orderedItems, period ),
		[ orderedItems, period ]
	);

	const colorByLabel = useMemo(
		() =>
			Object.fromEntries(
				orderedItems.map( ( item, i ) => [
					item.label,
					STATUS_CLASS_COLORS[ item.label ] ?? getColorByIndex( i ),
				] )
			),
		[ orderedItems ]
	);

	const seriesKeys = useMemo(
		() => orderedItems.map( ( item ) => item.label ),
		[ orderedItems ]
	);

	const legend = useMemo(
		() =>
			orderedItems.map( ( item ) => ( {
				key: item.label,
				color: colorByLabel[ item.label ],
				// Stacked legend: the name over its figure (AreaChartCard).
				text: item.label,
				value: formatNumberShort( item.total ),
				// The raw total, so "+N More" shows the sum of the codes it
				// hides (ChartLegend).
				count: item.total,
			} ) ),
		[ orderedItems, colorByLabel ]
	);

	// Value-aware: a series of all-zero buckets is "no data", otherwise the
	// chart draws a flat baseline instead of the empty-state placeholder.
	const isEmpty = ! hasNonZeroValue( orderedItems, [ 'total' ] );

	return {
		unavailable: trafficQuery.isError,
		legend: isEmpty ? NO_DATA_LEGEND : legend,
		chartData,
		seriesKeys,
		colorByLabel,
		isEmpty,
	};
};
