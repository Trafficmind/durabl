import { useState, useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatChartTime, CHART_SERIES as PALETTE } from 'lib/utils';
import { DELIVERY_COLORS, statusCodeColors } from 'lib/seriesColors';
import { groupClientRows } from 'lib/mappings';
import {
	TRAFFIC_METRICS,
	METRIC_CONFIG,
	OVER_TIME_SOURCES,
	OVER_TIME_SOURCES_CONFIG,
} from '../../../../constants';
import { useTrafficOverTimeApi } from '../../../hooks/useRealTimeHttpApi';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { byteAxis } from '../../../../byteAxis';

// Traffic Distribution analyses the request volume broken down by a dimension.
const METRIC = TRAFFIC_METRICS.REQUESTS;

// AreaChartGraphic formatter type per metric — drives the Y-axis ticks and the
// tooltip so bandwidth renders as bytes while count metrics stay short numbers.
const METRIC_FORMATTER_TYPE = {
	[ TRAFFIC_METRICS.DATA_TRANSFER ]: 'bytes',
};
const formatterTypeForMetric = ( metric ) =>
	METRIC_FORMATTER_TYPE[ metric ] ?? 'number';

// The dimensions the distribution chart can group by (a subset of all sources).
// data_center / cache_status stay out: they are edge-only and would draw an empty
// chart on the local request-log fallback. source_asn is in — request_logs carries
// an `asn` column, so the rollup materialises it like any other dimension.
const SUPPORTED_SOURCES = [
	OVER_TIME_SOURCES.ALL,
	OVER_TIME_SOURCES.REFERER_HOST,
	OVER_TIME_SOURCES.HOST,
	OVER_TIME_SOURCES.COUNTRY,
	OVER_TIME_SOURCES.PATH,
	OVER_TIME_SOURCES.EDGE_STATUS_CODE,
	OVER_TIME_SOURCES.SOURCE_IP,
	OVER_TIME_SOURCES.SOURCE_ASN,
	OVER_TIME_SOURCES.HTTP_VERSION,
	OVER_TIME_SOURCES.SOURCE_BROWSER,
	OVER_TIME_SOURCES.SOURCE_OS,
	OVER_TIME_SOURCES.SOURCE_DEVICE_TYPE,
	OVER_TIME_SOURCES.X_REQUESTED_WITH,
];

const DIMENSION_OPTIONS = SUPPORTED_SOURCES.map( ( type ) => ( {
	value: type,
	label: OVER_TIME_SOURCES_CONFIG[ type ]?.title ?? type,
} ) ).filter( ( option ) => option.label );

const EMPTY = {
	areaData: [],
	seriesKeys: [],
	colorByLabel: {},
	nameByKey: {},
	// Generic 2-dot fallback — a dynamic top-N breakdown has no known
	// categories when there's no data; `<ChartLegend isEmpty>` gives these
	// nameless entries "No data", they just need real dot colors.
	legend: [
		{ key: 'no-data-a', color: PALETTE[ 0 ], text: '' },
		{ key: 'no-data-b', color: PALETTE[ 1 ], text: '' },
	],
};

// ── "All" source: the metric's series split into Cached vs Uncached.
const buildAllSeries = ( rows, period, formatValue ) => {
	const SERIES = [
		{
			key: 'Cached',
			label: __( 'Cached' ),
			color: DELIVERY_COLORS.cached,
		},
		{
			key: 'Uncached',
			label: __( 'Uncached' ),
			color: DELIVERY_COLORS.origin,
		},
	];
	// `value` is the reliable per-bucket total (cached is 0 on local installs
	// and the split isn't always populated); derive uncached from it so the
	// chart shows traffic whenever value > 0.
	const areaData = rows
		.map( ( row ) => {
			const value = row.value || 0;
			const cached = row.cached || 0;
			return {
				name: formatChartTime( row.period, period ),
				sortTime: new Date( row.period ).getTime(),
				Cached: cached,
				Uncached: Math.max( 0, value - cached ),
			};
		} )
		.sort( ( a, b ) => a.sortTime - b.sortTime );

	const colorByLabel = {};
	const nameByKey = {};
	const totalOf = ( key ) =>
		areaData.reduce( ( sum, e ) => sum + e[ key ], 0 );

	// Order Cached/Uncached by total descending.
	const orderedSeries = [ ...SERIES ].sort(
		( a, b ) => totalOf( b.key ) - totalOf( a.key )
	);

	const legend = orderedSeries.map( ( s ) => {
		colorByLabel[ s.key ] = s.color;
		nameByKey[ s.key ] = s.label;
		return {
			key: s.key,
			color: s.color,
			text: s.label,
			value: formatValue( totalOf( s.key ) ),
			count: totalOf( s.key ),
		};
	} );

	return {
		areaData,
		seriesKeys: orderedSeries.map( ( s ) => s.key ),
		colorByLabel,
		nameByKey,
		legend,
	};
};

