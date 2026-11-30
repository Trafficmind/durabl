// Backend transport for frontend error logs.
//
// Posts to durabl/v1/client-logs (ClientLogsController), which writes the
// report through Logger as an `error`-channel line. Stays fire-and-forget: the
// caller (lib/errorLogger.js) swallows the rejection, so a failed log request
// can never trigger another error report.

import { http } from './http';

/**
 * Send a captured frontend error to the backend for persistence.
 * @param {Object} payload normalized error payload (see lib/errorLogger.js)
 * @return {Promise} resolves when the report has been accepted (204)
 */
export const sendClientErrorLog = ( payload ) =>
	http.post( '/client-logs', payload );
