import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatBytes, formatChartTime, token } from 'lib/utils';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import {
	useBandwidthTotalApi,
	useDataTransferAnalyticsApi,
} from '../../../hooks/useOverviewApi';
import { RISK_CATEGORIES } from '../../../hooks/riskCategories';
import { byteAxis } from '../../../../byteAxis';

// The chart draws one series per WAF risk bucket (the Attack Timeline's five), in
// bytes. Series are keyed by label: AreaChartGraphic names a series by its key.
const SERIES = RISK_CATEGORIES.map( ( category ) => ( {
	key: category.label,
	field: category.key,
	label: category.label,
	color: category.color,
} ) );

// The legend's leading Total is not a drawn series, so it gets a neutral dot.
const TOTAL_LEGEND = { key: 'Total', label: __( 'Total' ) };

// Bandwidth Saved donut: cached bytes saved vs bytes served from the origin.
const SAVED_COLOR = token( 'bg-accent' );
const USED_COLOR = token( 'border-neutral-high' );

// Share of the donut total, one decimal with a trailing ".0" dropped.
const percentText = ( value, total ) =>
	total > 0
		? `${ ( ( value / total ) * 100 ).toFixed( 1 ).replace( /\.0$/, '' ) }%`
		: '0%';

// Empty-state copy shown in the donut legend rows when there's no traffic.
const NO_DATA_TEXT = __( 'No data' );

export const useDataTransferAnalytics = ( {
	period,
	isInitialized = false,
} = {} ) => {
	const split = useDataTransferAnalyticsApi( { period, isInitialized } );
	const total = useBandwidthTotalApi( { period, isInitialized } );
	const { totalCached, totalUncached } = split;

	const totalBandwidth = totalCached + totalUncached;

	// The endpoints gap-fill every period with zeros, so an all-zero range is
	// "no data".
	const hasData = hasNonZeroValue( split.values, [ 'cached', 'uncached' ] );

	// ── Bandwidth (big card): bytes by WAF risk bucket, from the traffic route on
	// any plan (the cache split above feeds only the Bandwidth Saved card).
	const chartValues = total.values;
	const chartHasData = hasNonZeroValue(
		chartValues,
		SERIES.map( ( series ) => series.field )
	);

	const bandwidthData = useMemo( () => {
		if ( ! chartHasData ) {
			return [];
		}
		return chartValues.map( ( item ) => ( {
			name: formatChartTime( item.period, period ),
			sortTime: new Date( item.period ).getTime(),
			...SERIES.reduce(
				( acc, series ) => ( {
					...acc,
					[ series.key ]: item[ series.field ] || 0,
				} ),
				{}
			),
		} ) );
	}, [ chartValues, period, chartHasData ] );

	// Figma prints the Y axis as bare round numbers (130 / 110 / …): one unit
	// for the whole axis, taken from the peak bucket — the legend totals carry
	// units — and ticks on a nice step *in that unit*, since byte-based steps
	// read 190.73 / 381.47 once divided.
	const yAxis = useMemo( () => {
		const peak = Math.max(
			0,
			...bandwidthData.flatMap( ( row ) =>
				SERIES.map( ( series ) => row[ series.key ] )
			)
		);
		return byteAxis( peak );
	}, [ bandwidthData ] );

	// Total and every bucket come from the one traffic read, so the buckets add up
	// to the Total, which matches Visitor Analytics.
	const bandwidthLegend = useMemo( () => {
		const bucketTotal = ( field ) =>
			chartValues.reduce(
				( sum, point ) => sum + Number( point[ field ] ?? 0 ),
				0
			);
		const items = [
			{
				key: TOTAL_LEGEND.key,
				color: USED_COLOR,
				text: TOTAL_LEGEND.label,
				bytes: total.total,
			},
			...SERIES.map( ( series ) => ( {
				key: series.key,
				color: series.color,
				text: series.label,
				bytes: bucketTotal( series.field ),
			} ) ),
		];

		return items.map( ( { bytes, ...item } ) => ( {
			...item,
			// A failed read is not a confident "0 B", and has nothing to add up.
			value: total.unavailable ? NO_DATA_TEXT : formatBytes( bytes ),
			// The raw bytes, so "+N More" shows the sum of the buckets it hides
			// (ChartLegend), as Traffic Activity's does with its requests.
			count: total.unavailable ? undefined : bytes,
		} ) );
	}, [ chartValues, total.total, total.unavailable ] );

	const colorByLabel = useMemo(
		() =>
			SERIES.reduce(
				( acc, series ) => ( { ...acc, [ series.key ]: series.color } ),
				{}
			),
		[]
	);

	// ── Bandwidth Saved (small card): saved-vs-used donut.
	const savedItems = [
		{
			key: 'saved',
			label: __( 'Saved' ),
			color: SAVED_COLOR,
			value: totalCached,
		},
		{
			key: 'used',
			label: __( 'Used' ),
			color: USED_COLOR,
			value: totalUncached,
		},
	].map( ( item ) => ( {
		...item,
		valueText: hasData ? formatBytes( item.value ) : NO_DATA_TEXT,
		percentText: percentText( item.value, totalBandwidth ),
	} ) );

	const savedPercent =
		totalBandwidth > 0
			? `${ Math.round( ( totalCached * 100 ) / totalBandwidth ) }%`
			: '0%';

	return {
		isEmpty: ! chartHasData,
		chartUnavailable: total.unavailable,
		savedUnavailable: split.unavailable,
		// Bandwidth card.
		bandwidthData,
		bandwidthSeriesKeys: SERIES.map( ( series ) => series.key ),
		bandwidthLegend,
		colorByLabel,
		yAxis,
		// Bandwidth Saved card.
		savedItems,
		savedTotal: totalBandwidth,
		savedPercent,
	};
};
