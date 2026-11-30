import { __ } from 'lib/i18n';

/**
 * The reCAPTCHA card's draft, its PUT body and the choices it offers. The
 * secret is write-only: the server answers `secret_key_set`, the draft holds
 * only what the operator typed, and an empty field keeps the stored secret.
 */

// Google's v3 keys; the route checks the same pattern.
export const KEY_PATTERN = /^[A-Za-z0-9_-]{40}$/;

// Highest first, as the select lists them. Values are strings so the select
// compares them exactly; the payload sends the number.
export const THRESHOLD_OPTIONS = [
	{ value: '1.0', label: __( '1.0 - Definitely human' ) },
	{ value: '0.9', label: '0.9' },
	{ value: '0.8', label: '0.8' },
	{ value: '0.7', label: '0.7' },
	{ value: '0.6', label: '0.6' },
	{ value: '0.5', label: __( '0.5 - Balanced' ) },
	{ value: '0.4', label: '0.4' },
	{ value: '0.3', label: '0.3' },
	{ value: '0.2', label: '0.2' },
	{ value: '0.1', label: __( '0.1 - Probably a bot' ) },
];

/**
 * @param {number} threshold the stored threshold
 * @return {string} its option value, one decimal
 */
export const thresholdValue = ( threshold ) =>
	( Math.round( threshold * 10 ) / 10 ).toFixed( 1 );

/**
 * @param {Object} data the settings the server answered
 * @return {Object} the card's draft
 */
export const toRecaptchaDraft = ( data ) => ( {
	enabled: data.enabled,
	siteKey: data.site_key,
	secretKey: '',
	threshold: thresholdValue( data.threshold ),
	testMode: data.test_mode,
} );

/**
 * @param {Object} draft
 * @return {Object} the PUT body; `secret_key` only when a new one was typed
 */
export const recaptchaPayload = ( draft ) => {
	const secret = draft.secretKey.trim();

	return {
		enabled: draft.enabled,
		site_key: draft.siteKey.trim(),
		threshold: Number( draft.threshold ),
		test_mode: draft.testMode,
		...( secret ? { secret_key: secret } : {} ),
	};
};

const badKey = ( raw ) => {
	const key = raw.trim();
	return '' !== key && ! KEY_PATTERN.test( key );
};

/**
 * What stops the draft from being saved. `keysRequired`: switched on without a
 * site key, or without a secret either stored or typed.
 *
 * @param {Object}  draft
 * @param {boolean} secretKeySet whether the server holds a secret
 * @return {{siteKey: boolean, secretKey: boolean, keysRequired: boolean}} the failed checks
 */
export const recaptchaDraftErrors = ( draft, secretKeySet ) => ( {
	siteKey: badKey( draft.siteKey ),
	secretKey: badKey( draft.secretKey ),
	keysRequired:
		draft.enabled &&
		( '' === draft.siteKey.trim() ||
			( ! secretKeySet && '' === draft.secretKey.trim() ) ),
} );

/**
 * The chart's rows, in score order.
 *
 * @param {Array<{score: string, hits: number}>} buckets
 * @return {Array<{name: string, count: number}>} ColumnGraphic data
 */
export const scoreChartData = ( buckets ) =>
	( buckets ?? [] ).map( ( { score, hits } ) => ( {
		name: score,
		count: hits,
	} ) );
