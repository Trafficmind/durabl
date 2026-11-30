/**
 * Frontend error logger.
 *
 * Captures page-breaking errors (currently only React render crashes, via
 * components/ErrorBoundary), normalizes them, and hands them to the backend
 * transport `sendClientErrorLog` (api/clientLogs.js) for persistence.
 *
 * The send stays fire-and-forget and its rejection is swallowed here, so a
 * failed log request can never trigger another error report (no feedback loop).
 */

import { sendClientErrorLog } from '@api';

// Hard cap so a stuck/looping broken page can't flood the backend.
const MAX_REPORTS_PER_SESSION = 25;
let reportCount = 0;

const normalizeError = ( error ) => {
	if ( error instanceof Error ) {
		return { message: error.message, stack: error.stack ?? null };
	}
	if ( error && typeof error === 'object' ) {
		return {
			message: error.message ?? JSON.stringify( error ),
			stack: error.stack ?? null,
		};
	}
	return { message: String( error ), stack: null };
};

/**
 * Report a captured error. Never throws.
 * @param {*}      error   the caught error (Error | object | string)
 * @param {Object} context extra context ({ source, page, componentStack })
 */
export const reportError = ( error, context = {} ) => {
	if ( reportCount >= MAX_REPORTS_PER_SESSION ) {
		return;
	}
	reportCount++;

	try {
		const { message, stack } = normalizeError( error );
		// Fire-and-forget: swallow any rejection so a failed log request can
		// never surface as another error to report.
		sendClientErrorLog( {
			source: context.source ?? 'unknown',
			message,
			stack,
			componentStack: context.componentStack ?? null,
			page: context.page ?? null,
			// Without a payment's client secret, should the page fail before
			// the checkout return drops it from the address.
			url: window.location.href.replace(
				/([?&][a-z_]*client_secret=)[^&#]*/g,
				'$1redacted'
			),
			// No userAgent: the consent disclosure promises no browser
			// fingerprints are sent, and the backend never persists it.
			timestamp: new Date().toISOString(),
		} ).catch( () => {} );
	} catch {
		// The logger must never become a source of errors itself.
	}
};
