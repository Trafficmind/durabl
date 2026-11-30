import { __, formatDate } from 'lib/i18n';
import { getCountryName } from 'lib/countries';

const IPV4 =
	/^(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(\.(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}$/;

// Hex groups and colons, at most one `::`, optionally ending in an IPv4 tail.
const IPV6 = /^(?=.*:)[0-9a-f:]+(:(\d{1,3}\.){3}\d{1,3})?$/i;

// Dot-separated ASCII labels of letters, digits and hyphens, ending in a
// letters-only or punycode (xn--) top-level label: contract/whois/query.json.
const DOMAIN =
	/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{1,59})$/i;

/**
 * A domain's ASCII form, as the server converts it: an internationalised name
 * (`münchen.de`) through the browser's own IDNA, anything else unchanged; null
 * for a name the browser will not read as a host.
 *
 * @param {string} domain the normalised query
 * @return {?string} the ASCII form
 */
const asciiDomain = ( domain ) => {
	// eslint-disable-next-line no-control-regex
	if ( /^[\x00-\x7f]*$/.test( domain ) ) {
		return domain;
	}
	try {
		return new URL( `http://${ domain }` ).hostname;
	} catch {
		return null;
	}
};

// Registry fields that hold a date, shown as "Mar 4, 2019".
const DATE_KEYS = [ 'registered', 'last_updated', 'expires' ];

// The DNSSEC row is a label, not text (contract/whois/record.json): each one
// is translated here.
const DNSSEC_TEXT = {
	signed: __( 'Signed' ),
	unsigned: __( 'Unsigned' ),
};

/**
 * What the lookup is asked for: trimmed, a domain lower-cased and without a
 * scheme, path or trailing dot, so a pasted URL works.
 *
 * @param {string} value what the operator typed
 * @return {string} the query
 */
export const normalizeWhoisQuery = ( value = '' ) => {
	const trimmed = value.trim();
	if ( IPV4.test( trimmed ) || IPV6.test( trimmed ) ) {
		return trimmed;
	}
	return trimmed
		.replace( /^[a-z]+:\/\//i, '' )
		.replace( /[/?#].*$/, '' )
		.replace( /\.$/, '' )
		.toLowerCase();
};

/**
 * @param {string} query a normalized query
 * @return {'ip'|'domain'|null} what it is, or null for neither
 */
export const whoisQueryKind = ( query ) => {
	if ( IPV4.test( query ) ) {
		return 'ip';
	}
	if ( IPV6.test( query ) && ( query.match( /::/g ) ?? [] ).length <= 1 ) {
		return 'ip';
	}
	const ascii = asciiDomain( query );
	return null !== ascii && DOMAIN.test( ascii ) ? 'domain' : null;
};

/**
 * A row's value as the card shows it: a date in the UI's locale, a country
 * code as its name, the DNSSEC label translated, anything else as given.
 *
 * @param {string} key   the row's key
 * @param {string} value the registry's value
 * @return {string} the text
 */
export const whoisValueText = ( key, value ) => {
	if ( DATE_KEYS.includes( key ) && /^\d{4}-\d{2}-\d{2}/.test( value ) ) {
		return formatDate( value, {
			month: 'short',
			day: 'numeric',
			year: 'numeric',
			timeZone: 'UTC',
		} );
	}
	if ( key === 'country' && /^[A-Z]{2}$/i.test( value ) ) {
		return getCountryName( value );
	}
	if ( key === 'dnssec' && DNSSEC_TEXT[ value ] ) {
		return DNSSEC_TEXT[ value ];
	}
	return value;
};
