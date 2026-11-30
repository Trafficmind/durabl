import { __ } from 'lib/i18n';
import { getCountryName } from 'lib/countries';
import { browserLabel } from 'lib/mappings';

const UNKNOWN = __( 'Unknown' );

/**
 * What a Visitor sessions series is called, by the dimension it breaks the
 * sessions down by. The model:
 *
 * - `country`: the country's name, else the code as it arrives;
 * - `browser`: the browser bucket's label (`browserLabel()`), a bucket no
 *   map names yet in its readable form;
 * - any other dimension (`referer`, `host`, `path`): free text, shown as it
 *   arrives without its `http://` or `https://` scheme and never relabelled;
 * - an empty value, in every dimension: "Unknown".
 *
 * @param {string} dimension the breakdown dimension
 * @param {*}      raw       the series value
 * @return {string} the label
 */
export const sessionSeriesLabel = ( dimension, raw ) => {
	const value = String( raw ?? '' ).trim();
	if ( ! value ) {
		return UNKNOWN;
	}
	if ( 'country' === dimension ) {
		return getCountryName( value ) || value;
	}
	if ( 'browser' === dimension ) {
		return browserLabel( value );
	}
	return value.replace( /^https?:\/\//, '' ) || UNKNOWN;
};
