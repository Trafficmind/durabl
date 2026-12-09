import { useMemo, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { CHART_ACCENT } from 'lib/colors';
import {
	buildCountryLatency,
	buildTopCountries,
} from 'components/TopCountries';
import { useCountryReportsConsent } from 'hooks/useCountryReportsConsent';
import { useGate } from 'hooks/useFeatureGate';
import {
	useHeldByAnotherAccount,
	useReconnectRequired,
} from 'hooks/useLicense';
import { PAGE_GATES } from 'lib/pageGates';
import {
	useRequestsSeriesQuery,
	useSessionsSeriesQuery,
} from '../../../hooks/useDashboardApi';
import {
	useSiteLatencyPolling,
	useSiteLatencyQuery,
} from 'hooks/useSiteLatencyApi';
import { useVisitsByCountryQuery } from 'hooks/useVisitsByCountryQuery';
import { formatChartTime } from 'lib/dates';
import { formatShortCount } from 'lib/format';

const { adminUrls = {} } = window.durabl ?? {};

// Figma accent blue for the area line/fill.
const CHART_BLUE = CHART_ACCENT;

const METRIC_OPTIONS = [
	{ key: 'sessions', label: __( 'Sessions' ) },
	{ key: 'requests', label: __( 'Requests' ) },
];

// Backend `{ period, value }` rows → recharts `{ name, value }` points.
const toSeries = ( rows, period ) =>
	( Array.isArray( rows ) ? rows : [] ).map( ( row ) => ( {
		name: formatChartTime( row.period, period ),
		value: Number( row.value ?? 0 ),
	} ) );

// Aim for ~6 evenly spaced x-axis labels whatever the period's point count.
// recharts `interval` is a skip count, so on-screen spacing is interval + 1.
const TARGET_TICKS = 6;
const tickIntervalFor = ( count ) =>
	Math.max( 0, Math.ceil( count / TARGET_TICKS ) - 1 );

// With no figures to show (the read is unavailable or failed) the card keeps
// the same table, with the sessions column alone.
const SESSIONS_ONLY = {
	byCountry: {},
	showPing: false,
	showCdn: false,
	reduction: 0,
};

/**
 * Traffic Overview block state — owns the selected area-chart metric and maps
 * the live series/countries data into the props the two cards render.
 * @param root0
 * @param root0.period selected range key (e.g. '24h')
 */
export const useTrafficOverview = ( { period } ) => {
	const [ metricKey, setMetricKey ] = useState( 'sessions' );

	const sessions = useSessionsSeriesQuery( { period } );
	const requests = useRequestsSeriesQuery( { period } );
	const countriesQuery = useVisitsByCountryQuery( { period } );
	const countryConsent = useCountryReportsConsent( { dashboard: true } );

	const activeMetric =
		METRIC_OPTIONS.find( ( option ) => option.key === metricKey ) ??
		METRIC_OPTIONS[ 0 ];

	const areaData = useMemo( () => {
		const rows = toSeries(
			activeMetric.key === 'requests' ? requests.data : sessions.data,
			period
		);
		return rows.map( ( point ) => ( {
			name: point.name,
			[ activeMetric.key ]: point.value,
		} ) );
	}, [ activeMetric, requests.data, sessions.data, period ] );

	// Top five by name, the rest as "Other", and the total over every country.
	const countries = useMemo(
		() =>
			buildTopCountries(
				( Array.isArray( countriesQuery.data )
					? countriesQuery.data
					: []
				).map( ( country ) => ( {
					code: country.label,
					value: country.value,
				} ) ),
				{ formatValue: formatShortCount }
			),
		[ countriesQuery.data ]
	);

	// The CDN offer and the highlighted With CDN column are shown only once the
	// CDN gate has settled as locked — and never while the panel rejects the token
	// (the licence then reads free whatever the site holds) or while the plan is
	// another account's (that account changes it): neither has a CDN to sell.
	const { unlocked: cdnUnlocked, loading: cdnGateLoading } = useGate(
		PAGE_GATES.cdn.requires,
		{ passive: true }
	);
	const reconnect = useReconnectRequired();
	const elsewhere = useHeldByAnotherAccount();
	const showCdnOffer =
		! cdnGateLoading && ! cdnUnlocked && ! reconnect && ! elsewhere;

	// The ping columns follow the countries on the card, busiest first.
	const latencyCodes = useMemo(
		() => countries.rows.map( ( row ) => row.code ),
		[ countries.rows ]
	);
	const latencyQuery = useSiteLatencyQuery( { countries: latencyCodes } );
	const latencyPending = useSiteLatencyPolling( latencyCodes, latencyQuery );
	// Until the first answer the columns stand as still measuring, so the card
	// keeps its layout while the read is in flight.
	const latency = useMemo( () => {
		if ( undefined === latencyQuery.data && ! latencyQuery.isError ) {
			return {
				...buildCountryLatency(
					{ available: true, countries: [] },
					latencyCodes,
					true
				),
				showCdn: true,
			};
		}
		return (
			buildCountryLatency(
				latencyQuery.data,
				latencyCodes,
				latencyPending
			) ?? SESSIONS_ONLY
		);
	}, [
		latencyQuery.data,
		latencyQuery.isError,
		latencyCodes,
		latencyPending,
	] );

	// Two verdicts, not one: the series and the country breakdown are separate
	// reads, and this card pair is the case that showed why it matters — with
	// `volume-by-country` down, Top Countries must report it while Traffic
	// Analytics keeps its own "no traffic yet" copy.
	// …and the series verdict follows the *selected* metric for the same reason:
	// the chart draws one of the two reads, so with `sessions` down and
	// `requests` picked it would report a failure for data it is not showing.
	const activeSeries = activeMetric.key === 'requests' ? requests : sessions;

	return {
		trafficUnavailable: activeSeries.isError,
		countriesUnavailable: countriesQuery.isError,
		countriesLoading: countriesQuery.isLoading,
		countryConsent,
		metricKey,
		setMetricKey,
		metricOptions: METRIC_OPTIONS,
		activeLabel: activeMetric.label,
		areaData,
		seriesKeys: [ activeMetric.key ],
		colorByLabel: { [ activeMetric.key ]: CHART_BLUE },
		tooltipDataMaps: { [ activeMetric.key ]: activeMetric.label },
		xAxisInterval: tickIntervalFor( areaData.length ),
		countries,
		latency,
		cdnHref: showCdnOffer ? adminUrls.cdn ?? null : null,
		cdnHighlight: showCdnOffer,
	};
};
