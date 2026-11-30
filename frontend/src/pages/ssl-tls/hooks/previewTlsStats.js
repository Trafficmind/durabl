import { __ } from 'lib/i18n';

export const buildPreviewTlsStats = () => [
	{ name: __( 'Off (not secure)' ), value: 3.9, total_requests: 1040 },
	{ name: 'TLS 1.2', value: 0.1, total_requests: 21 },
	{ name: 'TLS 1.3', value: 96, total_requests: 25370 },
];
