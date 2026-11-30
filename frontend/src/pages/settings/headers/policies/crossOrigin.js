import { __ } from 'lib/i18n';
import { FieldKinds } from '../headerKinds';

// The values each cross-origin row accepts, the first its default — the
// server's `CrossOriginPolicy::CHOICES`, pinned by `CrossOriginPolicyTest`.
export const CROSS_ORIGIN_CHOICES = {
	opener_policy: [ 'same-origin', 'same-origin-allow-popups', 'unsafe-none' ],
	resource_policy: [ 'same-origin', 'same-site', 'cross-origin' ],
	embedder_policy: [ 'require-corp', 'credentialless', 'unsafe-none' ],
};

// What a choice means, by row and value, shown beside the value the header
// carries.
const CHOICE_LABELS = {
	opener_policy: {
		'same-origin': __( 'Isolate from other sites' ),
		'same-origin-allow-popups': __(
			'Isolate, but keep popups this site opens'
		),
		'unsafe-none': __( 'Do not isolate' ),
	},
	resource_policy: {
		'same-origin': __( 'This site only' ),
		'same-site': __( 'This site and its subdomains' ),
		'cross-origin': __( 'Any site' ),
	},
	embedder_policy: {
		'require-corp': __( 'Require resources to opt in' ),
		credentialless: __( 'Load cross-origin resources without credentials' ),
		'unsafe-none': __( 'No restriction' ),
	},
};

// One cross-origin row: its key is the server's row key, its header the
// header it sends. The trigger shows the meaning alone; the menu lists the
// value under it.
const crossOrigin = ( key, header, description ) => ( {
	key,
	header,
	description,
	kind: FieldKinds.SELECT,
	options: CROSS_ORIGIN_CHOICES[ key ].map( ( value ) => ( {
		value,
		label: CHOICE_LABELS[ key ][ value ],
	} ) ),
	triggerMeaningOnly: true,
} );

export const CROSS_ORIGIN_FIELDS = [
	crossOrigin(
		'opener_policy',
		'Cross-Origin-Opener-Policy',
		__( 'Control whether cross-origin windows can access this page' )
	),
	crossOrigin(
		'resource_policy',
		'Cross-Origin-Resource-Policy',
		__( 'Specify which origins may load this site’s resources' )
	),
	crossOrigin(
		'embedder_policy',
		'Cross-Origin-Embedder-Policy',
		__( 'Control which cross-origin resources this site’s pages may load' )
	),
];
