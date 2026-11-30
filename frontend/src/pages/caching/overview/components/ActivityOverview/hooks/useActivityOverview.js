import { useMemo, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatBytes, formatNumberShort } from 'lib/utils';
import {
	UNKNOWN_CLIENT_KEY,
	cacheStatusLabel,
	clientKeyOf,
	deviceTypeLabel,
} from 'lib/mappings';
import { getCountryName } from 'lib/countries';
import { getReasonPhrase } from 'lib/httpStatus';
import { CHART_SERIES } from 'lib/colors';
import { statusCodeColors } from 'lib/seriesColors';
import { useCachePerformanceQuery } from '../../../hooks/useCacheOverviewApi';
import { dataAnswered, dataUnavailable } from '../../../hooks/dataUnavailable';
import { SERVED_BY_COLORS, STATUS_COLORS } from '../../../tokens';
import { formatAxisTime, uniqueAxisNames } from '../../../formatAxis';

// Dimension picker (the "Served by" dropdown). Each maps to a key on the
// performance payload; `servedBy` is the special origin-vs-Trafficmind split.
export const DIMENSIONS = [
	{ key: 'servedBy', label: __( 'Served by' ), dataKey: 'total' },
	{
		key: 'cacheStatus',
		label: __( 'Cache status' ),
		dataKey: 'cache_status',
	},
	{ key: 'country', label: __( 'Country' ), dataKey: 'country' },
	{ key: 'deviceType', label: __( 'Device' ), dataKey: 'device_type' },
	{ key: 'edgeStatus', label: __( 'Status code' ), dataKey: 'edge_status' },
];

// A generic 2-dot placeholder legend: nameless entries, so `<ChartLegend
// isEmpty>` reads them "No data". For a dynamic top-5 breakdown with no
// known categories, also until its first answer lands — so the legend row is
// there from the start and the card never changes height. "Served by" needs
// none: its two names are fixed.
const NO_DATA_LEGEND = [
	{ key: 'no-data-a', color: CHART_SERIES[ 0 ], text: '' },
	{ key: 'no-data-b', color: CHART_SERIES[ 1 ], text: '' },
];

// The series of the rows that carry no value: a label that is missing, `null`,
// empty or blank, or `0` as a number or a string (no status code, country,
// device or cache status is `0`). No dimension's wire values hold this key, so
// it never merges with a real value. The device type is the exception: it is a
// client dimension, whose missing value and `unknown`/`others` make one
// "Unknown" series (`lib/mappings` → `clientKeyOf()`).
const MISSING_VALUE_KEY = '__missing__';

const UNKNOWN_LABEL = __( 'Unknown' );

/**
 * The series key of a breakdown row: its label, or `MISSING_VALUE_KEY` when it
 * has none. For the device type, a row with no value and one reading `unknown`
 * or `others` share `UNKNOWN_CLIENT_KEY` instead (`clientKeyOf()`). Every pass
 * over the rows reads it, so the totals, the legend and the plotted points
 * agree on one key.
 *
 * @param {Object} row       A breakdown row (`{ period, label, count, size }`).
 * @param {string} dimension The selected dimension.
 * @return {string} The series key.
 */
const seriesKeyOf = ( row, dimension ) => {
	const text = String( row.label ?? '' ).trim();
	const missing = '' === text || '0' === text;
	if ( 'deviceType' === dimension ) {
		return missing ? UNKNOWN_CLIENT_KEY : clientKeyOf( text );
	}
	return missing ? MISSING_VALUE_KEY : text;
};

// A missing value reads "Unknown" in every dimension, as from the shared
// resolvers (`src/lib/CLAUDE.md`).
const displayName = ( dimension, raw ) => {
	if ( MISSING_VALUE_KEY === raw ) {
		return UNKNOWN_LABEL;
	}
	switch ( dimension ) {
		case 'cacheStatus':
			return cacheStatusLabel( raw );
		case 'country':
			return getCountryName( raw ) || raw;
		case 'deviceType':
			return deviceTypeLabel( raw );
		case 'edgeStatus':
			return getReasonPhrase( raw );
		default:
			return raw;
	}
};

