import { useState, useMemo } from '@wordpress/element';
import dayjs from 'dayjs';
import { CHART_SERIES, formatChartTime } from 'lib/utils';
import { buildEmptyPeriodSeries } from 'lib/dates';
import { getCountryName } from 'lib/countries';
import { OUTCOME_COLORS, wafServiceColors } from 'lib/seriesColors';
import { tickIntervalFor } from 'components/graphics/graphicUtils';
import {
	useEventsSummaryByActionQuery,
	useEventsSummaryBySourceQuery,
} from '../../../hooks/useEventsApi';
import {
	ACTION_LABELS_BY_SYSTEM_TYPE,
	EVENT_SUMMARY_SOURCE_LABELS,
	EVENT_SUMMARY_SOURCES,
	systemTypeLabel,
} from '../../../../../../lib/securityEventLabels';

// Series colours by rank, for the dimensions whose values have no colour of
// their own (Host, Country, Source IP, Path, HTTP method and version).
const PALETTE = CHART_SERIES.slice( 0, 5 );

// The Action view's two series, in the colours of the totals above the chart.
const ACTION_COLORS = {
	block: OUTCOME_COLORS.blocked,
	challenge: OUTCOME_COLORS.challenged,
};

// Series key → colour for the selected dimension. `challenge` is both an
// action and a service, so the dimension decides which map applies, never the
// key.
const seriesColors = ( source, keys ) => {
	if ( source === EVENT_SUMMARY_SOURCES.SYSTEM_TYPE ) {
		return wafServiceColors( keys );
	}
	const isAction = source === EVENT_SUMMARY_SOURCES.ACTION;
	return Object.fromEntries(
		keys.map( ( key, i ) => [
			key,
			( isAction && ACTION_COLORS[ key ] ) ||
				PALETTE[ i % PALETTE.length ],
		] )
	);
};

// Target x-axis tick count — thins the labels so they don't crowd (mirrors the
// analytics/crawl trend charts).
const TARGET_TICKS = 7;

const DEFAULT_ACTION_TOTALS = { block: 0, challenge: 0 };

// Service/Source/Country are a dynamic top-N breakdown — with no data there
// are no known categories, so fall back to a generic 2-dot placeholder;
// `<ChartLegend isEmpty>` overrides the text. (Action doesn't need this: its
// categories are fixed — see DEFAULT_ACTION_TOTALS below — so `sortedTotals`
// already degrades gracefully to a real 2-item, zero-value legend.)
const NO_DATA_LEGEND_DIMENSION = [
	{ key: 'no-data-a', color: PALETTE[ 0 ], text: '' },
	{ key: 'no-data-b', color: PALETTE[ 1 ], text: '' },
];

// Breakdown-dimension options for the header select.
const SOURCE_OPTIONS = Object.values( EVENT_SUMMARY_SOURCES ).map(
	( value ) => ( {
		value,
		label: EVENT_SUMMARY_SOURCE_LABELS[ value ],
	} )
);

// Builds this card's `{ name, timestamp, sortTime, ...zeros }` rows off the
// shared gap-filled bucket list (same axis math + runaway guard every other
// empty-period placeholder uses) rather than re-deriving the period/step loop.
const generatePlaceholderData = ( period, keys ) => {
	const zeros = Object.fromEntries( keys.map( ( k ) => [ k, 0 ] ) );
	return buildEmptyPeriodSeries( period ).map( ( { period: timestamp } ) => {
		const moment = dayjs( timestamp );
		return {
			name: formatChartTime( timestamp, period ),
			timestamp,
			sortTime: moment.valueOf(),
			...zeros,
		};
	} );
};

const transformTabsData = ( data, period ) => {
	if ( ! Array.isArray( data ) || data.length === 0 ) {
		return [];
	}

	const pointsByPeriod = {};

	data.forEach( ( entry ) => {
		const key = entry.source_action || 'Unknown';
		const p = entry.period;
		if ( ! p ) {
			return;
		}

		pointsByPeriod[ p ] = pointsByPeriod[ p ] || {
			...entry,
			timestamp: p,
			sortTime: new Date( p ).getTime(),
		};
		pointsByPeriod[ p ][ key ] =
			( pointsByPeriod[ p ][ key ] || 0 ) + Number( entry.total ?? 0 );
	} );

	return Object.values( pointsByPeriod )
		.map( ( point ) => ( {
			name: formatChartTime( point.timestamp, period ),
			timestamp: point.timestamp,
			sortTime: point.sortTime,
			...point,
		} ) )
		.sort( ( a, b ) => a.sortTime - b.sortTime );
};

