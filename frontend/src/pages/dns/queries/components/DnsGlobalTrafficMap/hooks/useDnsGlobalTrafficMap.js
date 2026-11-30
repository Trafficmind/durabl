import { useMemo } from '@wordpress/element';
import { getCountryName } from 'lib/countries';
import { datacenterCountryCode } from 'lib/datacenters';
import { formatShortCount } from 'lib/format';
import { buildTopCountries } from 'components/TopCountries';

// Summed by ISO code: several data centers can sit in one country, and the
// code is what the Top Countries card needs for its flag. `info.country` is the
// English name, never a code.
export const aggregateByCountry = ( datacenterCounts ) => {
	const totals = {};
	datacenterCounts.forEach( ( item ) => {
		const code = datacenterCountryCode( item?.info );
		if ( ! code ) {
			return;
		}
		totals[ code ] = ( totals[ code ] || 0 ) + Number( item.count ?? 0 );
	} );
	return Object.entries( totals ).map( ( [ code, value ] ) => ( {
		code,
		value,
	} ) );
};

export const useDnsGlobalTrafficMap = ( datacenterCounts = [] ) => {
	const items = useMemo(
		() => aggregateByCountry( datacenterCounts ),
		[ datacenterCounts ]
	);

	const chartData = useMemo(
		() =>
			items.map( ( item ) => ( {
				name: getCountryName( item.code ),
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

	return { chartData, maxValue, countries };
};
