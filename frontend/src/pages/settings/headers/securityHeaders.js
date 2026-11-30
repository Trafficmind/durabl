import { FieldErrors, FieldKinds, HeaderPolicies } from './headerKinds';
import { CORS_FIELDS } from './policies/cors';
import {
	CROSS_ORIGIN_CHOICES,
	CROSS_ORIGIN_FIELDS,
} from './policies/crossOrigin';
import {
	CSP_FIELDS,
	CSP_MAX_SOURCE_LENGTH,
	CSP_MAX_SOURCES,
	EMBEDDING_DOMAINS_KEY,
} from './policies/csp';
import {
	ESSENTIAL_CHOICES,
	ESSENTIAL_FIELDS,
	UNSAFE_REFERRER_POLICIES,
} from './policies/essential';
import {
	HSTS_FIELDS,
	HSTS_MAX_AGES,
	PRELOAD_MIN_MAX_AGE,
} from './policies/hsts';
import { PERMISSION_VALUES, PERMISSIONS_FIELDS } from './policies/permissions';

/**
 * The rules every security header policy on Settings → Security headers
 * shares, over the rows each policy declares (`policies/*.js`): whether a
 * draft holds anything the server would refuse, and whether it differs from
 * what is saved. The policies, kinds of row and error codes are
 * `headerKinds.js`.
 */

const POLICY_FIELDS = {
	[ HeaderPolicies.ESSENTIAL ]: ESSENTIAL_FIELDS,
	[ HeaderPolicies.HSTS ]: HSTS_FIELDS,
	[ HeaderPolicies.PERMISSIONS ]: PERMISSIONS_FIELDS,
	[ HeaderPolicies.CSP ]: CSP_FIELDS,
	[ HeaderPolicies.CROSS_ORIGIN ]: CROSS_ORIGIN_FIELDS,
	[ HeaderPolicies.CORS ]: CORS_FIELDS,
};

// The CORS list a ticked choice row may not leave empty; the sandbox may (an
// empty sandbox is the strictest one, not a mistake).
const CHOICES_REQUIRED = new Set( [ 'allow_methods' ] );

// The same grammar as the server's `CorsPolicy::ORIGIN_PARTS`, which is also
// what a request's `Origin` is matched in: an ASCII DNS name or a bracketed IPv6
// address, an optional port. No wildcard, userinfo, `_`, path or query.
const ORIGIN = /^https?:\/\/(?:[a-z0-9.-]+|\[[0-9a-f:.]+\])(?::(\d{1,5}))?$/i;
const PORT_LIMIT = 65535;
// An RFC 7230 token: what a header name may consist of (`*` included).
const TOKEN = /^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/;
// What ends a CSP source: ASCII whitespace, a semicolon (the directive) or a
// comma (the policy).
const CSP_SEPARATOR = /[\t\n\v\f\r ;,]/;
// A CSP source holds printable ASCII only.
const CSP_NOT_PRINTABLE = /[^\x21-\x7E]/;
// The keywords a source list may hold, without their quotes — the server's
// `ContentSecurityPolicy::KEYWORDS`, compared case-insensitively.
// `ContentSecurityPolicyTest` reads this list, `NONCE_OR_HASH` and
// `ANCESTOR_SOURCE` by regex: keep each pattern literal on one line.
const CSP_KEYWORDS = [
	'self',
	'none',
	'unsafe-inline',
	'unsafe-eval',
	'strict-dynamic',
	'unsafe-hashes',
	'report-sample',
	'wasm-unsafe-eval',
];
// A nonce or a hash source without its quotes: the server's
// `ContentSecurityPolicy::NONCE_OR_HASH`.
const NONCE_OR_HASH =
	/^(?:nonce|sha256|sha384|sha512)-[A-Za-z0-9+/_-]+={0,2}$/i;
// The same grammar as the server's `ContentSecurityPolicy::ANCESTOR_SOURCE`: an
// origin allowed to embed a page, the host optionally starting with `*.`.
const ANCESTOR_SOURCE =
	/^https?:\/\/(?:(?:\*\.)?[a-z0-9.-]+|\[[0-9a-f:.]+\])(?::(\d{1,5}))?$/i;
const MAX_AGE_LIMIT = 2147483647;

// Split on ASCII whitespace and commas only, as the server does: any other
// space (a no-break space) stays inside its word, which the rules then refuse.
const words = ( value ) =>
	String( value ?? '' )
		.split( /[\t\n\v\f\r ,]+/ )
		.filter( Boolean );

