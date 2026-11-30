import { __, sprintf } from 'lib/i18n';

// The request header each `$_SERVER` key names, as the design writes it.
const HEADER_NAMES = {
	REMOTE_ADDR: 'REMOTE_ADDR',
	HTTP_X_FORWARDED_FOR: 'X-Forwarded-For',
	HTTP_X_REAL_IP: 'X-Real-IP',
	HTTP_CF_CONNECTING_IP: 'CF-Connecting-IP',
	HTTP_TM_CLIENT_IP: 'TM-Client-IP',
};

const NOT_DETECTED = __( 'Not detected yet' );

/**
 * The Detected IP line: the address resolved for this request, and the source it
 * was read from when one is known. The source is the server's `detected_source`,
 * never the detection's recommendation, which resolution may not have followed.
 *
 * @param {?string} ip     `detected_ip` of the settings read
 * @param {?string} source `detected_source`: a `$_SERVER` key, or '' when none carries the address
 * @return {string} "203.0.113.5 via X-Forwarded-For", the bare address, or "Not detected yet"
 */
export const detectedText = ( ip, source ) => {
	if ( ! ip ) {
		return NOT_DETECTED;
	}
	if ( ! source ) {
		return ip;
	}

	return sprintf(
		/* translators: 1: an IP address, 2: the request header it came from. */
		__( '%1$s via %2$s' ),
		ip,
		HEADER_NAMES[ source ] || source
	);
};

/**
 * Whether the address was read from the header detection found — the one state
 * "Working correctly" may claim. A found header resolution did not follow (a
 * manual source, an undeclared proxy, a request that bypassed it) is not.
 *
 * @param {?string} recommendation the detected header, '' or `UNKNOWN` when none
 * @param {?string} source         `detected_source`
 * @return {boolean} true when both name the same header
 */
export const isConfirmed = ( recommendation, source ) =>
	Boolean( recommendation ) &&
	'UNKNOWN' !== recommendation &&
	recommendation === source;
