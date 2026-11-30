import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { UNKNOWN_CLIENT_KEY, browserLabel, clientKeyOf } from 'lib/mappings';
import { getBrowserIconUrl } from 'lib/browserIcons';
import {
	useThreatsByBrowserApi,
	useTopThreatsApi,
} from '../../../hooks/useSecurityEventsApi';
import {
	requestsTotal,
	trafficShare,
	formatShare,
} from '../../../trafficShare';
import { splitTop, sumOf } from '../../../topWithOthers';

// Browsers listed by name; the rest are summed under "Others".
const TOP_BROWSERS = 5;

// The route's ceiling: every browser it reports, so "Others" sums them all.
const BROWSER_LIMIT = 250;

// An unidentified browser — an empty value, or `unknown`/`others` in any case
// (`lib/mappings` → `clientKeyOf()`) — joins "Others" rather than take a row of
// its own.
const isUnknown = ( row ) => UNKNOWN_CLIENT_KEY === clientKeyOf( row.label );

/**
 * Browser share view-model: the five identified browsers with the most
 * threats — logo, friendly label and share — then "Others" summing the rest
 * and the unidentified ones when there is any.
 * A share is a row's threats over every request of the window (threats-top).
 * Sourced from the threats-by-browser endpoint.
 * @param {Object} root0
 * @param {string} root0.period page-level selected period.
 */
export const useBrowserShareCards = ( { period } ) => {
	const { data, unavailable } = useThreatsByBrowserApi( {
		period,
		limit: BROWSER_LIMIT,
	} );
	const { data: topThreats } = useTopThreatsApi( {
		period,
		isInitialized: true,
	} );
	const requests = requestsTotal( topThreats );

	const rows = useMemo( () => {
		const { top, rest } = splitTop( data, TOP_BROWSERS, isUnknown );
		const listed = top.map( ( row ) => ( {
			key: row.label,
			label: browserLabel( row.label ),
			shareText: formatShare( trafficShare( row.value ?? 0, requests ) ),
			iconUrl: getBrowserIconUrl( row.label ),
		} ) );

		const restThreats = sumOf( rest, 'value' );
		if ( restThreats <= 0 ) {
			return listed;
		}
		return [
			...listed,
			{
				key: 'others',
				label: __( 'Others' ),
				shareText: formatShare( trafficShare( restThreats, requests ) ),
				other: true,
			},
		];
	}, [ data, requests ] );

	return {
		unavailable,
		rows,
	};
};
