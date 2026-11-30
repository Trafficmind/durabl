import { useMemo } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/utils';
import { getCountryName } from 'lib/countries';
import { useCountryReportsConsent } from 'hooks/useCountryReportsConsent';
import {
	useThreatsByCountryApi,
	useTopThreatsApi,
} from '../../../hooks/useSecurityEventsApi';
import {
	requestsTotal,
	trafficShare,
	formatShare,
} from '../../../trafficShare';
import { splitTop, sumOf } from '../../../topWithOthers';

// Countries listed by name; the rest are summed under "Others".
const TOP_COUNTRIES = 5;

// The route's ceiling: every country it reports, so "Others" sums them all.
const COUNTRY_LIMIT = 250;

/**
 * Threat Sources by Country view-model. Maps the threats-by-country endpoint
 * (`{ label, value, total_users, total_requests }`) into table rows — the five
 * countries with the most threats, then "Others" summing the rest when there
 * is any; the share is a row's threats over every request of the window
 * (threats-top).
 * @param {Object} root0
 * @param {string} root0.period page-level selected period.
 */
export const useThreatSourcesByCountry = ( { period } = {} ) => {
	const { data, unavailable } = useThreatsByCountryApi( {
		period,
		limit: COUNTRY_LIMIT,
	} );
	const { data: topThreats } = useTopThreatsApi( {
		period,
		isInitialized: true,
	} );
	const requests = requestsTotal( topThreats );
	const countryConsent = useCountryReportsConsent();

	const rows = useMemo( () => {
		const { top, rest } = splitTop( data, TOP_COUNTRIES );
		const toRow = ( { code, name, threats, totalRequests, users } ) => ( {
			code,
			name,
			requests: formatNumberShort( totalRequests ),
			threats: formatNumberShort( threats ),
			visitors: formatNumberShort( users ),
			shareText: formatShare( trafficShare( threats, requests ) ),
		} );

		const listed = top.map( ( item ) =>
			toRow( {
				code: item.label,
				name: getCountryName( item.label ) || item.label,
				threats: item.value ?? 0,
				totalRequests: item.total_requests ?? 0,
				users: item.total_users ?? 0,
			} )
		);

		const restThreats = sumOf( rest, 'value' );
		if ( restThreats <= 0 ) {
			return listed;
		}
		return [
			...listed,
			{
				...toRow( {
					code: 'others',
					name: __( 'Others' ),
					threats: restThreats,
					totalRequests: sumOf( rest, 'total_requests' ),
					users: sumOf( rest, 'total_users' ),
				} ),
				other: true,
			},
		];
	}, [ data, requests ] );

	return { rows, unavailable, countryConsent };
};