// PHP's `trim()`: ASCII whitespace and NUL only, unlike `String#trim()`.
const asciiTrim = ( value ) =>
	String( value ?? '' ).replace( /^[\t\n\v\r\0 ]+|[\t\n\v\r\0 ]+$/g, '' );

const isOrigin = ( origin ) => {
	const match = ORIGIN.exec( origin );
	return Boolean( match ) && ! ( Number( match[ 1 ] ) > PORT_LIMIT );
};

// The server's `ResponseHeaders::fold_control_characters()`, which every stored
// header text goes through before its rules run: a run of control characters
// (CR and LF included) becomes one space.
const foldControlCharacters = ( value ) =>
	value.replace( /[\x00-\x1F\x7F]+/g, ' ' );

// Whether a source is a quoted keyword, whatever its case.
const isQuotedKeyword = ( item ) => {
	const match = /^'([a-z-]+)'$/i.exec( item );
	return (
		Boolean( match ) && CSP_KEYWORDS.includes( match[ 1 ].toLowerCase() )
	);
};

// Whether a source is a keyword, a nonce or a hash without its single quotes.
const isUnquotedKeyword = ( item ) =>
	CSP_KEYWORDS.includes( item.toLowerCase() ) || NONCE_OR_HASH.test( item );

const isAncestorSource = ( item ) => {
	const match = ANCESTOR_SOURCE.exec( item );
	return Boolean( match ) && ! ( Number( match[ 1 ] ) > PORT_LIMIT );
};

/**
 * A CSP source list as the server's `ContentSecurityPolicy::normalize()` reads
 * it: text split on ASCII whitespace, a list's strings kept, control
 * characters folded into spaces, empties and repeats dropped — a keyword
 * repeats whatever its case.
 *
 * @param {*} value a row's value
 * @return {string[]} the sources
 */
export const cspSources = ( value ) => {
	let items = [];
	if ( 'string' === typeof value ) {
		items = foldControlCharacters( value ).split( /[\t\n\v\f\r ]+/ );
	} else if ( Array.isArray( value ) ) {
		items = value.filter( ( item ) => 'string' === typeof item );
	}

	const seen = new Set();
	return items.map( foldControlCharacters ).filter( ( item ) => {
		const key = isQuotedKeyword( item ) ? item.toLowerCase() : item;
		if ( ! item || seen.has( key ) ) {
			return false;
		}
		seen.add( key );
		return true;
	} );
};

// The length of a text in UTF-8 bytes, as PHP's `strlen()` measures it.
const utf8Length = ( text ) => {
	let length = 0;
	for ( const character of text ) {
		const code = character.codePointAt( 0 );
		if ( code < 0x80 ) {
			length += 1;
		} else if ( code < 0x800 ) {
			length += 2;
		} else if ( code < 0x10000 ) {
			length += 3;
		} else {
			length += 4;
		}
	}
	return length;
};

// Whether a source is longer than the server takes.
const isTooLong = ( item ) =>
	'string' === typeof item && utf8Length( item ) > CSP_MAX_SOURCE_LENGTH;

// Why a CSP source row or `embedding_domains` breaks the limits the server
// puts on every submitted row, ticked or not, or `null` — the server's
// `ContentSecurityPolicy::accepts()`, which counts the list as sent, repeats
// included.
const sourceLimitError = ( value ) => {
	if ( ! Array.isArray( value ) ) {
		return null;
	}
	if ( value.length > CSP_MAX_SOURCES ) {
		return FieldErrors.TOO_MANY;
	}
	return value.some( isTooLong ) ? FieldErrors.TOO_LONG : null;
};

// Why a ticked CSP source row or `embedding_domains` would be refused, or
// `null` — the server's `ContentSecurityPolicy::field_error()`.
const sourceListError = ( key, value ) => {
	const sources = cspSources( value );
	if ( ! sources.length ) {
		return FieldErrors.REQUIRED;
	}
	if ( EMBEDDING_DOMAINS_KEY === key ) {
		return sources.every( isAncestorSource )
			? null
			: FieldErrors.ANCESTOR_SOURCE;
	}
	if ( sources.length > CSP_MAX_SOURCES ) {
		return FieldErrors.TOO_MANY;
	}
	if ( sources.some( ( item ) => CSP_SEPARATOR.test( item ) ) ) {
		return FieldErrors.SEPARATOR;
	}
	if ( sources.some( ( item ) => CSP_NOT_PRINTABLE.test( item ) ) ) {
		return FieldErrors.CHARACTER;
	}
	if ( sources.some( isUnquotedKeyword ) ) {
		return FieldErrors.UNQUOTED_KEYWORD;
	}
	return sources.length > 1 &&
		sources.some( ( item ) => "'none'" === item.toLowerCase() )
		? FieldErrors.NONE_COMBINED
		: null;
};

