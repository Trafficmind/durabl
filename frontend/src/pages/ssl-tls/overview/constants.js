import { __ } from 'lib/i18n';

export const SSL_TLS_ENCRYPTION_MODES = {
	FLEXIBLE: 'flexible',
	FULL: 'full',
	FULL_STRICT: 'full_strict',
};

export const ENCRYPTION_MODE_OPTIONS = [
	{ value: '', label: __( 'Off (Not Secure)' ) },
	{ value: SSL_TLS_ENCRYPTION_MODES.FLEXIBLE, label: __( 'Flexible SSL' ) },
	{ value: SSL_TLS_ENCRYPTION_MODES.FULL, label: __( 'Full SSL' ) },
	{
		value: SSL_TLS_ENCRYPTION_MODES.FULL_STRICT,
		label: __( 'Full (Strict) SSL' ),
	},
];
