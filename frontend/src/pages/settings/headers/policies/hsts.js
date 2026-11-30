import { __ } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';
import { FieldKinds } from '../headerKinds';

// One `max-age` the HSTS row offers, in seconds.
const maxAge = ( seconds, label ) => ( { value: seconds, label } );

// The HSTS (HTTP Strict Transport Security) periods — the server's
// `HstsPolicy::MAX_AGES`, pinned by `HstsPolicyTest`.
export const HSTS_MAX_AGES = [
	maxAge( 300, __( '5 minutes' ) ),
	maxAge( 86400, __( '1 day' ) ),
	maxAge( 604800, __( '1 week' ) ),
	maxAge( 2592000, __( '30 days' ) ),
	maxAge( 15768000, __( '6 months' ) ),
	maxAge( 31536000, __( '1 year' ) ),
	maxAge( 63072000, __( '2 years' ) ),
];

// The shortest `max-age` a ticked `preload` accepts
// (`HstsPolicy::PRELOAD_MIN_MAX_AGE`): one year.
export const PRELOAD_MIN_MAX_AGE = 31536000;

// One HSTS row; its key is the server's row key, its header the directive it
// adds (`HstsPolicy::DIRECTIVES`, pinned by `HstsPolicyTest`).
const hsts = ( key, header, description, extra ) => ( {
	key,
	header,
	description,
	...extra,
} );

export const HSTS_FIELDS = [
	hsts(
		'max_age',
		'max-age',
		__( 'Duration browsers enforce HTTPS for this site' ),
		{
			kind: FieldKinds.SELECT,
			options: HSTS_MAX_AGES,
			labelOnly: true,
			placeholder: __( 'Choose a period' ),
		}
	),
	hsts(
		'include_subdomains',
		'includeSubDomains',
		__( 'Apply HSTS to all subdomains' ),
		{ kind: FieldKinds.FLAG }
	),
	hsts(
		'preload',
		'preload',
		joinSentences(
			__( 'Allow HSTS preloading' ),
			/* translators: includeSubDomains and max-age are HSTS directives; keep them verbatim. */
			__( 'Requires includeSubDomains and a 1-year max-age' )
		),
		{ kind: FieldKinds.FLAG }
	),
];

/**
 * The HSTS card's rows, each flag with the caution its tick shows. The
 * includeSubDomains caution names a network's sites or not; both variants are
 * translated before one is chosen (frontend/CLAUDE.md, i18n).
 *
 * @param {boolean} network the site is a multisite network (`isMultisite()`)
 * @return {Array} the rows of `HSTS_FIELDS`, the flags with their `caution`
 */
export const hstsFields = ( network ) => {
	const subdomains = {
		network: __(
			'HSTS will require HTTPS for every subdomain, including network sites, mail and staging hosts, throughout the configured period'
		),
		site: __(
			'HSTS will require HTTPS for every subdomain, including mail and staging hosts, throughout the configured period'
		),
	};
	const cautions = {
		include_subdomains: subdomains[ network ? 'network' : 'site' ],
		preload: joinSentences(
			__( 'Preloading covers this domain and every subdomain' ),
			__(
				'Browsers keep it after this setting is turned off, and removal from the preload list takes months'
			)
		),
	};

	return HSTS_FIELDS.map( ( field ) =>
		cautions[ field.key ]
			? { ...field, caution: cautions[ field.key ] }
			: field
	);
};