// The client dimensions: their unknown values (empty, `unknown`, `others` in
// any case) are one "Unknown" series (`lib/mappings` → `clientKeyOf()`).
const CLIENT_SOURCES = [
	OVER_TIME_SOURCES.SOURCE_BROWSER,
	OVER_TIME_SOURCES.SOURCE_OS,
	OVER_TIME_SOURCES.SOURCE_DEVICE_TYPE,
];

/**
 * A client dimension's `{ label: { data, total } }` with the labels of one
 * client key merged: their points summed per period and their totals added.
 * Any other dimension's sources are returned as they are.
 *
 * @param {Object} sources   `sources[dimension]` of the over-time answer
 * @param {string} dimension the selected dimension
 * @return {Object} the sources, one entry per series
 */
const mergeClientSources = ( sources, dimension ) => {
	if ( ! CLIENT_SOURCES.includes( dimension ) ) {
		return sources;
	}
	const merged = {};
	groupClientRows( Object.keys( sources ), ( label ) => label ).forEach(
		( { key, rows: labels } ) => {
			const byPeriod = new Map();
			let total = 0;
			labels.forEach( ( label ) => {
				( sources[ label ]?.data ?? [] ).forEach( ( point ) => {
					byPeriod.set(
						point.period,
						( byPeriod.get( point.period ) ?? 0 ) +
							( point.value || 0 )
					);
				} );
				total += sources[ label ]?.total || 0;
			} );
			merged[ key ] = {
				data: [ ...byPeriod ].map( ( [ period, value ] ) => ( {
					period,
					value,
				} ) ),
				total,
			};
		}
	);
	return merged;
};

// ── Other dimensions: pivot `sources[dimension]` ({ label: {data,total} }) into
// a series-per-label area dataset. Series use safe sN keys because raw labels
// (IPs, paths) contain dots that recharts would read as nested dataKeys.
const buildSourceSeries = (
	sources,
	period,
	dimension,
	formatName,
	formatValue
) => {
	const labels = Object.keys( sources );
	if ( labels.length === 0 ) {
		return EMPTY;
	}
	// Sum per-point values.
	const totalFor = ( label ) =>
		( sources[ label ]?.data ?? [] ).reduce(
			( sum, point ) => sum + ( point.value || 0 ),
			0
		);

	// Order labels by total descending, largest first.
	const orderedLabels = [ ...labels ].sort(
		( a, b ) => totalFor( b ) - totalFor( a )
	);

	const byPeriod = {};
	orderedLabels.forEach( ( label, i ) => {
		const key = `s${ i }`;
		( sources[ label ]?.data ?? [] ).forEach( ( point ) => {
			byPeriod[ point.period ] ??= { period: point.period };
			byPeriod[ point.period ][ key ] = point.value || 0;
		} );
	} );

	const areaData = Object.values( byPeriod )
		.map( ( entry ) => {
			const row = {
				name: formatChartTime( entry.period, period ),
				sortTime: new Date( entry.period ).getTime(),
			};
			orderedLabels.forEach( ( label, i ) => {
				row[ `s${ i }` ] = entry[ `s${ i }` ] || 0;
			} );
			return row;
		} )
		.sort( ( a, b ) => a.sortTime - b.sortTime );

	// A status code takes its class's colour; any other value goes by rank.
	const byRank = ( i ) => PALETTE[ i % PALETTE.length ];
	const colorOfLabel =
		dimension === OVER_TIME_SOURCES.EDGE_STATUS_CODE
			? statusCodeColors( orderedLabels, byRank )
			: null;

	const colorByLabel = {};
	const nameByKey = {};
	const legend = orderedLabels.map( ( label, i ) => {
		const key = `s${ i }`;
		colorByLabel[ key ] = colorOfLabel
			? colorOfLabel[ label ]
			: byRank( i );
		nameByKey[ key ] = formatName( label );
		return {
			key,
			color: colorByLabel[ key ],
			text: formatName( label ),
			value: formatValue( totalFor( label ) ),
			count: totalFor( label ),
		};
	} );

	return {
		areaData,
		seriesKeys: orderedLabels.map( ( _, i ) => `s${ i }` ),
		colorByLabel,
		nameByKey,
		legend,
	};
};

