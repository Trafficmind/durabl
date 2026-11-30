import { __ } from 'lib/i18n';
import { token } from 'lib/colors';
import { formatMillisecondsFixed } from 'lib/utils';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { usePercentilesLCPGraph } from './usePercentilesLCPGraph';

// P50 / P75 / P90 / P95 in the Figma legend's order: accent blue, turquoise,
// purple, green.
const SERIES_COLORS = [
	token( 'chart-1' ),
	token( 'chart-6' ),
	token( 'chart-8' ),
	token( 'chart-2' ),
];

// Empty: the four percentiles the panel always answers (zero-filled), by
// name and colour; the legend drops their figures, and the card keeps its
// height (AreaChartCard reserves the figure line).
const PERCENTILES = [ 'P50', 'P75', 'P90', 'P95' ];
const EMPTY_LEGEND = PERCENTILES.map( ( type, index ) => ( {
	key: type,
	color: SERIES_COLORS[ index ],
	text: `${ __( 'LCP -' ) } ${ type }`,
} ) );

/**
 * Core Web Vitals Trend (Figma 135:9881) — LCP percentiles (P50/P75/P90/P95)
 * over time. Reuses the existing percentiles data hook + AreaChartGraphic, and
 * derives the stacked legend (dot + "LCP - P50" over "1.8s") shown above the chart.
 * @param {Object}  props
 * @param {string}  props.period
 * @param {boolean} props.isInitialized
 */
export const useCoreWebVitalsTrend = ( { period, isInitialized } ) => {
	const {
		unavailable,
		isLoading,
		processedData,
		dataForGraphic,
		seriesKeys,
	} = usePercentilesLCPGraph( { period, isInitialized } );

	// Stacked legend: the name over its figure (AreaChartCard).
	const legend = processedData.map( ( entry, index ) => ( {
		key: entry.percentile_type || String( index ),
		text: `${ __( 'LCP -' ) } ${
			entry.percentile_type || __( 'Unknown' )
		}`,
		value: formatMillisecondsFixed( entry.total_count ),
		color: SERIES_COLORS[ index % SERIES_COLORS.length ],
	} ) );

	// Same colour on the chart as on the legend: series are keyed by the
	// percentile name (see usePercentilesLCPGraph's transform).
	const colorByLabel = Object.fromEntries(
		processedData.map( ( entry, index ) => [
			entry.percentile_type || __( 'Unknown' ),
			SERIES_COLORS[ index % SERIES_COLORS.length ],
		] )
	);

	// The series is gap-filled with zeros, so a non-empty array isn't real data
	// — require at least one non-zero point, otherwise show the empty state
	// instead of a flat line at zero.
	const hasData =
		processedData.length > 0 &&
		dataForGraphic.length > 0 &&
		hasNonZeroValue( dataForGraphic, seriesKeys );

	return {
		unavailable,
		legend: hasData ? legend : EMPTY_LEGEND,
		hasData,
		isLoading,
		dataForGraphic,
		seriesKeys,
		colorByLabel,
	};
};
