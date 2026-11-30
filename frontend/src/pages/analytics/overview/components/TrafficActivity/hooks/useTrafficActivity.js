import { useState, useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { CHART_SERIES as PALETTE } from 'lib/colors';
import {
	OUTCOME_COLORS,
	statusCodeColors,
	wafServiceColors,
} from 'lib/seriesColors';
import { formatShortCount } from 'lib/format';
import {
	TRAFFIC_ANALYTICS_SOURCES,
	TRAFFIC_ANALYTICS_SOURCE_LABELS,
	TRAFFIC_ANALYTICS_SUPPORTED_SOURCES,
} from '../../../../constants';
import {
	useTrafficAnalysisApi,
	useAttackAnalysisApi,
} from '../../../hooks/useOverviewApi';
import { RISK_CATEGORIES } from '../../../hooks/riskCategories';
import { formatAxisTickLabel, formatChartTime } from 'lib/dates';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { seriesKeyOf, seriesLabelOf } from './trafficSeries';

export const VIEWS = {
	NETWORK: 'network',
	ATTACK: 'attack',
};

const SOURCE_OPTIONS = TRAFFIC_ANALYTICS_SUPPORTED_SOURCES.map( ( key ) => ( {
	value: TRAFFIC_ANALYTICS_SOURCES[ key ],
	label: TRAFFIC_ANALYTICS_SOURCE_LABELS[ TRAFFIC_ANALYTICS_SOURCES[ key ] ],
} ) ).filter( ( option ) => option.label );

// Each string in its own `__()` call: Terser folds `cond ? __( a ) : __( b )`
// into `__( cond ? a : b )`, which no extractor can read.
const NETWORK_TITLE = __( 'Requests handled by the edge and origin' );
const NETWORK_SUBTITLE = __(
	'Review site requests during the selected period'
);
const ATTACK_TITLE = __( 'Requests by threat score' );
const ATTACK_SUBTITLE = __( 'Compare requests across WAF risk scores' );

// The All and Action sources' series, in the colours every chart gives them.
const OUTCOME_COLOR_BY_LABEL = {
	total_pass: OUTCOME_COLORS.passed,
	total_block: OUTCOME_COLORS.blocked,
	block: OUTCOME_COLORS.blocked,
	challenge: OUTCOME_COLORS.challenged,
};

/**
 * Series label → colour for the selected source. `challenge` is both an action
 * and a mitigation service, so the source decides which map applies, never the
 * label. A source whose values have no colour of their own goes by rank.
 *
 * @param {string}   source the selected source
 * @param {string[]} labels the series labels, largest first
 * @return {Object<string, string>} label → colour
 */
const seriesColors = ( source, labels ) => {
	const byRank = ( i ) => PALETTE[ i % PALETTE.length ];
	if ( source === TRAFFIC_ANALYTICS_SOURCES.SYSTEM_TYPE ) {
		return wafServiceColors( labels );
	}
	if ( source === TRAFFIC_ANALYTICS_SOURCES.STATUS ) {
		return statusCodeColors( labels, byRank );
	}
	const isOutcome =
		source === TRAFFIC_ANALYTICS_SOURCES.ALL ||
		source === TRAFFIC_ANALYTICS_SOURCES.ACTION;
	return Object.fromEntries(
		labels.map( ( label, i ) => [
			label,
			( isOutcome && OUTCOME_COLOR_BY_LABEL[ label ] ) || byRank( i ),
		] )
	);
};

// Verdict categories for the Attack Timeline (fixed 5, ordered + coloured), shared
// with the Bandwidth chart.
const ATTACK_CATEGORIES = RISK_CATEGORIES;

export const useTrafficActivity = ( { period, isInitialized } ) => {
	const [ view, setView ] = useState( VIEWS.NETWORK );
	const [ source, setSource ] = useState( TRAFFIC_ANALYTICS_SOURCES.ALL );

	const isNetwork = view === VIEWS.NETWORK;

	// Only the visible tab fetches.
	const { rows: trafficRows, unavailable: trafficDown } =
		useTrafficAnalysisApi( {
			filter: source,
			period,
			isInitialized: isInitialized && isNetwork,
		} );
	const { rows: attackRows, unavailable: attackDown } = useAttackAnalysisApi(
		{
			period,
			isInitialized: isInitialized && ! isNetwork,
		}
	);

	// Each source names its series by its own vocabulary (`trafficSeries`):
	// `challenge` is an outcome of the Action source and a system type of the
	// Mitigation service source, and the two are named differently.
	const displayName = ( label ) => seriesLabelOf( source, label );

	// ── Network Flow: pivot `{period, label, value}` rows into a series-per-
	// label area dataset. Series are keyed by safe ids (sN) because raw labels
	// like IPs contain dots, which recharts would read as nested dataKeys.
	const network = useMemo( () => {
		const valuesFor = ( row ) => {
			if ( source === TRAFFIC_ANALYTICS_SOURCES.ALL ) {
				return [
					[ 'total_pass', row.total_pass || 0 ],
					[ 'total_block', row.total_block || 0 ],
				];
			}
			if ( source === TRAFFIC_ANALYTICS_SOURCES.ACTION ) {
				return [
					[ 'block', row.block || 0 ],
					[ 'challenge', row.challenge || 0 ],
				];
			}
			// An empty value (no SSL protocol on a plain HTTP request, no
			// referer) is named "Unknown", as on the other analytics charts.
			return [
				[ seriesKeyOf( source, row.source_action ), row.total || 0 ],
			];
		};

		// The endpoint gap-fills every period with zeros, so no rows OR an
		// all-zero result is "no data" — return empty series to trigger the
		// chart's "No data available" state. The empty legend names the
		// source's own fixed series (All: Passed / Blocked; Action: Blocked /
		// Challenged) in their chart colours, its figures gone
		// (`<ChartLegend isEmpty>`; Figma 173:10022 / 173:10075); any other
		// source is a breakdown with no known categories, so two nameless
		// dots that read "No data".
		const fixedLabels = {
			[ TRAFFIC_ANALYTICS_SOURCES.ALL ]: [ 'total_pass', 'total_block' ],
			[ TRAFFIC_ANALYTICS_SOURCES.ACTION ]: [ 'block', 'challenge' ],
		}[ source ];
		const fixedColors = fixedLabels
			? seriesColors( source, fixedLabels )
			: null;
		const empty = {
			areaData: [],
			seriesKeys: [],
			colorByLabel: {},
			nameByKey: {},
			legend: fixedLabels
				? fixedLabels.map( ( label ) => ( {
						key: label,
						color: fixedColors[ label ],
						text: displayName( label ),
				  } ) )
				: [
						{ key: 'no-data-a', color: PALETTE[ 0 ], text: '' },
						{ key: 'no-data-b', color: PALETTE[ 1 ], text: '' },
				  ],
		};
		const hasData = trafficRows.some( ( row ) =>
			valuesFor( row ).some( ( [ , value ] ) => value > 0 )
		);
		if ( ! hasData ) {
			return empty;
		}

		const byPeriod = {};
		const labelOrder = [];
		trafficRows.forEach( ( row ) => {
			byPeriod[ row.period ] ??= {};
			valuesFor( row ).forEach( ( [ label, value ] ) => {
				if ( ! labelOrder.includes( label ) ) {
					labelOrder.push( label );
				}
				byPeriod[ row.period ][ label ] =
					( byPeriod[ row.period ][ label ] || 0 ) + value;
			} );
		} );

		const totalByLabel = {};
		labelOrder.forEach( ( label ) => {
			totalByLabel[ label ] = Object.values( byPeriod ).reduce(
				( sum, series ) => sum + ( series[ label ] || 0 ),
				0
			);
		} );
		// Order labels by total descending, largest first.
		const orderedLabels = [ ...labelOrder ].sort(
			( a, b ) => totalByLabel[ b ] - totalByLabel[ a ]
		);

		const keyByLabel = {};
		labelOrder.forEach( ( label, i ) => {
			keyByLabel[ label ] = `s${ i }`;
		} );

		const areaData = Object.entries( byPeriod )
			.map( ( [ periodStr, series ] ) => {
				const entry = {
					name: formatChartTime( periodStr, period ),
					sortTime: new Date( periodStr ).getTime(),
				};
				labelOrder.forEach( ( label ) => {
					entry[ keyByLabel[ label ] ] = series[ label ] || 0;
				} );
				return entry;
			} )
			.sort( ( a, b ) => a.sortTime - b.sortTime );

		const seriesKeys = orderedLabels.map(
			( label ) => keyByLabel[ label ]
		);
		const colorOfLabel = seriesColors( source, orderedLabels );
		const colorByLabel = {};
		const nameByKey = {};
		const totals = {};
		orderedLabels.forEach( ( label ) => {
			const key = keyByLabel[ label ];
			colorByLabel[ key ] = colorOfLabel[ label ];
			nameByKey[ key ] = displayName( label );
			totals[ key ] = areaData.reduce(
				( sum, entry ) => sum + ( entry[ key ] || 0 ),
				0
			);
		} );

		// Stacked: the name over its figure (Figma).
		const legend = seriesKeys.map( ( key ) => ( {
			key,
			color: colorByLabel[ key ],
			text: nameByKey[ key ],
			value: formatShortCount( totals[ key ] ),
			count: totals[ key ],
		} ) );

		return {
			areaData,
			seriesKeys,
			colorByLabel,
			nameByKey,
			legend,
		};
		// `source` is read inside valuesFor/displayName.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ trafficRows, period, source ] );

	// ── Attack Timeline: one bar per period, height = total, colour = dominant
	// verdict, tooltip = the per-verdict breakdown.
	const barData = useMemo( () => {
		// The endpoint gap-fills every period with zeros, so no rows OR an
		// all-zero result is "no data" — return empty so the chart shows its
		// "No data available" state instead of a flat baseline.
		const hasData = hasNonZeroValue(
			attackRows,
			ATTACK_CATEGORIES.map( ( category ) => category.key )
		);
		if ( ! hasData ) {
			return [];
		}

		const mapped = ( attackRows || [] ).map( ( row ) => {
			const breakdown = ATTACK_CATEGORIES.map( ( category ) => ( {
				color: category.color,
				text: category.label,
				count: row[ category.key ] || 0,
			} ) )
				.filter( ( item ) => item.count > 0 )
				.sort( ( a, b ) => b.count - a.count );
			const total = ATTACK_CATEGORIES.reduce(
				( sum, category ) => sum + ( row[ category.key ] || 0 ),
				0
			);
			const dominant = breakdown[ 0 ] ?? ATTACK_CATEGORIES[ 0 ];
			return {
				name: formatChartTime( row.period, period ),
				sortTime: new Date( row.period ).getTime(),
				value: total,
				color: dominant.color,
				breakdown,
			};
		} );

		return mapped.sort( ( a, b ) => a.sortTime - b.sortTime );
	}, [ attackRows, period ] );

	// Attack Timeline legend: each verdict over its total for the range (Figma).
	const attackLegend = useMemo(
		() =>
			ATTACK_CATEGORIES.map( ( category ) => ( {
				key: category.key,
				color: category.color,
				text: category.label,
				value: formatShortCount(
					( attackRows || [] ).reduce(
						( sum, row ) => sum + ( row[ category.key ] || 0 ),
						0
					)
				),
			} ) ),
		[ attackRows ]
	);

	const networkEmpty = network.areaData.length === 0;
	const attackEmpty = barData.length === 0;

	return {
		view,
		// Network Flow draws the traffic read, Attack Timeline the attack read —
		// so the verdict follows the visible view rather than unioning both,
		// which would blame one tab for the other's failure.
		unavailable: isNetwork ? trafficDown : attackDown,
		setView,
		title: isNetwork ? NETWORK_TITLE : ATTACK_TITLE,
		subtitle: isNetwork ? NETWORK_SUBTITLE : ATTACK_SUBTITLE,
		chartType: isNetwork ? 'area' : 'bar',
		showSource: isNetwork,
		source,
		setSource,
		sourceOptions: SOURCE_OPTIONS,
		legend: isNetwork ? network.legend : attackLegend,
		// `<ChartLegend isEmpty>` drops every figure and keeps the names — the
		// legend keeps its dots either way.
		isEmpty: isNetwork ? networkEmpty : attackEmpty,
		// Area (network).
		areaData: network.areaData,
		seriesKeys: network.seriesKeys,
		colorByLabel: network.colorByLabel,
		getSeriesName: ( key ) => network.nameByKey[ key ] ?? key,
		// Bar (attack). Key the axis off the unique `sortTime` (not the HH:mm
		// `name`, which repeats at both ends of a full-day window) so the
		// point-scale bars render; format the timestamp back to the label,
		// shortened as the area chart's axis shortens it, so both views label
		// the same points with the same text.
		barData,
		barXKey: 'sortTime',
		barXTickFormatter: ( value ) =>
			formatAxisTickLabel( formatChartTime( value, period ) ),
	};
};