/**
 * Activity Report view-model: security actions over time, broken down by the
 * selected dimension (Action / Service / Source / Country). Owns the dimension
 * select and derives the chart series + the coloured legend with per-series
 * totals. Mirrors the redesigned trend cards (CoreWebVitalsTrend).
 * @param {Object} root0
 * @param {string} root0.period
 */
export const useEventsSummary = ( { period } ) => {
	const [ source, setSource ] = useState( EVENT_SUMMARY_SOURCES.ACTION );

	const isActionSource = source === EVENT_SUMMARY_SOURCES.ACTION;

	const { data: actionData = [], isError: actionDown } =
		useEventsSummaryByActionQuery(
			{ period },
			{ enabled: isActionSource }
		);
	const { data: sourceData = [], isError: sourceDown } =
		useEventsSummaryBySourceQuery(
			{ period, source },
			{ enabled: ! isActionSource }
		);

	const totalStatistics = isActionSource ? actionData : sourceData;

	const totalsByRuleAction = useMemo( () => {
		const totals = {};
		if ( isActionSource ) {
			for ( const item of totalStatistics ) {
				totals.block = ( totals.block || 0 ) + ( item.block || 0 );
				totals.challenge =
					( totals.challenge || 0 ) + ( item.challenge || 0 );
			}
		} else {
			for ( const item of totalStatistics ) {
				const action = item.source_action || '-';
				totals[ action ] =
					( totals[ action ] || 0 ) + ( item.total || 0 );
			}
		}
		return totals;
	}, [ totalStatistics, isActionSource ] );

	const sortedTotals = useMemo( () => {
		const base =
			isActionSource && Object.keys( totalsByRuleAction ).length === 0
				? DEFAULT_ACTION_TOTALS
				: totalsByRuleAction;
		return Object.fromEntries(
			Object.entries( base ).sort( ( a, b ) => b[ 1 ] - a[ 1 ] )
		);
	}, [ totalsByRuleAction, isActionSource ] );

	const dataForGraphic = useMemo( () => {
		const raw = transformTabsData( totalStatistics, period );
		if ( raw.length === 0 && isActionSource ) {
			return generatePlaceholderData(
				period,
				Object.keys( DEFAULT_ACTION_TOTALS )
			);
		}
		return raw;
	}, [ totalStatistics, period, isActionSource ] );

	// The dimension decides which vocabulary names a key: `challenge` is both
	// an action and a service, and a host, path or address is shown as it is.
	const getDisplayName = ( key ) => {
		if ( source === EVENT_SUMMARY_SOURCES.COUNTRY_CODE ) {
			return getCountryName( key );
		}
		if ( source === EVENT_SUMMARY_SOURCES.SYSTEM_TYPE ) {
			return systemTypeLabel( key );
		}
		if ( source === EVENT_SUMMARY_SOURCES.ACTION ) {
			return ACTION_LABELS_BY_SYSTEM_TYPE[ key ] || key;
		}
		return key;
	};

	const seriesKeys = Object.keys( sortedTotals );
	const colorByLabel = seriesColors( source, seriesKeys );
	// Stacked legend: the name over its figure (AreaChartCard).
	const legend = seriesKeys.map( ( key ) => ( {
		key,
		text: getDisplayName( key ),
		color: colorByLabel[ key ],
		value: String( sortedTotals[ key ] ?? 0 ),
		// The raw total, so "+N More" shows the sum of the series it hides
		// (ChartLegend).
		count: sortedTotals[ key ] ?? 0,
	} ) );
	const nameByKey = Object.fromEntries(
		legend.map( ( item ) => [ item.key, item.text ] )
	);

	// An all-zero series is "no data": the endpoint gap-fills every period
	// with zeros, and `generatePlaceholderData` synthesizes a zero-filled
	// Block/Managed Challenge series when the range is empty — both would
	// otherwise draw a flat baseline instead of the empty-state placeholder.
	const isEmpty =
		seriesKeys.length === 0 ||
		dataForGraphic.length === 0 ||
		! Object.values( sortedTotals ).some(
			( total ) => Number( total ) > 0
		);

	return {
		// The chart draws whichever source is selected (`totalStatistics`
		// above), so the verdict follows that choice — a union blamed the
		// Action view for a failure in the Source read and vice versa.
		unavailable: isActionSource ? actionDown : sourceDown,
		source,
		setSource,
		sourceOptions: SOURCE_OPTIONS,
		seriesKeys,
		dataForGraphic,
		colorByLabel,
		nameByKey,
		legend: legend.length > 0 ? legend : NO_DATA_LEGEND_DIMENSION,
		xAxisInterval: tickIntervalFor( dataForGraphic.length, TARGET_TICKS ),
		isEmpty,
	};
};