/**
 * Which chips of a CSP source row or `embedding_domains` the rules refuse, one
 * flag per item of the list as drawn: in either row a source longer than
 * `CSP_MAX_SOURCE_LENGTH` and every source past `CSP_MAX_SOURCES`; then a
 * source outside the origin grammar (`embedding_domains`), or one with a
 * separator or a character other than printable ASCII, a keyword without its
 * quotes and `'none'` beside another source (a source row). An unticked row
 * is held to the limits alone, as `fieldError()` holds it.
 *
 * @param {string}  key           the row key
 * @param {*}       value         the row's value
 * @param {boolean} [ticked=true] whether the row is ticked
 * @return {boolean[]} whether each chip is refused
 */
export const invalidSources = ( key, value, ticked = true ) => {
	const list = Array.isArray( value ) ? value : [];
	const sources = list.map( ( item ) =>
		foldControlCharacters( String( item ) )
	);
	const overLimit = ( index ) =>
		index >= CSP_MAX_SOURCES || isTooLong( list[ index ] );
	if ( ! ticked ) {
		return sources.map( ( item, index ) => overLimit( index ) );
	}
	if ( EMBEDDING_DOMAINS_KEY === key ) {
		return sources.map(
			( item, index ) => overLimit( index ) || ! isAncestorSource( item )
		);
	}
	const combined = cspSources( value ).length > 1;
	return sources.map(
		( item, index ) =>
			overLimit( index ) ||
			CSP_SEPARATOR.test( item ) ||
			CSP_NOT_PRINTABLE.test( item ) ||
			isUnquotedKeyword( item ) ||
			( combined && "'none'" === item.toLowerCase() )
	);
};

// A Permissions-Policy item, as `PermissionsPolicy::PERMISSION_ITEM`:
// `feature=*` or `feature=( … )`, the feature a lowercase letter followed by
// lowercase letters, digits and hyphens.
const PERMISSION_ITEM = /^([a-z][a-z0-9-]*)=(?:(\*)|\(([^()]*)\))$/;
// What a Permissions-Policy text may hold besides the grammar: printable
// ASCII, the space and the tab.
const PERMISSION_CHARACTERS = /^[\t\x20-\x7E]*$/;

// An allowlist member: `self`, or an origin in double quotes in the grammar the
// CORS origins use.
const isAllowlistMember = ( member ) => {
	if ( 'self' === member ) {
		return true;
	}
	const quoted = /^"([^"]*)"$/.exec( member );
	return Boolean( quoted ) && isOrigin( quoted[ 1 ] );
};

// Whether a Permissions-Policy text is in the grammar: comma-separated items,
// each trimmed of spaces and tabs, every allowlist member valid. `()` denies
// the feature everywhere.
const isPermissionsPolicy = ( value ) =>
	value.split( ',' ).every( ( item ) => {
		const match = PERMISSION_ITEM.exec(
			item.replace( /^[\t ]+|[\t ]+$/g, '' )
		);
		if ( ! match ) {
			return false;
		}
		if ( match[ 2 ] ) {
			return true;
		}
		return match[ 3 ]
			.split( /[\t ]+/ )
			.filter( Boolean )
			.every( isAllowlistMember );
	} );

// A whole number as the server reads one for the HSTS `max_age`: an integer, or
// up to ten digits; anything else reads as `null`.
const wholeNumber = ( value ) => {
	if ( Number.isInteger( value ) ) {
		return value;
	}
	return 'string' === typeof value && /^[0-9]{1,10}$/.test( value )
		? Number( value )
		: null;
};

// The features an item of a Permissions-Policy text names, in its order.
const permissionFeatures = ( value ) =>
	value
		.split( ',' )
		.map(
			( item ) =>
				PERMISSION_ITEM.exec(
					item.replace( /^[\t ]+|[\t ]+$/g, '' )
				)?.[ 1 ]
		);

// The names of the features that have a row of their own.
const FEATURE_ROWS = new Set(
	PERMISSIONS_FIELDS.filter( ( field ) => 'other' !== field.key ).map(
		( field ) => field.key
	)
);

// Why a ticked value picked from a list would be refused, or `null`: a value
// off the list (exact case, after the server's folding).
const choiceError = ( choices, value ) =>
	choices.includes( foldControlCharacters( String( value ?? '' ) ) )
		? null
		: FieldErrors.CHOICE;

