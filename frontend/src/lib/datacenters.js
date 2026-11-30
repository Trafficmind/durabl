import { __ } from 'lib/i18n';
import { getCountryName, hasCountry } from 'lib/countries';

// A data-center code carries its country as the second segment (`pdns-us-la`);
// these segments differ from the ISO 3166-1 alpha-2 code.
const SEGMENT_ISO_OVERRIDES = { uk: 'gb', sp: 'es' };

/**
 * ISO 3166-1 alpha-2 code (uppercase) read off a data-center code, or ''.
 *
 * @param {string} code data-center code, e.g. `pdns-uk-lon`
 * @return {string} e.g. `GB`
 */
export const countryCodeFromDatacenterCode = ( code ) => {
	const segment =
		String( code || '' )
			.toLowerCase()
			.split( '-' )[ 1 ] || '';
	const iso = ( SEGMENT_ISO_OVERRIDES[ segment ] ?? segment ).toUpperCase();
	return hasCountry( iso ) ? iso : '';
};

/**
 * Country of a data center's `info`: the panel's `country_code`, else derived
 * from the data-center code (a panel predating `country_code`, or a data center
 * its registry does not know). `info.country` is an English name, never a code.
 *
 * @param {Object} info `{ code, city, country, country_code }`
 * @return {string} uppercase ISO 3166-1 alpha-2, or ''
 */
export const datacenterCountryCode = ( info ) => {
	const code = String( info?.country_code || '' ).toUpperCase();
	return hasCountry( code )
		? code
		: countryCodeFromDatacenterCode( info?.code );
};

/**
 * "City, Country" with the country name localised; the bare code for a data
 * center the panel's registry does not know.
 *
 * @param {Object} info `{ code, city, country, country_code }`
 * @return {string} display label
 */
export const datacenterLabel = ( info ) => {
	const country = datacenterCountryCode( info );
	if ( info?.city && country ) {
		return `${ info.city }, ${ getCountryName( country ) }`;
	}
	if ( info?.city && info?.country ) {
		return `${ info.city }, ${ info.country }`;
	}
	return info?.code || __( 'Unknown' );
};
