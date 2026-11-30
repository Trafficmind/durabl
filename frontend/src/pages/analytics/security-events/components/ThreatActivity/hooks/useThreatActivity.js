import { useEffect, useMemo, useState } from '@wordpress/element';
import { wafServiceColors } from 'lib/seriesColors';
import { CHART_SERIES } from 'lib/colors';
import { __ } from 'lib/i18n';
import { systemTypeLabel } from '../../../../../../lib/securityEventLabels';
import { transformCacheData } from 'lib/chartUtils';
import { formatShortCount } from 'lib/format';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { useRowFit } from 'hooks/useRowFit';
import { useSecurityAnalyticsApi } from '../../../hooks/useSecurityEventsApi';
import { headerSplit } from './headerSeries';

// Two header toggles are parted by the row's gap, the hairline and the gap
// again; the measuring copy carries one hairline to read.
const toggleSeparator = ( row ) => {
	const divider = row.querySelector( '[data-fit-divider]' );
	const gap = parseFloat( window.getComputedStyle( row ).columnGap ) || 0;
	return 2 * gap + ( divider ? divider.getBoundingClientRect().width : 0 );
};

// The legend while there is no series to name: nameless entries, which
// `<ChartLegend isEmpty>` reads "No data".
const NO_DATA_LEGEND = [
	{ key: 'no-data-a', color: CHART_SERIES[ 0 ], text: '' },
	{ key: 'no-data-b', color: CHART_SERIES[ 1 ], text: '' },
];

/**
 * Threat Activity view-model: the threats-over-time statistic (one series per
 * threat type) shaped for the area chart, with a checkbox legend that toggles
 * each series. Same data source as the previous Threats chart
 * (getThreatsTypesStatistics → `{ [type]: { data, total } }`).
 * @param {Object} root0
 * @param {string} root0.period
 */
export const useThreatActivity = ( { period } ) => {
	const { dataThreats, unavailable } = useSecurityAnalyticsApi( { period } );

	const seriesEntries = useMemo(
		() => Object.entries( dataThreats || {} ),
		[ dataThreats ]
	);

	const [ hidden, setHidden ] = useState( () => new Set() );

	// Drop hidden keys that no longer exist when the period/data changes.
	useEffect( () => {
		const keys = new Set( seriesEntries.map( ( [ key ] ) => key ) );
		setHidden( ( prev ) => {
			const next = new Set();
			prev.forEach( ( key ) => {
				if ( keys.has( key ) ) {
					next.add( key );
				}
			} );
			return next.size === prev.size ? prev : next;
		} );
	}, [ seriesEntries ] );

	const toggle = ( key ) =>
		setHidden( ( prev ) => {
			const next = new Set( prev );
			if ( next.has( key ) ) {
				next.delete( key );
			} else {
				next.add( key );
			}
			return next;
		} );

	// Underlying emptiness — derived from the raw series totals, not `data`
	// (which reflects the legend toggles), so hiding series doesn't read as
	// "no data".
	const hasData = hasNonZeroValue(
		seriesEntries.map( ( [ , value ] ) => value || {} ),
		[ 'total' ]
	);

	// With no data, the API's threat-type keys are still real (gap-filled at
	// zero) but showing their names would misleadingly suggest those specific
	// threats occurred — swap every label to "No data" per Figma, matching the
	// other empty-state legends, while keeping keys/colors for the checkboxes.
	// Each threat type is a WAF service, in the colour it has on every chart
	// (`lib/seriesColors`), so up to ten series never share a colour.
	const series = useMemo( () => {
		const colors = wafServiceColors(
			seriesEntries.map( ( [ key ] ) => key )
		);
		return seriesEntries.map( ( [ key ] ) => ( {
			key,
			label: hasData ? systemTypeLabel( key ) : __( 'No data' ),
			color: colors[ key ],
		} ) );
	}, [ seriesEntries, hasData ] );

	const colorByLabel = useMemo(
		() => Object.fromEntries( series.map( ( s ) => [ s.key, s.color ] ) ),
		[ series ]
	);
	const nameByKey = useMemo(
		() => Object.fromEntries( series.map( ( s ) => [ s.key, s.label ] ) ),
		[ series ]
	);

	// Only the visible series feed the chart (transform excludes hidden ones).
	const data = useMemo( () => {
		const filtered = seriesEntries.reduce( ( acc, [ key, value ] ) => {
			if ( ! hidden.has( key ) ) {
				acc[ key ] = value;
			}
			return acc;
		}, {} );
		return transformCacheData( filtered, period );
	}, [ seriesEntries, hidden, period ] );

	const visibleKeys = useMemo(
		() =>
			series
				.filter( ( s ) => ! hidden.has( s.key ) )
				.map( ( s ) => s.key ),
		[ series, hidden ]
	);

	// Stacked legend under the header: one entry per visible series with its
	// period total (Figma: "Blocked Requests 11.41K"). With no series at all —
	// loading, a failed read, an answer with no threat types — a 2-dot
	// placeholder that `<ChartLegend isEmpty>` reads "No data", so the legend
	// row stays and the card keeps its height.
	const legend = useMemo( () => {
		if ( series.length === 0 ) {
			return NO_DATA_LEGEND;
		}
		const totals = Object.fromEntries(
			seriesEntries.map( ( [ key, value ] ) => [
				key,
				value?.total ?? 0,
			] )
		);
		return series
			.filter( ( s ) => ! hidden.has( s.key ) )
			.map( ( s ) => ( {
				key: s.key,
				color: s.color,
				text: s.label,
				value: formatShortCount( totals[ s.key ] ),
				// The raw total, so "+N More" shows the sum of the series it
				// hides (ChartLegend).
				count: totals[ s.key ],
			} ) );
	}, [ series, seriesEntries, hidden ] );

	// The header's toggles: up to three, fewer on a header too narrow for
	// them, the rest behind "+N More" (`hooks/useRowFit`).
	const headerFit = useRowFit( {
		enabled: series.length > 1,
		contentKey: series.map( ( s ) => s.label ).join( '\n' ),
		separator: toggleSeparator,
	} );
	const { headerSeries, moreSeries } = useMemo(
		() => headerSplit( series, headerFit.fit ),
		[ series, headerFit.fit ]
	);

	return {
		unavailable,
		legend,
		headerSeries,
		moreSeries,
		headerRowRef: headerFit.rowRef,
		headerCopyRef: headerFit.copyRef,
		measuringHeader: headerFit.measuring,
		series,
		data,
		visibleKeys,
		colorByLabel,
		nameByKey,
		hidden,
		toggle,
		hasData,
	};
};
