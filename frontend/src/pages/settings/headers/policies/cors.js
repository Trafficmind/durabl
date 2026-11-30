import { __ } from 'lib/i18n';
import { FieldKinds } from '../headerKinds';

// The methods as the design labels them; the header carries the value.
const METHODS = [
	[ 'GET', 'Get' ],
	[ 'POST', 'Post' ],
	[ 'PUT', 'Put' ],
	[ 'DELETE', 'Delete' ],
	[ 'PATCH', 'Patch' ],
	[ 'OPTIONS', 'Options' ],
	[ 'HEAD', 'Head' ],
	[ 'TRACE', 'Trace' ],
	[ 'CONNECT', 'Connect' ],
].map( ( [ value, label ] ) => ( { value, label } ) );

// A row is named by its header, written as it is sent, and explained under it
// (Settings design, Figma 11205:87037): `header` and `description`, no label
// of its own.
export const CORS_FIELDS = [
	{
		key: 'allow_origin',
		header: 'Access-Control-Allow-Origin',
		description: __(
			'Specify which origins may access cross-origin responses'
		),
		kind: FieldKinds.TEXT,
		placeholder: 'https://example.com',
	},
	{
		key: 'expose_headers',
		header: 'Access-Control-Expose-Headers',
		description:
			/* translators: X-WP-Total and X-WP-TotalPages are HTTP header names; keep them verbatim. */
			__(
				'Choose response headers available to cross-origin JavaScript, such as X-WP-Total'
			),
		kind: FieldKinds.TEXT,
		placeholder: 'Content-Length, X-Request-ID',
	},
	{
		key: 'allow_methods',
		header: 'Access-Control-Allow-Methods',
		description: __( 'Choose methods allowed in CORS preflight responses' ),
		kind: FieldKinds.CHOICES,
		options: METHODS,
	},
	{
		key: 'allow_headers',
		header: 'Access-Control-Allow-Headers',
		description:
			/* translators: X-WP-Nonce, Content-Type and Authorization are HTTP header names; keep them verbatim. */
			__(
				'Specify permitted request headers, such as X-WP-Nonce and Authorization'
			),
		kind: FieldKinds.TEXT,
		placeholder: 'Content-Type, Authorization',
	},
	{
		key: 'allow_credentials',
		header: 'Access-Control-Allow-Credentials',
		description: __(
			'Allow credentialed CORS access to REST API responses only'
		),
		kind: FieldKinds.SWITCH,
	},
	{
		key: 'max_age',
		header: 'Access-Control-Max-Age',
		description: __(
			'Duration for caching CORS preflight responses, in seconds'
		),
		kind: FieldKinds.SECONDS,
	},
];
