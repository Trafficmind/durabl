import { __ } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';
import { FieldKinds } from '../headerKinds';

// The values each essential header row accepts, the first its default — the
// server's `EssentialHeadersPolicy::CHOICES`, pinned by
// `EssentialHeadersPolicyTest`.
export const ESSENTIAL_CHOICES = {
	content_type_options: [ 'nosniff' ],
	frame_options: [ 'SAMEORIGIN', 'DENY' ],
	xss_protection: [ '0', '1', '1; mode=block' ],
	referrer_policy: [
		'strict-origin-when-cross-origin',
		'no-referrer',
		'origin',
		'origin-when-cross-origin',
		'strict-origin',
		'same-origin',
	],
};

// Referrer policies that send the full page address to other sites; refused
// (`EssentialHeadersPolicy::UNSAFE_REFERRER_POLICIES`).
export const UNSAFE_REFERRER_POLICIES = [
	'unsafe-url',
	'no-referrer-when-downgrade',
];

// What a choice means, by row and value, shown beside the value the header
// carries. X-Content-Type-Options shows its one value alone.
const CHOICE_LABELS = {
	frame_options: {
		SAMEORIGIN: __( 'Frames on this site only' ),
		DENY: __( 'No frames at all' ),
	},
	xss_protection: {
		0: __( 'Disable the filter' ),
		1: __( 'Enable the filter' ),
		'1; mode=block': __( 'Enable the filter and block the page' ),
	},
	referrer_policy: {
		'strict-origin-when-cross-origin': __(
			'Send only the origin to other sites'
		),
		'no-referrer': __( 'Don’t send referrer information' ),
		origin: __( 'Send only the origin' ),
		'origin-when-cross-origin': __(
			'Send only the origin to other sites, HTTP included'
		),
		'strict-origin': __( 'Send only the origin, never to HTTP' ),
		'same-origin': __( 'Send the referrer within this site only' ),
	},
};

// One essential header row: its key is the server's row key, its header the
// header it sends.
const essential = ( key, header, description, extra ) => ( {
	key,
	header,
	description,
	options: ESSENTIAL_CHOICES[ key ].map( ( value ) => ( {
		value,
		label: CHOICE_LABELS[ key ]?.[ value ],
	} ) ),
	...extra,
} );

export const ESSENTIAL_FIELDS = [
	essential(
		'content_type_options',
		'X-Content-Type-Options',
		__( 'Prevent browsers from guessing MIME types' ),
		{ kind: FieldKinds.FIXED }
	),
	essential(
		'frame_options',
		'X-Frame-Options',
		joinSentences(
			__( 'Restrict framing to reduce clickjacking risk' ),
			/* translators: frame-ancestors is a CSP directive; keep it verbatim. */
			__( 'CSP frame-ancestors takes precedence' )
		),
		// The trigger shows the meaning alone; the menu still lists the
		// value under it.
		{ kind: FieldKinds.SELECT, triggerMeaningOnly: true }
	),
	essential(
		'xss_protection',
		'X-XSS-Protection',
		joinSentences(
			__( 'Control the legacy XSS filter in older browsers' ),
			__( 'Ignored by modern browsers' )
		),
		{ kind: FieldKinds.SELECT, triggerMeaningOnly: true }
	),
	essential(
		'referrer_policy',
		'Referrer-Policy',
		__( 'Control referrer information included in outgoing requests' ),
		{ kind: FieldKinds.SELECT }
	),
];
