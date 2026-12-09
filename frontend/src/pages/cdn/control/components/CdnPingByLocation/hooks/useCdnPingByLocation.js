import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { useToast } from 'components/Toast';
import { useCountryReportsConsent } from 'hooks/useCountryReportsConsent';
import {
	useRefreshSiteLatencyMutation,
	useSiteLatencyPolling,
	useSiteLatencyQuery,
} from 'hooks/useSiteLatencyApi';
import { useVisitsByCountryQuery } from 'hooks/useVisitsByCountryQuery';
import { DEFAULT_PERIOD } from 'constants/periods';
import {
	LatencyReasons,
	buildPingRows,
	filterPingRows,
	latencyUnavailableReason,
	latestMeasuredAt,
	pingCountries,
} from './buildPingRows';

const { siteHost = '' } = window.durabl ?? {};

// Why no round trip is shown, one sentence per `LatencyReasons` value.
const UNAVAILABLE_TEXT = {
	[ LatencyReasons.NOT_MEASURED ]: __(
		'Ping times could not be measured right now'
	),
	[ LatencyReasons.NOT_CONSENTED ]: __(
		'Without a Trafficmind account, ping times are measured only after Response time measurement is turned on in Settings → Privacy and data'
	),
	[ LatencyReasons.KEY_PENDING ]: __(
		'Ping times are being activated for this site. Try again in a few minutes'
	),
	[ LatencyReasons.KEY_REJECTED ]: __(
		'Ping times are not available: Trafficmind refused this site’s key'
	),
	[ LatencyReasons.HOST_NOT_VERIFIED ]: __(
		'Ping times could not be measured because this site’s address could not be verified'
	),
	[ LatencyReasons.HOST_NOT_MEASURABLE ]: __(
		'Without a Trafficmind account, ping times are measured only for a site at the root of its address on the standard port'
	),
};

/**
 * The ping test: the busiest visitor countries, each with the round trip to
 * this site's server and to the nearest edge, and the three figures above the
 * table. The search narrows the table only; the figures keep every country.
 */
export const useCdnPingByLocation = () => {
	const countriesQuery = useVisitsByCountryQuery( {
		period: DEFAULT_PERIOD,
	} );
	const countryConsent = useCountryReportsConsent();

	const countries = useMemo(
		() => pingCountries( countriesQuery.data ),
		[ countriesQuery.data ]
	);
	const codes = useMemo(
		() => countries.map( ( country ) => country.code ),
		[ countries ]
	);

	const latencyQuery = useSiteLatencyQuery( { countries: codes } );
	const latencyPending = useSiteLatencyPolling( codes, latencyQuery );
	const refreshMutation = useRefreshSiteLatencyMutation();
	// A first read with nothing to show yet, or "Run again" until it answers.
	const latencyLoading =
		refreshMutation.isPending ||
		( codes.length > 0 && ! latencyQuery.data && latencyQuery.isFetching );

	const { rows, summary } = useMemo(
		() =>
			buildPingRows(
				countries,
				latencyQuery.data,
				latencyPending || latencyLoading
			),
		[ countries, latencyQuery.data, latencyPending, latencyLoading ]
	);

	const unavailableReason = latencyUnavailableReason( {
		failed: latencyQuery.isError,
		latency: latencyQuery.data,
	} );

	const [ search, setSearch ] = useState( '' );
	const measuredAt = latestMeasuredAt( latencyQuery.data );

	// The panel says how long its re-measure cooldown has left, so the button
	// rests as long whatever reloads the page; it wakes when the time is up.
	const refreshIn = Number( latencyQuery.data?.refresh_in ) || 0;
	const refreshAt = latencyQuery.dataUpdatedAt + refreshIn * 1000;
	const [ now, setNow ] = useState( () => Date.now() );
	useEffect( () => {
		const wait = refreshAt - Date.now();
		if ( wait <= 0 ) {
			return undefined;
		}
		const timer = setTimeout( () => setNow( Date.now() ), wait );
		return () => clearTimeout( timer );
	}, [ refreshAt ] );
	const coolingDown = refreshIn > 0 && refreshAt > now;

	const toast = useToast();
	const handleRunAgain = () =>
		refreshMutation.mutate(
			{ countries: codes },
			{
				onSuccess: ( data ) => {
					if ( data?.refresh_limited ) {
						toast.warning(
							__(
								'The hourly measurement limit is reached. Try again later.'
							)
						);
					}
				},
			}
		);

	return {
		host: siteHost,
		checkedLabel: measuredAt
			? formatDateTimeStamp( measuredAt, { seconds: false } )
			: null,
		search,
		setSearch,
		rows: filterPingRows( rows, search ),
		hasRows: rows.length > 0,
		summary,
		handleRunAgain,
		// A measurement in progress shows as the button's loader, which also disables it.
		runAgainLoading: latencyLoading || latencyPending,
		runAgainDisabled:
			codes.length === 0 ||
			latencyQuery.data?.available === false ||
			coolingDown,
		latencyNote: UNAVAILABLE_TEXT[ unavailableReason ] ?? null,
		isLoading: countriesQuery.isLoading,
		unavailable: countriesQuery.isError,
		countryConsent,
	};
};