/**
 * Why one ticked row of the essential, HSTS, Permissions Policy or
 * cross-origin policy would be refused, or `null` — the server's
 * `field_error()` of that policy over a value its `normalize()` read.
 *
 * @param {string} policy one of `HeaderPolicies`
 * @param {string} key    the row key
 * @param {*}      value  the row's value
 * @return {string|null|undefined} one of `FieldErrors`, `null`, or
 *   `undefined` for a policy these rules do not cover
 */
const choicePolicyFieldError = ( policy, key, value ) => {
	if ( HeaderPolicies.ESSENTIAL === policy ) {
		if (
			'referrer_policy' === key &&
			UNSAFE_REFERRER_POLICIES.includes( value )
		) {
			return FieldErrors.UNSAFE_REFERRER;
		}
		return choiceError( ESSENTIAL_CHOICES[ key ] ?? [], value );
	}

	if ( HeaderPolicies.CROSS_ORIGIN === policy ) {
		return choiceError( CROSS_ORIGIN_CHOICES[ key ] ?? [], value );
	}

	if ( HeaderPolicies.HSTS === policy ) {
		if ( 'max_age' !== key ) {
			return null;
		}
		// A malformed value reads as `max_age: 0`, which no period matches.
		const seconds = wholeNumber( value ) ?? 0;
		return HSTS_MAX_AGES.some( ( option ) => option.value === seconds )
			? null
			: FieldErrors.CHOICE;
	}

	if ( HeaderPolicies.PERMISSIONS === policy ) {
		if ( 'other' !== key ) {
			return PERMISSION_VALUES.includes( value )
				? null
				: FieldErrors.CHOICE;
		}
		const text = foldControlCharacters( String( value ?? '' ) );
		if ( ! asciiTrim( text ) ) {
			return FieldErrors.REQUIRED;
		}
		if ( ! PERMISSION_CHARACTERS.test( text ) ) {
			return FieldErrors.CHARACTER;
		}
		if ( ! isPermissionsPolicy( text ) ) {
			return FieldErrors.SYNTAX;
		}
		const features = permissionFeatures( text );
		return features.some(
			( name, index ) =>
				FEATURE_ROWS.has( name ) || features.indexOf( name ) !== index
		)
			? FieldErrors.DUPLICATE_FEATURE
			: null;
	}

	return undefined;
};

/**
 * Why one row would be refused, or `null`. An unticked row is not sent as a
 * header, so its rules are not checked; it is still saved, so a source list
 * is held to the limits the server puts on every submitted row.
 *
 * @param {string} policy one of `HeaderPolicies`
 * @param {Object} field  a row definition
 * @param {Object} entry  `{ send, value }`
 * @return {string|null} one of `FieldErrors`, or `null`
 */
export const fieldError = ( policy, field, entry ) => {
	const limitError =
		FieldKinds.CHIPS === field.kind
			? sourceLimitError( entry?.value )
			: null;
	if ( limitError || ! entry?.send ) {
		return limitError;
	}
	const { value } = entry;

	const choiceRule = choicePolicyFieldError( policy, field.key, value );
	if ( undefined !== choiceRule ) {
		return choiceRule;
	}

	switch ( field.kind ) {
		case FieldKinds.CHOICES:
			return CHOICES_REQUIRED.has( field.key ) && ! value?.length
				? FieldErrors.REQUIRED
				: null;
		case FieldKinds.SECONDS: {
			const text = asciiTrim( value );
			const seconds = Number( text );
			return /^\d+$/.test( text ) && seconds <= MAX_AGE_LIMIT
				? null
				: FieldErrors.SECONDS;
		}
		case FieldKinds.CHIPS:
			return sourceListError( field.key, value );
		case FieldKinds.TEXT: {
			const text = asciiTrim( value );
			if ( ! text ) {
				return FieldErrors.REQUIRED;
			}
			if ( 'allow_origin' === field.key ) {
				return '*' === text || words( text ).every( isOrigin )
					? null
					: FieldErrors.ORIGIN;
			}
			return words( text ).every( ( name ) => TOKEN.test( name ) )
				? null
				: FieldErrors.HEADER_NAME;
		}
		default:
			return null;
	}
};

/**
 * Every refused row of a draft, `{ [key]: error }` — empty when it can be saved.
 *
 * @param {string} policy one of `HeaderPolicies`
 * @param {Object} draft  `{ enabled, fields }`
 * @return {Object} errors by row key
 */
