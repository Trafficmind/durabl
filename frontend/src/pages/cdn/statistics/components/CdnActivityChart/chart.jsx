import { __, sprintf } from 'lib/i18n';
import { token } from 'lib/utils';
import { CDN_ACTIVITY_COLORS } from 'lib/seriesColors';
import { ChartTooltip } from 'components/ChartTooltip';
import { evenAxisTicks } from 'components/graphics/graphicUtils';

// Axis styling (Border/Secondary grid) and the bandwidth line's colour —
// shared by the two statistics charts, whose tick colour is the app's axis
// style's.
export const CHART = {
	gridColor: token( 'border-neutral-low' ),
	axisFontSize: 12,
	accent: token( 'bg-accent' ),
};

// The activity series, in the colours the Dashboard's CDN Activity card gives
// the same three operations (`lib/seriesColors`).
export const SERIES = [
	{
		key: 'uploads',
		label: __( 'Uploads' ),
		color: CDN_ACTIVITY_COLORS.uploads,
	},
	{
		key: 'refresh',
		label: __( 'Refresher' ),
		color: CDN_ACTIVITY_COLORS.refreshes,
	},
	{
		key: 'deletes',
		label: __( 'Deletions' ),
		color: CDN_ACTIVITY_COLORS.deletions,
	},
];

/**
 * The bar chart's x axis keyed on each bucket's position rather than its label.
 * A label is a clock time on the 24-hour range, so the first and the last
 * buckets, a day apart, read the same; on a point scale two equal categories
 * left recharts no position for the bars, and none were drawn. The label stays
 * for display only (`labelAt`).
 *
 * @param {Array<{name: string}>} data      the gap-filled series, in time order
 * @param {number}                tickCount labels wanted on the axis
 * @return {{rows: Array, ticks: ?number[], labelAt: Function}} the axis
 */
export const activityAxis = ( data, tickCount ) => {
	const rows = data.map( ( point, index ) => ( { ...point, index } ) );
	const ticks = evenAxisTicks(
		rows.map( ( row ) => ( { name: row.index } ) ),
		tickCount
	);
	return {
		rows,
		ticks,
		labelAt: ( index ) => data[ index ]?.name ?? '',
	};
};

export const ActivityTooltip = ( { active, payload, label } ) => {
	if ( ! active || ! payload || payload.length === 0 ) {
		return null;
	}
	return (
		<ChartTooltip
			title={ payload[ 0 ]?.payload?.name ?? label }
			rows={ [ ...payload ].reverse().map( ( entry ) => ( {
				color: entry.color,
				text: sprintf(
					/* translators: 1: the series' value, 2: series name (e.g. Uploads) */
					__( '%1$s %2$s' ),
					entry.value,
					entry.name
				),
			} ) ) }
		/>
	);
};
