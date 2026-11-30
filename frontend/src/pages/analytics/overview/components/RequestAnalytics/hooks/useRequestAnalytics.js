import { useState, useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { CHART_ACCENT } from 'lib/colors';
import { useRequestAnalyticsApi } from '../../../hooks/useOverviewApi';
import { formatChartTime } from 'lib/dates';

const METRIC_OPTIONS = [
	{ key: 'sessions', label: __( 'Sessions' ) },
	{ key: 'requests', label: __( 'Requests' ) },
];

const toSeries = ( rows, period ) =>
	( Array.isArray( rows ) ? rows : [] ).map( ( row ) => ( {
		name: formatChartTime( row.period, period ),
		value: Number( row.value ?? 0 ),
	} ) );

export const useRequestAnalytics = ( { period, isInitialized } ) => {
	const [ metricKey, setMetricKey ] = useState( 'sessions' );

	const {
		visitorsData,
		requestsData,
		visitorsUnavailable,
		requestsUnavailable,
	} = useRequestAnalyticsApi( {
		period,
		isInitialized,
	} );

	const activeMetric =
		METRIC_OPTIONS.find( ( option ) => option.key === metricKey ) ??
		METRIC_OPTIONS[ 0 ];

	const areaData = useMemo( () => {
		const rows = toSeries(
			activeMetric.key === 'requests' ? requestsData : visitorsData,
			period
		);
		// Note: the all-zero "no data" guard lives in the shared
		// TrafficAnalyticsCard so every consumer behaves identically.
		return rows.map( ( point ) => ( {
			name: point.name,
			[ activeMetric.key ]: point.value,
		} ) );
	}, [ activeMetric, requestsData, visitorsData, period ] );

	return {
		unavailable:
			activeMetric.key === 'requests'
				? requestsUnavailable
				: visitorsUnavailable,
		metricKey,
		setMetricKey,
		metricOptions: METRIC_OPTIONS,
		activeLabel: activeMetric.label,
		areaData,
		seriesKeys: [ activeMetric.key ],
		colorByLabel: { [ activeMetric.key ]: CHART_ACCENT },
		tooltipDataMaps: { [ activeMetric.key ]: activeMetric.label },
	};
};
