import { useMemo } from '@wordpress/element';
import { getCountryName } from 'lib/countries';
import { formatShortCount } from 'lib/format';
import { buildTopCountries } from 'components/TopCountries';
import { countryRequestTotal } from '../../../constants';

/**
 * @param {Object} root0
 * @param {Object} root0.analytics `useBotDetectionAnalyticsApi`'s normalized payload
 */
export const useBlockedByCountry = ( { analytics } ) => {
	// The map and the Top Countries card read the same items: the requests per
	// country over every action. A country with none drops out instead of
	// sitting at zero.
	const items = useMemo(
		() =>
			analytics.blocked_by_country
				.map( ( item ) => ( {
					code: item.country_code,
					value: countryRequestTotal( item ),
				} ) )
				.filter( ( item ) => item.value > 0 ),
		[ analytics.blocked_by_country ]
	);

	const chartData = useMemo(
		() =>
			items.map( ( item ) => ( {
				name: getCountryName( item.code ) || item.code,
				value: item.value,
			} ) ),
		[ items ]
	);

	const maxValue = useMemo(
		() => Math.max( 1, ...chartData.map( ( country ) => country.value ) ),
		[ chartData ]
	);

	const countries = useMemo(
		() => buildTopCountries( items, { formatValue: formatShortCount } ),
		[ items ]
	);

	return {
		chartData,
		maxValue,
		countries,
	};
};
