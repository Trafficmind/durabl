import { __, sprintf } from 'lib/i18n';
import { browserLabel, operatingSystemLabel } from 'lib/mappings';

/**
 * One half of a sign-in's `device` (the request log's buckets from
 * `UserAgentParser`), named by its vocabulary's resolver; `null` where the
 * half is not known: empty, missing or `unknown` in any case.
 *
 * @param {*}                   value   the bucket
 * @param {function(*): string} resolve the vocabulary's resolver
 * @return {?string} the label
 */
const halfLabel = ( value, resolve ) => {
	const key = String( value ?? '' ).trim();
	return key && 'unknown' !== key.toLowerCase() ? resolve( key ) : null;
};

/**
 * "Chrome on macOS" for a sign-in's `device`. The model: each half is named
 * as every surface names the bucket (`lib/mappings` → `browserLabel()`,
 * `operatingSystemLabel()`; a bucket no map names yet in its readable form);
 * only an empty or `unknown` half is unknown. Both known: "<browser> on
 * <system>"; one known: that half alone; neither: "Unknown"; a row recorded
 * before the User-Agent was kept (no `device`): the dash.
 *
 * @param {?{browser: string, os: string}} device
 * @return {string} the Device cell's text
 */
export const deviceLabel = ( device ) => {
	if ( ! device ) {
		return '—';
	}
	const browser = halfLabel( device.browser, browserLabel );
	const os = halfLabel( device.os, operatingSystemLabel );
	if ( browser && os ) {
		return sprintf(
			/* translators: 1: a browser, e.g. Chrome, 2: an operating system, e.g. macOS */
			__( '%1$s on %2$s' ),
			browser,
			os
		);
	}

	return browser || os || __( 'Unknown' );
};
