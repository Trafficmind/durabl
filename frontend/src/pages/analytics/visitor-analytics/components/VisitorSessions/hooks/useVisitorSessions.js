import { useState, useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import {
	formatBytes,
	formatShortCount,
	formatMillisecondsFixed,
	formatChartTime,
	CHART_SERIES,
	token,
} from 'lib/utils';
import {
	useAllTabApi,
	usePageLoadOverTimeApi,
	useVisitorSessionsApi,
	useVisitsOverTimeApi,
} from '../../../hooks/useVisitorAnalyticsApi';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { groupClientRows } from 'lib/mappings';
import { sessionSeriesLabel } from './sessionSeriesLabel';

// Figma chart palette (blue, green, red, orange, purple).
const PALETTE = CHART_SERIES.slice( 0, 5 );

// Visits "All fields" companion metrics (legend-only, no line): Sessions =
// unique IPs, Page Views = total views, Countries = unique countries, Bandwidth
// = cached + uncached response size. Colours match the legacy Visits page
// (orange / purple / light-blue) plus green for Bandwidth.
const SCALAR_COLORS = {
	sessions: token( 'chart-4' ),
	pageViews: token( 'chart-5' ),
	countries: token( 'chart-6' ),
	bandwidth: token( 'chart-2' ),
};

// Page-load timing phases: fixed order + colours (blue / green / light-blue /
// orange) matching the legacy Load Time graph.
const PHASE_ORDER = [ 'Page load', 'Processing', 'Request', 'Response' ];
const PHASE_PALETTE = [
	token( 'chart-1' ),
	token( 'chart-2' ),
	token( 'chart-6' ),
	token( 'chart-4' ),
];

// Top-N session values kept per dimension (matches the 5-colour palette).
const MAX_SERIES = 5;

const METRIC_VISITS = 'visits';
const METRIC_LOAD = 'page_load_time';

const DIMENSION_OPTIONS = [
	{ value: 'all', label: __( 'All' ) },
	{ value: 'referer', label: __( 'Referer' ) },
	{ value: 'host', label: __( 'Host' ) },
	{ value: 'country', label: __( 'Country' ) },
	{ value: 'path', label: __( 'Path' ) },
	{ value: 'browser', label: __( 'Browser' ) },
];

// Per-dimension breakdowns are a dynamic top-N (Referer/Host/Country/Path/
// Browser) — with no data there are no known categories to show, so fall back
// to a generic 2-dot placeholder; `<ChartLegend isEmpty>` overrides the text.
const EMPTY = {
	areaData: [],
	seriesKeys: [],
	colorByLabel: {},
	nameByKey: {},
	legend: [
		{ key: 's0', color: PALETTE[ 0 ], text: '' },
		{ key: 's1', color: PALETTE[ 1 ], text: '' },
	],
	total: 0,
};

// "All fields": total visits/views over time as a single series. "Total
// visits/views" is a fixed, always-known category, so this degrades
// gracefully to a real zero-value legend when `items` is empty.
const buildTotalSeries = ( items, period, label ) => {
	const rows = Array.isArray( items ) ? items : [];

	const areaData = rows
		.map( ( point ) => ( {
			name: formatChartTime( point.period, period ),
			sortTime: new Date( point.period ).getTime(),
			s0: Number( point.count ?? 0 ),
		} ) )
		.sort( ( a, b ) => a.sortTime - b.sortTime );

	const total = rows.reduce(
		( sum, point ) => sum + Number( point.count ?? 0 ),
		0
	);

	return {
		areaData,
		seriesKeys: [ 's0' ],
		colorByLabel: { s0: PALETTE[ 0 ] },
		nameByKey: { s0: label },
		legend: [
			{
				key: 's0',
				color: PALETTE[ 0 ],
				label,
				value: formatShortCount( total ),
			},
		],
		total,
	};
};

// Visits "All fields": the Total-visits line plus three legend-only companion
// metrics (Sessions / Page Views / Countries). Only "Total visits" is plotted;
// the others are scalar totals shown as coloured legend circles.
const buildVisitsAllSeries = ( items, period, extras ) => {
	const base = buildTotalSeries( items, period, __( 'Total visits' ) );
	const {
		sessions = 0,
		pageViews = 0,
		countries = 0,
		bandwidth = 0,
	} = extras || {};

	const legend = [
		{
			key: 's0',
			color: PALETTE[ 0 ],
			label: __( 'Total visits' ),
			value: formatShortCount( base.total ),
		},
		{
			key: 'sessions',
			color: SCALAR_COLORS.sessions,
			label: __( 'Sessions' ),
			value: formatShortCount( sessions ),
		},
		{
			key: 'pageViews',
			color: SCALAR_COLORS.pageViews,
			label: __( 'Page Views' ),
			value: formatShortCount( pageViews ),
		},
		{
			key: 'countries',
			color: SCALAR_COLORS.countries,
			label: __( 'Countries' ),
			value: formatShortCount( countries ),
		},
		{
			key: 'bandwidth',
			color: SCALAR_COLORS.bandwidth,
			label: __( 'Bandwidth' ),
			value: formatBytes( bandwidth ),
		},
	];

	return { ...base, legend };
};

// The field of a session series row that holds its value: the one that is not
// `items`.
const valueKeyOf = ( row ) => Object.keys( row ).find( ( k ) => k !== 'items' );

/**
 * The browser's session series with its unknown values (empty, `unknown`,
 * `others` in any case) merged into one "Unknown" series (`lib/mappings` →
 * `clientKeyOf()`): their counts summed per period. Any other dimension's rows
 * are returned as they are.
 *
 * @param {Object[]} rows      the session series rows
 * @param {string}   dimension the selected dimension
 * @return {Object[]} one row per series
 */
const mergeClientSeries = ( rows, dimension ) => {
	if ( 'browser' !== dimension ) {
		return rows;
	}
	return groupClientRows( rows, ( row ) => row[ valueKeyOf( row ) ] ).map(
		( { key, rows: group } ) => {
			const byPeriod = new Map();
			group.forEach( ( row ) =>
				( Array.isArray( row.items ) ? row.items : [] ).forEach(
					( point ) =>
						byPeriod.set(
							point.period,
							( byPeriod.get( point.period ) ?? 0 ) +
								Number( point.count ?? 0 )
						)
				)
			);
			return {
				[ dimension ]: key,
				items: [ ...byPeriod ].map( ( [ period, count ] ) => ( {
					period,
					count,
				} ) ),
			};
		}
	);
};

// Pivot the per-value session series ([{ <dim>: label, items:[{period,count}] }])
// into a series-per-label area dataset. Series use safe sN keys because raw
// labels (paths, hosts) contain dots recharts would read as nested dataKeys.
const buildSeries = ( rows, period, dimension ) => {
	if ( ! Array.isArray( rows ) || rows.length === 0 ) {
		return EMPTY;
	}

	const ranked = mergeClientSeries( rows, dimension )
		.map( ( row ) => {
			const key = valueKeyOf( row );
			const items = Array.isArray( row.items ) ? row.items : [];
			return {
				label: sessionSeriesLabel( dimension, row[ key ] ),
				items,
				total: items.reduce(
					( sum, it ) => sum + Number( it.count ?? 0 ),
					0
				),
			};
		} )
		.sort( ( a, b ) => b.total - a.total )
		.slice( 0, MAX_SERIES );

	const byPeriod = {};
	ranked.forEach( ( serie, i ) => {
		serie.items.forEach( ( point ) => {
			byPeriod[ point.period ] ??= { period: point.period };
			byPeriod[ point.period ][ `s${ i }` ] = Number( point.count ?? 0 );
		} );
	} );

	const areaData = Object.values( byPeriod )
		.map( ( entry ) => {
			const row = {
				name: formatChartTime( entry.period, period ),
				sortTime: new Date( entry.period ).getTime(),
			};
			ranked.forEach( ( _, i ) => {
				row[ `s${ i }` ] = entry[ `s${ i }` ] || 0;
			} );
			return row;
		} )
		.sort( ( a, b ) => a.sortTime - b.sortTime );

	const colorByLabel = {};
	const nameByKey = {};
	const legend = ranked.map( ( serie, i ) => {
		const key = `s${ i }`;
		colorByLabel[ key ] = PALETTE[ i % PALETTE.length ];
		nameByKey[ key ] = serie.label;
		return {
			key,
			color: colorByLabel[ key ],
			label: serie.label,
			value: formatShortCount( serie.total ),
			// The raw total, so "+N More" shows the sum of the values it
			// hides (ChartLegend). Only here: the "All fields" figures are
			// different metrics and the load times are averages, neither of
			// which adds up.
			count: serie.total,
		};
	} );
	const total = ranked.reduce( ( sum, serie ) => sum + serie.total, 0 );

	return {
		areaData,
		seriesKeys: ranked.map( ( _, i ) => `s${ i }` ),
		colorByLabel,
		nameByKey,
		legend,
		total,
	};
};

// "Page load time": one line per timing phase ([{ time_type, items }]). Legend
// values are per-phase averages in ms; there is no running "Total" figure.
// The phases are a fixed, always-known category set, so this always maps
// PHASE_ORDER directly — degrading gracefully to a real zero-value legend
// when `rows` is empty rather than a generic fallback.
const buildPhaseSeries = ( rows, period ) => {
	const byType = {};
	( Array.isArray( rows ) ? rows : [] ).forEach( ( row ) => {
		byType[ row.time_type ] = row;
	} );

	const phases = PHASE_ORDER.map( ( label ) => {
		const items = Array.isArray( byType[ label ]?.items )
			? byType[ label ].items
			: [];
		const positive = items.filter( ( it ) => Number( it.count ) > 0 );
		const avg = positive.length
			? positive.reduce(
					( sum, it ) => sum + Number( it.count ?? 0 ),
					0
			  ) / positive.length
			: 0;
		return { label, items, avg };
	} );

	const byPeriod = {};
	phases.forEach( ( phase, i ) => {
		phase.items.forEach( ( point ) => {
			byPeriod[ point.period ] ??= { period: point.period };
			byPeriod[ point.period ][ `s${ i }` ] = Number( point.count ?? 0 );
		} );
	} );

	const areaData = Object.values( byPeriod )
		.map( ( entry ) => {
			const row = {
				name: formatChartTime( entry.period, period ),
				sortTime: new Date( entry.period ).getTime(),
			};
			phases.forEach( ( _, i ) => {
				row[ `s${ i }` ] = entry[ `s${ i }` ] || 0;
			} );
			return row;
		} )
		.sort( ( a, b ) => a.sortTime - b.sortTime );

	const colorByLabel = {};
	const nameByKey = {};
	const legend = phases.map( ( phase, i ) => {
		const key = `s${ i }`;
		colorByLabel[ key ] = PHASE_PALETTE[ i % PHASE_PALETTE.length ];
		nameByKey[ key ] = phase.label;
		return {
			key,
			color: colorByLabel[ key ],
			label: phase.label,
			value: formatMillisecondsFixed( phase.avg ),
		};
	} );

	return {
		areaData,
		seriesKeys: phases.map( ( _, i ) => `s${ i }` ),
		colorByLabel,
		nameByKey,
		legend,
		total: null,
	};
};

/**
 * Visitor Sessions view-model — metric-aware. Visits/Page views break down by
 * the selected dimension (All fields / Referer / Host / Country / Path /
 * Browser); Page load time shows the fixed timing phases with no dimension
 * selector. Mirrors the Real-time HTTP Traffic Distribution chart.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {string}  root0.metric        'visits' | 'page_views' | 'page_load_time'
 * @param {boolean} root0.isInitialized
 */
export const useVisitorSessions = ( {
	period,
	metric = METRIC_VISITS,
	isInitialized = true,
} ) => {
	const [ dimension, setDimension ] = useState( 'all' );

	const isLoad = metric === METRIC_LOAD;
	const isVisit = metric === METRIC_VISITS;
	const isAll = dimension === 'all';

	const { data: dimensionData, unavailable: dimensionDown } =
		useVisitorSessionsApi( {
			period,
			dimension,
			isVisitStatistic: isVisit,
			isInitialized: isInitialized && ! isLoad && ! isAll,
		} );
	const { data: totalItems, unavailable: totalsDown } = useVisitsOverTimeApi(
		{
			period,
			isVisitStatistic: isVisit,
			isInitialized: isInitialized && ! isLoad && isAll,
		}
	);
	const { data: phaseRows, unavailable: phaseRowsDown } =
		usePageLoadOverTimeApi( {
			period,
			isInitialized: isInitialized && isLoad,
		} );

	// Visits "All fields" companion scalars: Sessions (unique IPs), Countries,
	// and Bandwidth (total response size).
	const { data: uniqueData, bandwidth } = useAllTabApi( {
		period,
		isInitialized: isInitialized && isVisit && isAll,
	} );
	// Visits "All fields" companion scalar: total page views over the period.
	const { data: viewsItems } = useVisitsOverTimeApi( {
		period,
		isVisitStatistic: false,
		isInitialized: isInitialized && isVisit && isAll,
	} );

	const pageViewsTotal = useMemo(
		() =>
			Array.isArray( viewsItems )
				? viewsItems.reduce(
						( sum, point ) => sum + Number( point.count ?? 0 ),
						0
				  )
				: 0,
		[ viewsItems ]
	);

	const series = useMemo( () => {
		if ( isLoad ) {
			return buildPhaseSeries( phaseRows, period );
		}
		if ( isAll ) {
			return isVisit
				? buildVisitsAllSeries( totalItems, period, {
						sessions: uniqueData?.unique_ips ?? 0,
						pageViews: pageViewsTotal,
						countries: uniqueData?.unique_countries ?? 0,
						bandwidth,
				  } )
				: buildTotalSeries( totalItems, period, __( 'Total views' ) );
		}
		return buildSeries( dimensionData, period, dimension );
	}, [
		isLoad,
		isAll,
		isVisit,
		phaseRows,
		totalItems,
		dimensionData,
		uniqueData,
		bandwidth,
		pageViewsTotal,
		period,
		dimension,
	] );

	// The API returns zero-filled time buckets for an empty period, so a
	// non-empty areaData isn't enough — treat "every series value is zero" as
	// no data so the chart shows the empty state instead of a flat zero line.
	const isEmpty = useMemo(
		() => ! hasNonZeroValue( series.areaData, series.seriesKeys ),
		[ series ]
	);

	return {
		// One chart, three possible reads — and `series` above picks exactly one
		// of them, so the verdict follows the same branch. The union reported
		// Page load time as unavailable whenever the *dimension* read was down,
		// with the phase series drawn correctly underneath it.
		unavailable: isLoad
			? phaseRowsDown
			: isAll
			? totalsDown
			: dimensionDown,
		dimension,
		setDimension,
		// No dimension selector for page load time (phases are fixed).
		dimensionOptions: isLoad ? [] : DIMENSION_OPTIONS,
		areaData: series.areaData,
		seriesKeys: series.seriesKeys,
		colorByLabel: series.colorByLabel,
		getSeriesName: ( key ) => series.nameByKey[ key ] ?? key,
		// Page load time's phases are milliseconds, as its legend prints
		// them; visits and page views are counts.
		formatterType: isLoad ? 'milliseconds' : 'number',
		legend: series.legend,
		total: series.total,
		isEmpty,
	};
};