export const useTrafficDistribution = ( {
	period,
	metric = METRIC,
	isInitialized = true,
} ) => {
	const [ dimension, setDimension ] = useState( OVER_TIME_SOURCES.ALL );

	const metricConfig =
		METRIC_CONFIG[ metric ] ?? METRIC_CONFIG[ TRAFFIC_METRICS.REQUESTS ];
	const formatDisplayValue = metricConfig.formatDisplayValue;

	const { data, unavailable } = useTrafficOverTimeApi( {
		period,
		metric,
		source: dimension,
		isInitialized,
	} );

	const series = useMemo( () => {
		if ( dimension === OVER_TIME_SOURCES.ALL ) {
			const rows = data?.total_data?.[ metric ]?.total?.data ?? [];
			// Cached/Uncached are fixed categories, so this degrades gracefully
			// to a real 2-item, zero-value legend when rows is empty.
			return buildAllSeries( rows, period, formatDisplayValue );
		}
		const formatName =
			OVER_TIME_SOURCES_CONFIG[ dimension ]?.formatDisplayName ??
			( ( label ) => label );
		return buildSourceSeries(
			mergeClientSources( data?.sources?.[ dimension ] ?? {}, dimension ),
			period,
			dimension,
			formatName,
			formatDisplayValue
		);
	}, [ data, dimension, period, metric, formatDisplayValue ] );

	// The API returns zero-filled time buckets for an empty period, so a
	// non-empty areaData isn't enough — treat "every series value is zero" as
	// no data so the chart shows the empty state instead of a flat zero line.
	const isEmpty = useMemo(
		() => ! hasNonZeroValue( series.areaData, series.seriesKeys ),
		[ series ]
	);

	// Bandwidth's axis on round steps in one unit (30 MB, 60 MB …), as
	// Overview's Bandwidth draws it; byte-based steps read 28.61 MB, 57.22 MB.
	// The series overlap rather than stack, so the peak is the largest point.
	const yAxis = useMemo( () => {
		if ( TRAFFIC_METRICS.DATA_TRANSFER !== metric ) {
			return null;
		}
		const peak = Math.max(
			0,
			...series.areaData.flatMap( ( row ) =>
				series.seriesKeys.map( ( key ) => Number( row[ key ] ) || 0 )
			)
		);
		return byteAxis( peak, { withUnit: true } );
	}, [ metric, series ] );

	return {
		unavailable,
		dimension,
		setDimension,
		dimensionOptions: DIMENSION_OPTIONS,
		areaData: series.areaData,
		seriesKeys: series.seriesKeys,
		colorByLabel: series.colorByLabel,
		getSeriesName: ( key ) => series.nameByKey[ key ] ?? key,
		legend: series.legend,
		// The "+N More" sum, in the legend's own unit.
		formatCount: formatDisplayValue,
		isEmpty,
		// Metric-aware formatter for the chart axes/tooltip (bytes vs numbers).
		formatterType: formatterTypeForMetric( metric ),
		yAxis,
	};
};
