import { __ } from 'lib/i18n';

// Values match the platform /ssl contract (see useSslSettings DEFAULT_SETTINGS
// and updateSslMinimumTlsVersion): TLSv1.0 … TLSv1.3.
export const MIN_TLS_VERSION_OPTIONS = [
	{ value: 'TLSv1.0', label: __( 'TLS 1.0' ) },
	{ value: 'TLSv1.1', label: __( 'TLS 1.1' ) },
	{ value: 'TLSv1.2', label: __( 'TLS 1.2 (default)' ) },
	{ value: 'TLSv1.3', label: __( 'TLS 1.3' ) },
];
