import { __ } from 'lib/i18n';
import { FieldKinds } from '../headerKinds';

// The sandbox exceptions — the server's `ContentSecurityPolicy::SANDBOX_TOKENS`,
// pinned by `ContentSecurityPolicyTest`, which reads each `value: 'allow-…'`.
const SANDBOX = [
	{ value: 'allow-downloads', label: __( 'Downloads' ) },
	{ value: 'allow-forms', label: __( 'Forms' ) },
	{ value: 'allow-modals', label: __( 'Modals' ) },
	{ value: 'allow-orientation-lock', label: __( 'Orientation lock' ) },
	{ value: 'allow-pointer-lock', label: __( 'Pointer lock' ) },
	{ value: 'allow-popups', label: __( 'Popups' ) },
	{
		value: 'allow-popups-to-escape-sandbox',
		label: __( 'Popups to escape sandbox' ),
	},
	{ value: 'allow-presentation', label: __( 'Presentation' ) },
	{ value: 'allow-same-origin', label: __( 'Same origin' ) },
	{ value: 'allow-scripts', label: __( 'Scripts' ) },
	{ value: 'allow-top-navigation', label: __( 'Top navigation' ) },
];

// What each CSP source directive does (Settings design, Figma 11205:87055).
// Kept apart from the rows so `source( '<directive>' )` stays on one line:
// `ContentSecurityPolicyTest` reads the directives from that call.
const CSP_DESCRIPTIONS = {
	'default-src': __(
		'Default source policy for resource types without an explicit directive'
	),
	'script-src': __( 'Allowed sources for JavaScript and WebAssembly' ),
	'style-src': __( 'Allowed sources for stylesheets and inline styles' ),
	'img-src': __( 'Allowed image sources' ),
	'font-src': __( 'Allowed font sources' ),
	'connect-src':
		/* translators: fetch, XMLHttpRequest and WebSocket are web API names; keep them verbatim. */
		__(
			'Allowed destinations for Fetch, XMLHttpRequest and WebSocket connections'
		),
	'media-src': __( 'Allowed audio and video sources' ),
	'object-src':
		/* translators: <object> and <embed> are HTML elements; keep them verbatim. */
		__( 'Allowed sources for object and embed elements' ),
	'child-src': __( 'Allowed sources for frames and workers' ),
	'worker-src': __( 'Allowed sources for web workers and service workers' ),
	'manifest-src': __( 'Allowed sources for the web app manifest' ),
	'script-src-elem':
		/* translators: <script> is an HTML element; keep it verbatim. */
		__( 'Valid sources for <script> elements' ),
	'script-src-attr':
		/* translators: onclick is an HTML attribute; keep it verbatim. */
		__( 'Rules for inline event handlers, such as onclick' ),
	'style-src-elem':
		/* translators: <style> and <link> are HTML elements; keep them verbatim. */
		__( 'Allowed sources for style elements and linked stylesheets' ),
	'style-src-attr': __( 'Rules for inline style attributes' ),
	'base-uri':
		/* translators: <base> is an HTML element; keep it verbatim. */
		__( 'Allowed URLs for the document’s base element' ),
	'form-action': __( 'Allowed destinations for form submissions' ),
};

// One CSP source directive: a list of sources, a chip each.
const source = ( key ) => ( {
	key,
	header: key,
	description: CSP_DESCRIPTIONS[ key ],
	kind: FieldKinds.CHIPS,
} );

// The values the `frame-ancestors` row offers, the first its default — the
// server's `ContentSecurityPolicy::FRAME_ANCESTORS_CHOICES`, pinned by
// `ContentSecurityPolicyTest`.
export const FRAME_ANCESTORS_CHOICES = [ 'self', 'none' ];

// The most sources a CSP row holds (`ContentSecurityPolicy::MAX_SOURCES`).
export const CSP_MAX_SOURCES = 100;

// The longest source a CSP row holds, in UTF-8 bytes
// (`ContentSecurityPolicy::MAX_SOURCE_LENGTH`).
export const CSP_MAX_SOURCE_LENGTH = 255;

// What each `frame-ancestors` value means; the select shows the meaning alone.
const FRAME_ANCESTORS_LABELS = {
	self: __( 'This site only' ),
	none: __( 'No sites' ),
};

const FRAME_ANCESTORS_FIELD = {
	key: 'frame-ancestors',
	header: 'frame-ancestors',
	description: __( 'Origins allowed to embed this page' ),
	kind: FieldKinds.SELECT,
	options: FRAME_ANCESTORS_CHOICES.map( ( value ) => ( {
		value,
		label: FRAME_ANCESTORS_LABELS[ value ],
	} ) ),
	labelOnly: true,
};

// The origins besides `frame-ancestors`' choice that may embed a page; never
// a directive of its own (`CspHeaders::value()`).
export const EMBEDDING_DOMAINS_KEY = 'embedding_domains';

const EMBEDDING_DOMAINS_FIELD = {
	key: EMBEDDING_DOMAINS_KEY,
	header: __( 'Embedding domains' ),
	description: __( 'Additional origins allowed to embed this page' ),
	kind: FieldKinds.CHIPS,
};

export const CSP_GROUPS = [
	{
		key: 'resources',
		fields: [
			source( 'default-src' ),
			source( 'script-src' ),
			source( 'style-src' ),
			source( 'img-src' ),
			source( 'font-src' ),
			source( 'connect-src' ),
			source( 'media-src' ),
			source( 'object-src' ),
			source( 'child-src' ),
			source( 'worker-src' ),
			source( 'manifest-src' ),
		],
	},
	{
		key: 'details',
		title: __( 'Script and style details' ),
		fields: [
			source( 'script-src-elem' ),
			source( 'script-src-attr' ),
			source( 'style-src-elem' ),
			source( 'style-src-attr' ),
		],
	},
	{
		key: 'navigation',
		title: __( 'Documents and navigation' ),
		fields: [
			source( 'base-uri' ),
			source( 'form-action' ),
			FRAME_ANCESTORS_FIELD,
			EMBEDDING_DOMAINS_FIELD,
		],
	},
	{
		key: 'other',
		title: __( 'Other restrictions' ),
		fields: [
			{
				key: 'sandbox',
				header: 'sandbox',
				description: __(
					'Apply sandbox restrictions with the selected exceptions'
				),
				groupLabel: __( 'Sandbox permissions' ),
				kind: FieldKinds.CHOICES,
				options: SANDBOX,
			},
			{
				key: 'upgrade-insecure-requests',
				header: 'upgrade-insecure-requests',
				description: __(
					'Upgrade eligible insecure HTTP resource URLs to HTTPS'
				),
				kind: FieldKinds.SWITCH,
			},
		],
	},
];

export const CSP_FIELDS = CSP_GROUPS.flatMap( ( group ) => group.fields );
