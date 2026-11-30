import { errorMessage } from 'lib/apiError';

/**
 * The sentence a refusal shows beside its field: the page's own words for the
 * one code that field is about (an invalid email, code or key), else what
 * `lib/apiError` says about the error — the server's vetted message or the one
 * generic sentence — so an outage or a rate limit never reads as a typo.
 *
 * @param {any}    error   the mutation's error, or null
 * @param {string} code    the error code this field explains
 * @param {string} message what to say for that code
 * @return {?string} the sentence, or null without an error
 */
export const fieldError = ( error, code, message ) => {
	if ( ! error ) {
		return null;
	}
	return code === error.code ? message : errorMessage( error );
};
