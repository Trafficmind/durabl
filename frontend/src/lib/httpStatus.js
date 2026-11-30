import { __ } from 'lib/i18n';

/*
 * The one list of HTTP status codes the plugin names, and the one way a status
 * code becomes a label: `<code> <phrase>`, never a bare number. Every surface
 * that shows an edge or origin status code (the Analytics charts and breakdowns,
 * the Caching overview, the shared chart labels in `lib/mappings`) reads
 * `getReasonPhrase()`.
 *
 * The list is the IANA registry (RFC 9110 and others) plus the non-standard
 * codes the edge and origins answer with (nginx, Cloudflare-style 52x). A code
 * not listed is named by its class (`445 Client Error`). The phrase and the
 * class name are translated (`__()`); the code stays outside the translated
 * string, so it reads the same in every locale.
 */
const STATUS_PHRASES = {
	100: __( 'Continue' ),
	101: __( 'Switching Protocols' ),
	102: __( 'Processing' ),
	103: __( 'Early Hints' ),
	200: __( 'OK' ),
	201: __( 'Created' ),
	202: __( 'Accepted' ),
	203: __( 'Non-Authoritative Information' ),
	204: __( 'No Content' ),
	205: __( 'Reset Content' ),
	206: __( 'Partial Content' ),
	207: __( 'Multi-Status' ),
	208: __( 'Already Reported' ),
	226: __( 'IM Used' ),
	300: __( 'Multiple Choices' ),
	301: __( 'Moved Permanently' ),
	302: __( 'Found' ),
	303: __( 'See Other' ),
	304: __( 'Not Modified' ),
	305: __( 'Use Proxy' ),
	307: __( 'Temporary Redirect' ),
	308: __( 'Permanent Redirect' ),
	400: __( 'Bad Request' ),
	401: __( 'Unauthorized' ),
	402: __( 'Payment Required' ),
	403: __( 'Forbidden' ),
	404: __( 'Not Found' ),
	405: __( 'Method Not Allowed' ),
	406: __( 'Not Acceptable' ),
	407: __( 'Proxy Authentication Required' ),
	408: __( 'Request Timeout' ),
	409: __( 'Conflict' ),
	410: __( 'Gone' ),
	411: __( 'Length Required' ),
	412: __( 'Precondition Failed' ),
	413: __( 'Content Too Large' ),
	414: __( 'URI Too Long' ),
	415: __( 'Unsupported Media Type' ),
	416: __( 'Range Not Satisfiable' ),
	417: __( 'Expectation Failed' ),
	421: __( 'Misdirected Request' ),
	422: __( 'Unprocessable Content' ),
	423: __( 'Locked' ),
	424: __( 'Failed Dependency' ),
	425: __( 'Too Early' ),
	426: __( 'Upgrade Required' ),
	428: __( 'Precondition Required' ),
	429: __( 'Too Many Requests' ),
	431: __( 'Request Header Fields Too Large' ),
	451: __( 'Unavailable For Legal Reasons' ),
	500: __( 'Internal Server Error' ),
	501: __( 'Not Implemented' ),
	502: __( 'Bad Gateway' ),
	503: __( 'Service Unavailable' ),
	504: __( 'Gateway Timeout' ),
	505: __( 'HTTP Version Not Supported' ),
	506: __( 'Variant Also Negotiates' ),
	507: __( 'Insufficient Storage' ),
	508: __( 'Loop Detected' ),
	510: __( 'Not Extended' ),
	511: __( 'Network Authentication Required' ),
	// Non-standard codes seen at the edge or from origins.
	440: __( 'Login Time-out' ),
	444: __( 'No Response' ),
	449: __( 'Retry With' ),
	494: __( 'Request Header Too Large' ),
	495: __( 'SSL Certificate Error' ),
	496: __( 'SSL Certificate Required' ),
	497: __( 'HTTP Request Sent to HTTPS Port' ),
	499: __( 'Client Closed Request' ),
	520: __( 'Web Server Returned an Unknown Error' ),
	521: __( 'Web Server Is Down' ),
	522: __( 'Connection Timed Out' ),
	523: __( 'Origin Is Unreachable' ),
	524: __( 'A Timeout Occurred' ),
	525: __( 'SSL Handshake Failed' ),
	526: __( 'Invalid SSL Certificate' ),
	530: __( 'Origin DNS Error' ),
};

// The class of a code no phrase names, by its first digit.
const STATUS_CLASSES = {
	1: __( 'Informational' ),
	2: __( 'Success' ),
	3: __( 'Redirection' ),
	4: __( 'Client Error' ),
	5: __( 'Server Error' ),
};

/**
 * The label of an HTTP status code: `404 Not Found`, or `445 Client Error` for
 * a code the list does not name. A value that is not a three-digit status code
 * (a report's "Unknown" bucket) is returned as it is, and an empty one reads
 * "Unknown".
 *
 * @param {string|number} code the status code, as a number or a string
 * @return {string} the label
 */
export const getReasonPhrase = ( code ) => {
	const text = String( code ?? '' ).trim();
	if ( ! text ) {
		return __( 'Unknown' );
	}
	const match = /^([1-5])\d\d$/.exec( text );
	if ( ! match ) {
		return text;
	}
	return `${ text } ${
		STATUS_PHRASES[ text ] ?? STATUS_CLASSES[ match[ 1 ] ]
	}`;
};

// `{ 404: '404 Not Found', … }`, for a map keyed by the code.
export const STATUS_CODE_LABELS = Object.fromEntries(
	Object.keys( STATUS_PHRASES ).map( ( code ) => [
		code,
		getReasonPhrase( code ),
	] )
);