// Pivot a breakdown array ([{ period, label, count, size }]) into recharts
// points keyed by the top-5 labels over time. `metric` picks counts vs bytes.
const buildDimensionSeries = ( rows, dimension, period, metric ) => {
	const totals = {};
	rows.forEach( ( r ) => {
		const key = seriesKeyOf( r, dimension );
		totals[ key ] = ( totals[ key ] || 0 ) + ( r[ metric ] || 0 );
	} );
	const topKeys = Object.keys( totals )
		.sort( ( a, b ) => totals[ b ] - totals[ a ] )
		.slice( 0, 5 );

	// Cache status/Country/Device/Status code are a dynamic top-5 breakdown —
	// with no data there are no known categories, so fall back to the
	// placeholder legend.
	if ( topKeys.length === 0 ) {
		return {
			data: [],
			seriesKeys: [],
			colorByLabel: {},
			legend: NO_DATA_LEGEND,
		};
	}

	const byPeriod = {};
	rows.forEach( ( r ) => {
		const key = seriesKeyOf( r, dimension );
		if ( ! r.period || ! topKeys.includes( key ) ) {
			return;
		}
		byPeriod[ r.period ] = byPeriod[ r.period ] || {
			sortTime: new Date( r.period ).getTime(),
			name: formatAxisTime( r.period, period ),
		};
		byPeriod[ r.period ][ key ] =
			( byPeriod[ r.period ][ key ] || 0 ) + ( r[ metric ] || 0 );
	} );

	const data = uniqueAxisNames(
		Object.values( byPeriod ).sort( ( a, b ) => a.sortTime - b.sortTime )
	);

	const format = metric === 'size' ? formatBytes : formatNumberShort;
	const byRank = ( i ) => CHART_SERIES[ i % CHART_SERIES.length ];
	// A status code takes its class's colour, as on every chart of codes.
	const statusColors =
		dimension === 'edgeStatus' ? statusCodeColors( topKeys, byRank ) : null;
	const colorByLabel = {};
	const legend = [];
	topKeys.forEach( ( key, i ) => {
		let color = byRank( i );
		if ( dimension === 'cacheStatus' ) {
			color = STATUS_COLORS[ key ] || color;
		} else if ( statusColors ) {
			color = statusColors[ key ];
		}
		colorByLabel[ key ] = color;
		// Stacked legend: the name over its figure (AreaChartCard).
		legend.push( {
			key,
			color,
			text: displayName( dimension, key ),
			value: format( totals[ key ] ),
			// The raw total, so "+N More" shows the sum of the series it
			// hides (ChartLegend).
			count: totals[ key ],
		} );
	} );

	return {
		data,
		seriesKeys: topKeys,
		colorByLabel,
		legend,
	};
};

// The origin-vs-Trafficmind split built straight off the `total` series.
const buildServedBy = ( rows, period, isTransfer ) => {
	const originKey = isTransfer ? 'uncached_bytes' : 'uncached';
	const tmKey = isTransfer ? 'cached_bytes' : 'cached';
	const format = isTransfer ? formatBytes : formatNumberShort;

	const data = rows
		.map( ( r ) => ( {
			sortTime: new Date( r.period ).getTime(),
			name: formatAxisTime( r.period, period ),
			origin: r[ originKey ] || 0,
			trafficmind: r[ tmKey ] || 0,
		} ) )
		.sort( ( a, b ) => a.sortTime - b.sortTime );
	const named = uniqueAxisNames( data );

	const originTotal = rows.reduce(
		( s, r ) => s + ( r[ originKey ] || 0 ),
		0
	);
	const tmTotal = rows.reduce( ( s, r ) => s + ( r[ tmKey ] || 0 ), 0 );

	return {
		data: named,
		seriesKeys: [ 'origin', 'trafficmind' ],
		colorByLabel: {
			origin: SERVED_BY_COLORS.origin,
			trafficmind: SERVED_BY_COLORS.trafficmind,
		},
		// Stacked legend: the name over its figure (AreaChartCard).
		legend: [
			{
				key: 'origin',
				color: SERVED_BY_COLORS.origin,
				text: __( 'Served by origin' ),
				value: format( originTotal ),
				count: originTotal,
			},
			{
				key: 'trafficmind',
				color: SERVED_BY_COLORS.trafficmind,
				text: __( 'Served by Trafficmind' ),
				value: format( tmTotal ),
				count: tmTotal,
			},
		],
	};
};

export const useActivityOverview = ( period, viewMode = 'requests' ) => {
	const [ dimension, setDimension ] = useState( 'servedBy' );
	const query = useCachePerformanceQuery( { period } );
	const payload = query.data?.data;
	const isTransfer = viewMode === 'transfer';

	const chart = useMemo( () => {
		// "Served by" names its two series with or without an answer.
		if ( dimension === 'servedBy' ) {
			return buildServedBy( payload?.total ?? [], period, isTransfer );
		}
		// A breakdown with no answer yet (loading, or a read that failed with
		// nothing to show): the placeholder legend, not none.
		if ( ! payload ) {
			return {
				data: [],
				seriesKeys: [],
				colorByLabel: {},
				legend: NO_DATA_LEGEND,
			};
		}
		const conf = DIMENSIONS.find( ( d ) => d.key === dimension );
		return buildDimensionSeries(
			payload[ conf.dataKey ] ?? [],
			dimension,
			period,
			isTransfer ? 'size' : 'count'
		);
	}, [ payload, dimension, period, isTransfer ] );

	const nameByKey = useMemo( () => {
		if ( dimension === 'servedBy' ) {
			return {
				origin: __( 'Served by origin' ),
				trafficmind: __( 'Served by Trafficmind' ),
			};
		}
		return Object.fromEntries(
			chart.seriesKeys.map( ( key ) => [
				key,
				displayName( dimension, key ),
			] )
		);
	}, [ chart.seriesKeys, dimension ] );

	return {
		unavailable: dataUnavailable( query ),
		hasData: dataAnswered( query ),
		dimension,
		setDimension,
		options: DIMENSIONS.map( ( d ) => ( {
			value: d.key,
			label: d.label,
		} ) ),
		...chart,
		formatterType: isTransfer ? 'bytes' : 'number',
		// "+N More"'s sum, in the unit of the legend's own figures.
		formatCount: isTransfer ? formatBytes : formatNumberShort,
		getTooltipName: ( key ) => nameByKey[ key ] ?? key,
		isLoading: query.isLoading,
	};
};
