import { __, _n, sprintf } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';

/** Where a support request goes when the route's error names no address (a network failure). */
export const SUPPORT_EMAIL = 'helpdesk@durabl.net';

export const MESSAGE_MAX = 10000;
const REPLY_TO_MAX = 254;

// Each sentence translated on its own (frontend CLAUDE.md → i18n).
const FIELD_ERROR = {
	messageEmpty: __( 'Describe the problem.' ),
	messageLong: __( 'The description is too long.' ),
	replyToEmpty: __( 'Enter an email address.' ),
	replyToInvalid: __( 'Enter one valid email address.' ),
};
const RATE_LIMITED = __( 'Too many support requests were sent from this site' );
const RETRY_LATER = __( 'Try again later' );

/* translators: %s: placeholder for the support email link. */
const FALLBACK_WITH_REPORT = __(
	'The request could not be sent. Email %s and attach the PDF report.'
);
/* translators: %s: placeholder for the support email link. */
const FALLBACK_WITHOUT_REPORT = __(
	'The report could not be generated. Email %s and describe the problem.'
);
// Both are translated unconditionally; `supportFailure()` picks one and puts
// `<mail />` where the support address goes.

// The route's two field refusals, by code.
const FIELD_CODES = {
	support_request_invalid_message: 'message',
	support_request_invalid_reply_to: 'reply_to',
};

/**
 * The signed-in administrator's address, which prefills "Reply to".
 * The page sends it on network screens only.
 *
 * @return {string} the address, or an empty string
 */
export const currentUserEmail = () => {
	const email = window.durabl?.currentUserEmail;
	return 'string' === typeof email ? email : '';
};

/**
 * The length of a text in characters (code points), as the route counts it;
 * `String.length` counts UTF-16 units and would count an emoji twice.
 *
 * @param {string} value the field's text
 * @return {number} the number of characters once trimmed
 */
export const characterCount = ( value ) => Array.from( value.trim() ).length;

/**
 * The description's refusal, as the route checks it: 1 to 10,000 characters
 * once trimmed.
 *
 * @param {string} value the field's text
 * @return {?string} the sentence for the field, or null when valid
 */
export const messageError = ( value ) => {
	const length = characterCount( value );
	if ( ! length ) {
		return FIELD_ERROR.messageEmpty;
	}
	return length > MESSAGE_MAX ? FIELD_ERROR.messageLong : null;
};

/**
 * The reply address's refusal, as the route checks it: trimmed, one address of
 * printable ASCII with no space, list or quoting characters and no encoded word,
 * exactly one `@`, a local part that does not start or end with a dot or
 * contain two dots in a row, a domain with a dot, at most 254 characters.
 *
 * @param {string} value the field's text
 * @return {?string} the sentence for the field, or null when valid
 */
export const replyToError = ( value ) => {
	const address = value.trim();
	if ( ! address ) {
		return FIELD_ERROR.replyToEmpty;
	}
	const parts = address.split( '@' );
	const valid =
		address.length <= REPLY_TO_MAX &&
		/^[\x21-\x7E]+$/.test( address ) &&
		! /[,;<>"()[\]\\]/.test( address ) &&
		! address.includes( '=?' ) &&
		2 === parts.length &&
		'' !== parts[ 0 ] &&
		! parts[ 0 ].startsWith( '.' ) &&
		! parts[ 0 ].endsWith( '.' ) &&
		! parts[ 0 ].includes( '..' ) &&
		/^[^.]+(\.[^.]+)+$/.test( parts[ 1 ] );
	return valid ? null : FIELD_ERROR.replyToInvalid;
};

/**
 * The rate-limit sentence: how long to wait, in whole minutes rounded up.
 *
 * @param {?number} seconds the route's `retry_after`, or null when unknown
 * @return {string} the sentence
 */
export const retryText = ( seconds ) => {
	const wait = Number( seconds );
	if ( null === seconds || undefined === seconds || ! ( wait > 0 ) ) {
		return joinSentences( RATE_LIMITED, RETRY_LATER );
	}
	const minutes = Math.max( 1, Math.ceil( wait / 60 ) );
	return joinSentences(
		RATE_LIMITED,
		sprintf(
			/* translators: %d: number of minutes to wait. */
			_n( 'Try again in %d minute', 'Try again in %d minutes', minutes ),
			minutes
		)
	);
};

/**
 * What the dialog shows for one failed request.
 *
 * @param {any} error the error the mutation failed with
 * @return {{email: string, text: string, retry: ?string, field: ?string, download: boolean}}
 *         the address to email instead, the fallback sentence with `<mail />` where the
 *         address goes, the rate-limit sentence (429 only), the field a validation code names
 *         and whether the PDF can still be downloaded (false when the server could not build
 *         the report at all, `site_report_unavailable`)
 */
export const supportFailure = ( error ) => {
	const email = error?.data?.fallback?.email;
	const download = 'site_report_unavailable' !== error?.code;
	return {
		email: 'string' === typeof email && email ? email : SUPPORT_EMAIL,
		text: ( download
			? FALLBACK_WITH_REPORT
			: FALLBACK_WITHOUT_REPORT
		).replace( '%s', '<mail />' ),
		retry:
			429 === Number( error?.data?.status )
				? retryText( error?.data?.retry_after ?? null )
				: null,
		field: FIELD_CODES[ error?.code ] ?? null,
		download,
	};
};
