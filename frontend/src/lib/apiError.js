import { __ } from 'lib/i18n';

/**
 * The backend's error taxonomy, read from one place.
 *
 * Every error answer the plugin builds carries `data.kind` beside `data.status`
 * (`Api\ApiError`, see `src/Api/CLAUDE.md` → Error taxonomy). `kind` is the
 * category — what sort of answer this is — while `code` names which thing
 * failed. Branch on `kind`, never on the ~170 codes and never on message text.
 */
export const ErrorKind = {
	VALIDATION: 'validation',
	PERMISSION: 'permission',
	ENTITLEMENT: 'entitlement',
	PRECONDITION: 'precondition',
	NOT_FOUND: 'not_found',
	TOO_LARGE: 'too_large',
	RATE_LIMITED: 'rate_limited',
	REJECTED: 'rejected',
	UPSTREAM: 'upstream',
	INTERNAL: 'internal',
};

// What a status means when no `kind` travelled with it: WordPress' own errors
// (`rest_invalid_param`, `rest_no_route`), a site's REST policy refusing the
// call, and the handful of plugin answers that deliberately have no factory
// (see `Api/CLAUDE.md`). A refinement of the status, never a replacement — so
// the fallback has to agree with the table there.
const STATUS_KINDS = {
	400: ErrorKind.VALIDATION,
	401: ErrorKind.PERMISSION,
	402: ErrorKind.ENTITLEMENT,
	403: ErrorKind.PERMISSION,
	404: ErrorKind.NOT_FOUND,
	409: ErrorKind.PRECONDITION,
	413: ErrorKind.TOO_LARGE,
	422: ErrorKind.VALIDATION,
	429: ErrorKind.RATE_LIMITED,
	500: ErrorKind.INTERNAL,
	502: ErrorKind.UPSTREAM,
	503: ErrorKind.UPSTREAM,
};

const KINDS = Object.values( ErrorKind );

/**
 * The category of one error, or null when it has none — a thrown `Error`, a
 * string, a rejected promise from anywhere that is not our REST transport.
 *
 * @param {any} error the error a query or mutation failed with
 * @return {?string} one of `ErrorKind`, or null
 */
export const errorKind = ( error ) => {
	const kind = error?.data?.kind;
	if ( KINDS.includes( kind ) ) {
		return kind;
	}

	return STATUS_KINDS[ Number( error?.data?.status ) ] ?? null;
};

export const isEntitlementError = ( error ) =>
	ErrorKind.ENTITLEMENT === errorKind( error );

export const isPermissionError = ( error ) =>
	ErrorKind.PERMISSION === errorKind( error );

export const isUpstreamError = ( error ) =>
	ErrorKind.UPSTREAM === errorKind( error );

/**
 * One sentence for a failure nothing else can describe. Deliberately says
 * nothing about the cause: it is shown exactly when the error did not come
 * through the plugin's taxonomy, which is when its own text is the least
 * trustworthy thing about it.
 */
export const genericErrorMessage = () =>
	__( 'The request could not be completed. Try again' );

/**
 * The message a screen may show for one error.
 *
 * **A message is shown only when the error came through the taxonomy.** Those
 * are vetted server-side: `internal` and `upstream` answer with fixed
 * sentences, and the one text passed through is the panel's own refusal, which
 * it crafted for this operator. Anything without a `kind` was not vetted by
 * anyone — a PHP fatal serialized as a 500, an HTML error page from a proxy
 * that `http.js` could not parse, a `TypeError` from a bug in a `select()` — so
 * it answers `genericErrorMessage()` and the real text goes to the console
 * (`lib/errorLogger`), not onto the screen. Returning the raw text is how
 * `cURL error 7: Failed to connect to host.docker.internal port 8890` reached
 * an operator's SSL page.
 *
 * @param {any}     error      the error a query or mutation failed with
 * @param {?string} [fallback] shown instead of the generic sentence
 * @return {?string} the message, or null when there is no error
 */
export const errorMessage = ( error, fallback = null ) => {
	if ( ! error ) {
		return null;
	}

	// A string is the caller's own words — it never came off the wire.
	if ( 'string' === typeof error ) {
		return error || fallback || genericErrorMessage();
	}

	if ( null !== errorKind( error ) && error.message ) {
		return error.message;
	}

	return fallback ?? genericErrorMessage();
};

/**
 * The reasons behind a refused request parameter, when WordPress wrapped them.
 *
 * A `validate_callback` refusal never reaches the client as itself: core's
 * `WP_REST_Request::has_valid_params()` replaces it with its own
 * `rest_invalid_param` error, whose message only names the fields ("Invalid
 * parameter(s): ignore_ips") and whose `data.params` carries the sentences the
 * validators actually wrote ("Invalid IP in ignore_ips: 999.1.1.1"). Those are
 * authored — by this plugin's validators or by core's schema checks — never a
 * technical dump, so they are what a toast should say.
 *
 * Only that code, and only an object: `rest_missing_callback_param` sends
 * `params` as a list of names, which says which field and never why.
 *
 * @param {any} error the error a mutation failed with
 * @return {?string} the reasons joined into one line, or null
 */
export const validationReasons = ( error ) => {
	if ( 'rest_invalid_param' !== error?.code ) {
		return null;
	}

	const params = error?.data?.params;
	if ( ! params || 'object' !== typeof params || Array.isArray( params ) ) {
		return null;
	}

	const reasons = Object.values( params )
		.filter( ( reason ) => 'string' === typeof reason && reason.trim() )
		.map( ( reason ) => reason.trim() );

	return reasons.length ? [ ...new Set( reasons ) ].join( ' ' ) : null;
};

/**
 * The message a toast may put *beside* its own title, or `undefined`.
 *
 * Same rule as `errorMessage()`, minus its fallback: a title already says the
 * action failed, so an unvetted error adds nothing — a stack trace or a cURL
 * string is worse than silence, and "Something went wrong" under "Something
 * went wrong" is noise. The detail stays with `lib/errorLogger`.
 *
 * @param {any} error the error a mutation failed with
 * @return {string|undefined} the vetted message, or nothing to add
 */
export const vettedErrorMessage = ( error ) =>
	null !== errorKind( error ) ? errorMessage( error ) : undefined;
