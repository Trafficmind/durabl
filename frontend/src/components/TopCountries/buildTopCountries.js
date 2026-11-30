import { getCountryName } from 'lib/countries';

// Countries listed by name before the rest fold into "Other".
const TOP_COUNTRIES = 5;

/**
 * Shape a per-country list into TopCountries' props: the busiest countries by
 * name, the rest as "Other", and the total over every country.
 *
 * @param {Array}    list                `{ code, value }[]`, any order
 * @param {Object}   options
 * @param {Function} options.formatValue value → display text
 * @param {boolean}  [options.additive]  false for a ranking of averages (page
 *                                       load time): summing those means
 *                                       nothing, so no "Other" row and no total
 * @param {number}   [options.limit]     countries listed by name, five by
 *                                       default
 * @return {{ rows: Array, other: ?Object, totalText: ?string, max: number }} TopCountries props
 */
export const buildTopCountries = (
	list,
	{ formatValue, additive = true, limit = TOP_COUNTRIES }
) => {
	const all = ( Array.isArray( list ) ? list : [] )
		.map( ( country ) => ( {
			code: country.code,
			name: getCountryName( country.code ) || country.code,
			value: Number( country.value ?? 0 ),
		} ) )
		.filter( ( country ) => country.value > 0 )
		.sort(
			( a, b ) => b.value - a.value || a.name.localeCompare( b.name )
		);
	const rows = all.slice( 0, limit ).map( ( country ) => ( {
		...country,
		valueText: formatValue( country.value ),
	} ) );

	if ( ! additive ) {
		return {
			rows,
			other: null,
			totalText: null,
			max: Math.max( rows[ 0 ]?.value ?? 0, 1 ),
		};
	}

	const otherValue = all
		.slice( limit )
		.reduce( ( sum, country ) => sum + country.value, 0 );
	const total = all.reduce( ( sum, country ) => sum + country.value, 0 );

	return {
		rows,
		// Only while there is a remainder — an "Other 0" row says nothing.
		other:
			otherValue > 0
				? { value: otherValue, valueText: formatValue( otherValue ) }
				: null,
		totalText: formatValue( total ),
		// "Other" can outgrow the busiest country; scale to whichever is
		// larger so its bar never saturates at the same width as #1.
		max: Math.max( rows[ 0 ]?.value ?? 0, otherValue, 1 ),
	};
};
