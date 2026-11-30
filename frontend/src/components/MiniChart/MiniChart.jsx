import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { SimpleAreaChartGraphic } from 'components/graphics/SimpleAreaChartGraphic';
import { ChartTooltip } from 'components/ChartTooltip';
import {
	formatNumberShort,
	formatChartTime,
	buildEmptyPeriodSeries,
} from 'lib/utils';

// Internal-only positioning keys for the empty-data flat baseline (see
// SimpleAreaChartGraphic) — never a real timestamp, so the tooltip title is
// omitted when it shows up as the payload label.
const isPlaceholderLabel = ( label ) =>
	typeof label === 'string' && label.startsWith( '__flat-' );

// ChartTooltip with a title: 8px padding + 15px title + 4px gap + 17px value
// + 8px padding. The tooltip is centred on the sparkline at that height (see
// `position` below).
const TOOLTIP_HEIGHT = 52;

const makeTooltipRenderer =
	( tooltipLabel, dotColor, formatValue ) =>
	( { active, payload, label } ) => {
		if ( ! active || ! payload?.length ) {
			return null;
		}
		return (
			<ChartTooltip
				title={ isPlaceholderLabel( label ) ? undefined : label }
				mutedTitle
				dotColor={ dotColor }
				valueText={ `${ tooltipLabel }: ${ formatValue(
					payload[ 0 ]?.value ?? 0
				) }` }
			/>
		);
	};

const MiniChart = ( {
	data = [],
	period,
	width = 120,
	height = 36,
	tooltipLabel = __( 'Requests' ),
	// The tooltip's value, in the unit of the figure the chart sits beside
	// (bytes for a bandwidth card).
	formatValue = formatNumberShort,
	color,
	showTooltip = true,
} ) => {
	const chartData = useMemo( () => {
		// No data (e.g. backend returned nothing) → a zero series across the
		// period so the sparkline still shows a time axis + tooltip times,
		// instead of a flat baseline with no time.
		const source = data.length ? data : buildEmptyPeriodSeries( period );
		return source.map( ( item ) => ( {
			name: formatChartTime( item.period, period ),
			value: Number( item.value || 0 ),
		} ) );
	}, [ data, period ] );

	return (
		<SimpleAreaChartGraphic
			data={ chartData }
			seriesKeys={ [ 'value' ] }
			height={ height }
			width={ width }
			needGradient
			showTooltip={ showTooltip }
			tooltipContent={ makeTooltipRenderer(
				tooltipLabel,
				color,
				formatValue
			) }
			// y is pinned, centred on the sparkline, instead of following the
			// cursor: a sparkline sits in a table row, and a table given
			// `scrollMinWidth` wraps its rows in `overflow-x: auto`, which
			// forces `overflow-y` to `auto` too — a tooltip hanging below the
			// last row opened a vertical scrollbar. Centred, it overhangs the
			// 36px chart by 8px each way, inside the row's 12px padding.
			// x may leave the chart: kept inside, a tooltip wider than a
			// table row's narrow sparkline would be pinned over it. The
			// viewport's right edge is SimpleAreaChartGraphic's to handle
			// (`TooltipEdgeProbe`).
			toolTipProps={ {
				allowEscapeViewBox: { x: true, y: true },
				position: { y: ( height - TOOLTIP_HEIGHT ) / 2 },
			} }
			color={ color }
		/>
	);
};

export default MiniChart;
