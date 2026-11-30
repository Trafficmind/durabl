import { useState, useMemo } from '@wordpress/element';
import { useAIAllowedTrafficQuery } from '../../../hooks/useMetricsApi';
import { formatBytes, formatNumberShort, getColorByIndex } from 'lib/utils';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { transformAllowedMetricForAreaChart } from '../../../utils';
import { buildFilterParams } from '../../../../utils';
import {
	AI_METRIC_SOURCE,
	AI_METRIC_SOURCE_LABEL,
	AI_METRIC_TYPE,
} from '../../../constants';

const SOURCE_OPTIONS = Object.values( AI_METRIC_SOURCE ).map( ( value ) => ( {
	value,
	label: AI_METRIC_SOURCE_LABEL[ value ],
} ) );

// Empty-state legend: a generic 2-dot placeholder (the top crawlers/hosts by
// usage can't be known with no data); `<ChartLegend isEmpty>` overrides the
// text, these just need real dot colors.
const NO_DATA_LEGEND = [
	{ key: 'no-data-a', color: getColorByIndex( 0 ), text: '' },
	{ key: 'no-data-b', color: getColorByIndex( 1 ), text: '' },
];

export const useAllowedTrafficOverTimeSection = ( { filters, period } ) => {
	const [ source, setSource ] = useState( AI_METRIC_SOURCE.CRAWLER );
	const [ metricType, setMetricType ] = useState( AI_METRIC_TYPE.REQUESTS );

	const isRequestsMetricType = metricType === AI_METRIC_TYPE.REQUESTS;
	const getDisplayValue = isRequestsMetricType
		? formatNumberShort
		: formatBytes;

	const params = {
		domainId: null,
		limit: 5,
		period,
		source,
		metric_type: metricType,
		...buildFilterParams( filters ),
	};

	const trafficQuery = useAIAllowedTrafficQuery( params );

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
					getColorByIndex( i ),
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
				value: getDisplayValue( item.total ),
				// The raw total, so "+N More" shows the sum of the series it
				// hides (ChartLegend).
				count: item.total,
			} ) ),
		[ orderedItems, colorByLabel, getDisplayValue ]
	);

	// Value-aware: a series of all-zero buckets is "no data", otherwise the
	// chart draws a flat baseline instead of the empty-state placeholder.
	const isEmpty = ! hasNonZeroValue( orderedItems, [ 'total' ] );

	return {
		unavailable: trafficQuery.isError,
		source,
		setSource,
		sourceOptions: SOURCE_OPTIONS,
		isRequestsMetricType,
		setMetricTypeToRequests: () => setMetricType( AI_METRIC_TYPE.REQUESTS ),
		setMetricTypeToBytes: () => setMetricType( AI_METRIC_TYPE.BYTES ),
		legend: isEmpty ? NO_DATA_LEGEND : legend,
		chartData,
		seriesKeys,
		colorByLabel,
		chartFormatterType: isRequestsMetricType ? 'number' : 'bytes',
		// "+N More"'s sum, in the unit of the legend's own figures.
		formatCount: getDisplayValue,
		isEmpty,
	};
};
