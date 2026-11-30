import { useMemo } from '@wordpress/element';
import { formatShortCount } from 'lib/format';
import { useCountryReportsConsent } from 'hooks/useCountryReportsConsent';
import { buildTopCountries } from 'components/TopCountries';
import { useRequestsByCountryApi } from '../../../hooks/useOverviewApi';

/**
 * Top Countries view-model: the five busiest countries by requests, the rest
 * as "Other", and the total over every country.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {boolean} root0.isInitialized
 */
export const useRequestsByCountry = ( { period, isInitialized } ) => {
	const { data, unavailable } = useRequestsByCountryApi( {
		period,
		isInitialized,
	} );
	const countryConsent = useCountryReportsConsent();

	const countries = useMemo(
		() =>
			buildTopCountries(
				data.map( ( country ) => ( {
					code: country.label,
					value: country.value,
				} ) ),
				{ formatValue: formatShortCount }
			),
		[ data ]
	);

	return { ...countries, unavailable, countryConsent };
};
