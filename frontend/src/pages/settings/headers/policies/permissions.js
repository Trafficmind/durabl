import { __ } from 'lib/i18n';
import { FieldKinds } from '../headerKinds';

// The values a Permissions Policy feature row accepts — the keys of the
// server's `PermissionsPolicy::ALLOWLISTS`, pinned by `PermissionsPolicyTest`.
export const PERMISSION_VALUES = [ 'allowed', 'self', 'blocked' ];

const PERMISSION_OPTIONS = [
	{ value: 'allowed', label: __( 'Allowed' ) },
	{ value: 'self', label: __( 'Self (default)' ) },
	{ value: 'blocked', label: __( 'Blocked' ) },
];

// One Permissions Policy feature row; its key is the feature it sends
// (`PermissionsPolicy::FEATURES`, pinned by `PermissionsPolicyTest`). The
// select shows the meaning alone.
const feature = ( key, header, description ) => ( {
	key,
	header,
	description,
	kind: FieldKinds.SELECT,
	options: PERMISSION_OPTIONS,
	labelOnly: true,
} );

export const PERMISSIONS_FIELDS = [
	feature(
		'accelerometer',
		__( 'Accelerometer' ),
		__( 'Use of motion sensors' )
	),
	feature( 'autoplay', __( 'Autoplay' ), __( 'Automatic media playback' ) ),
	feature( 'camera', __( 'Camera' ), __( 'Use of the camera' ) ),
	feature(
		'encrypted-media',
		__( 'Encrypted media' ),
		__( 'Playback of encrypted media (DRM)' )
	),
	feature( 'fullscreen', __( 'Fullscreen' ), __( 'Use of fullscreen mode' ) ),
	feature(
		'geolocation',
		__( 'Geolocation' ),
		__( 'Use of the visitor’s location' )
	),
	feature( 'microphone', __( 'Microphone' ), __( 'Use of the microphone' ) ),
	feature( 'midi', __( 'MIDI' ), __( 'Use of MIDI devices' ) ),
	feature(
		'payment',
		__( 'Payment' ),
		/* translators: Payment Request API is a web API name; keep it verbatim. */
		__( 'Use of the Payment Request API' )
	),
	feature(
		'display-capture',
		__( 'Display capture' ),
		__( 'Use of screen capture' )
	),
	{
		key: 'other',
		header: __( 'Other features' ),
		description:
			/* translators: Permissions-Policy is an HTTP header name; keep it verbatim. */
			__( 'Additional Permissions-Policy directives, comma separated' ),
		kind: FieldKinds.TEXT,
		placeholder: 'usb=(), bluetooth=()',
	},
];
