import { __ } from 'lib/i18n';
import { useAppContext } from 'providers/AppProvider';
import { Bar, ComposedChart, Tooltip } from 'recharts';
import { valueLabel } from 'lib/mappings';
import { token } from 'lib/colors';
import { NoData } from 'components/NoData';
import { useTooltipHover } from './useTooltipHover';
const DEFAULT_PALETTE = [ 'primary', 'success', 'info', 'warning', 'danger' ];

export const SimpleColumnGraphic = ( {
	unavailable,
	data,
	seriesKeys: propSeriesKeys,
	palette = DEFAULT_PALETTE,
	height = 300,
	customColor,
	// Fixed bar width in px (recharts `barSize`). Omit to let recharts size bars
	// to the band; set it (e.g. 10) to pin the bar width.
	barSize,
	// recharts Bar radius (number = all corners, or [tl, tr, br, bl]).
	// Defaults to 0 so existing usages keep square bars; opt in for rounded.
	radius = 0,
	// Chart margin. Default crops the bottom (-6) flush to the axis; pass
	// bottom: 0 when using rounded bars so the rounded bottom isn't clipped.
	margin = { top: 0, right: 0, bottom: -6, left: 0 },
	// Tooltip metric label (e.g. "Requests", "Views").
	tooltipLabel = __( 'Requests' ),
	// Render the empty-state text in white (for dark/coloured cards).
	emptyLight = false,
} ) => {
	const { getThemeColor } = useAppContext();
	const hover = useTooltipHover();
	const dataLength = data?.length ?? 0;

	const seriesKeys =
		propSeriesKeys && propSeriesKeys.length > 0
			? propSeriesKeys
			: dataLength > 0
			? Object.keys( data[ 0 ] ).filter(
					( key ) =>
						key !== 'name' &&
						key !== 'timestamp' &&
						key !== 'sortTime' &&
						key !== 'Total'
			  )
			: [];

	if ( dataLength === 0 || seriesKeys.length === 0 ) {
		return (
			<NoData
				height={ height }
				light={ emptyLight }
				unavailable={ unavailable }
			/>
		);
	}

	return (
		<ComposedChart
			{ ...hover.chartProps }
			data={ data }
			margin={ margin }
			style={ {
				height,
				width: '100%',
			} }
			responsive
			// recharts v3 makes the svg a Tab stop by default; on a chart whose
			// tooltip follows the pointer it is a stop with nothing to do, as on
			// every other chart (`AreaChartGraphic`).
			accessibilityLayer={ false }
		>
			<Tooltip
				{ ...hover.tooltipProps }
				cursor={ false }
				wrapperStyle={ { zIndex: 1 } }
				content={ ( { payload } ) => {
					const value = payload?.[ 0 ]?.value;
					const color = getThemeColor( 'primary' );

					return (
						<div
							style={ {
								display: 'flex',
								alignItems: 'center',
								gap: '4px',
								backgroundColor: token( 'bg-card' ),
								borderRadius: '6px',
								padding: '6px 10px',
								boxShadow: 'var( --tmc-shadow-popover )',
								fontSize: '15px',
								pointerEvents: 'none',
								whiteSpace: 'nowrap',
								color: token( 'text-primary' ),
							} }
						>
							<span
								style={ {
									display: 'block',
									width: '12px',
									height: '12px',
									backgroundColor: color,
									borderRadius: '50%',
								} }
							/>
							<strong
								style={ { fontWeight: 500 } }
							>{ `${ tooltipLabel }: ${ value }` }</strong>
						</div>
					);
				} }
			/>

			{ seriesKeys.map( ( key, idx ) => {
				const color = getThemeColor( palette[ idx % palette.length ] );
				return (
					<Bar
						key={ key }
						yAxisId="left"
						dataKey={ key }
						stackId="a"
						fill={ customColor ? customColor : color }
						name={ valueLabel( key ) }
						radius={ radius }
						barSize={ barSize }
						isAnimationActive={ false }
						cursor={ 'pointer' }
					/>
				);
			} ) }
		</ComposedChart>
	);
};