export const policyErrors = ( policy, draft ) => {
	const errors = Object.fromEntries(
		( POLICY_FIELDS[ policy ] ?? [] )
			.map( ( field ) => [
				field.key,
				fieldError( policy, field, draft?.fields?.[ field.key ] ),
			] )
			.filter( ( [ , error ] ) => error )
	);

	// Browsers refuse a credentialed response whose allowed origin is `*`, so
	// that pair would break every credentialed request it is meant to allow.
	const origin = draft?.fields?.allow_origin;
	const credentials = draft?.fields?.allow_credentials;
	if (
		HeaderPolicies.CORS === policy &&
		! errors.allow_origin &&
		origin?.send &&
		'*' === asciiTrim( origin.value ) &&
		credentials?.send &&
		credentials.value
	) {
		errors.allow_origin = FieldErrors.CREDENTIALS_WILDCARD;
	}

	// The preload lists take a domain only with includeSubDomains and a
	// max-age of at least one year (`HstsPolicy::errors()`).
	const fields = draft?.fields ?? {};
	if (
		HeaderPolicies.HSTS === policy &&
		fields.preload?.send &&
		! (
			fields.include_subdomains?.send &&
			fields.max_age?.send &&
			! errors.max_age &&
			( wholeNumber( fields.max_age.value ) ?? 0 ) >= PRELOAD_MIN_MAX_AGE
		)
	) {
		errors.preload = FieldErrors.PRELOAD_REQUIREMENTS;
	}

	return errors;
};

/**
 * The rows a save was refused for — a 400's `data.fields`, `{ [key]: error }` —
 * while the draft is still the one that was submitted; an edit clears them.
 *
 * @param {Object} error     the save's error, if any
 * @param {Object} submitted the draft that was saved
 * @param {Object} draft     the draft as it is now
 * @return {Object} errors by row key
 */
export const refusedErrors = ( error, submitted, draft ) => {
	const fields = error?.data?.fields;
	if ( ! fields || 'object' !== typeof fields || Array.isArray( fields ) ) {
		return {};
	}
	return policyChanged( submitted, draft ) ? {} : fields;
};

/**
 * A choice list with one value ticked or unticked, keeping the others' order.
 *
 * @param {Array}  list  the values ticked now
 * @param {string} value the one clicked
 * @return {Array} the values ticked after the click
 */
export const toggleChoice = ( list, value ) => {
	const current = Array.isArray( list ) ? list : [];
	return current.includes( value )
		? current.filter( ( item ) => item !== value )
		: [ ...current, value ];
};

/**
 * The id a policy's form registers with on the page's "Unsaved changes" bar
 * (`useUnsavedForm`), so another screen can ask whether that form holds an edit.
 *
 * @param {string} policy one of `HeaderPolicies`
 * @return {string} the form id
 */
export const headerFormId = ( policy ) => `headers-${ policy }`;

/**
 * A row after its tick is toggled. A row that always sends one value (`FIXED`)
 * also takes that value, so a stored value the server refuses is repaired by
 * ticking the row; a `FLAG` row takes `true`.
 *
 * @param {string} policy one of `HeaderPolicies`
 * @param {string} key    the row key
 * @param {Object} entry  `{ send, value }`
 * @return {Object} the row's change: `{ send }`, plus `value` on a `FIXED` or `FLAG` row
 */
export const toggledSend = ( policy, key, entry ) => {
	const field = ( POLICY_FIELDS[ policy ] ?? [] ).find(
		( item ) => item.key === key
	);
	const send = ! entry?.send;

	if ( FieldKinds.FLAG === field?.kind ) {
		return { send, value: true };
	}

	return FieldKinds.FIXED === field?.kind
		? { send, value: field.options[ 0 ].value }
		: { send };
};

/**
 * Whether a draft says anything the saved policy does not.
 *
 * @param {Object} draft
 * @param {Object} saved
 * @return {boolean} whether there is something to save
 */
export const policyChanged = ( draft, saved ) =>
	JSON.stringify( draft ?? null ) !== JSON.stringify( saved ?? null );

/**
 * A duration in whole days, hours or minutes — the largest unit that divides it
 * — for the hint beside the preflight cache time. `null` for a value that is not
 * a whole number of minutes, which the hint then leaves out.
 *
 * @param {string|number} value seconds
 * @return {{unit: string, count: number}|null} the duration
 */
export const durationOf = ( value ) => {
	const text = String( value ?? '' ).trim();
	if ( ! /^\d+$/.test( text ) ) {
		return null;
	}
	const seconds = Number( text );
	if ( seconds > 0 && 0 === seconds % 86400 ) {
		return { unit: 'day', count: seconds / 86400 };
	}
	if ( seconds > 0 && 0 === seconds % 3600 ) {
		return { unit: 'hour', count: seconds / 3600 };
	}
	if ( seconds > 0 && 0 === seconds % 60 ) {
		return { unit: 'minute', count: seconds / 60 };
	}
	return null;
};
