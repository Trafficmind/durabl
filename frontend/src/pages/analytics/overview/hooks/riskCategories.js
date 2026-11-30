import { __ } from 'lib/i18n';
import { token } from 'lib/colors';

// The five WAF risk buckets, in band order, with the colours both Overview charts
// draw them in: the Attack Timeline (requests) and Bandwidth (bytes). `key` is the
// field the backend answers each bucket under in both reports. The colours rise
// with the risk, from blue and green for clean traffic through amber and orange
// to red for a confirmed attack.
export const RISK_CATEGORIES = [
	{ key: 'clean', label: __( 'Clean' ), color: token( 'chart-1' ) },
	{
		key: 'likely_clean',
		label: __( 'Likely clean' ),
		color: token( 'chart-2' ),
	},
	{ key: 'suspicious', label: __( 'Suspicious' ), color: token( 'chart-4' ) },
	{
		key: 'likely_attack',
		label: __( 'Likely attack' ),
		color: token( 'chart-7' ),
	},
	{
		key: 'confirmed_attack',
		label: __( 'Confirmed attack' ),
		color: token( 'chart-3' ),
	},
];
