import dayjs from 'dayjs';
import utc from 'dayjs/plugin/utc';
import { http } from './http';

// Extend locally: this module calls dayjs().utc() and must not rely on another
// module (lib/utils) having registered the plugin first. dayjs.extend is idempotent.
dayjs.extend( utc );

const R = '/request-logs';

/**
 * The `since`/`until` chips render as `<input type="datetime-local">`, so their
 * value is local wall time, while `request_logs.created_at` is written in UTC
 * (`current_time( 'mysql', true )`) and compared as a plain string in
 * `RequestLogsRepository::build_where()`. Sent verbatim, every window was off by
 * the browser's offset — rows silently dropped east of UTC, extra hours pulled
 * in west of it — while the Time column already renders the instant in the
 * browser's zone, so the operator's input and what they see disagreed. Same
 * conversion the neighbouring `api/security-events.js` does.
 *
 * @param {string} value Local date-time string from the filter chip.
 * @return {string} `YYYY-MM-DD HH:mm:ss` in UTC, or the value unchanged if unparseable.
 */
const toUtcDateTime = ( value ) => {
	const parsed = dayjs( value );
	return parsed.isValid()
		? parsed.utc().format( 'YYYY-MM-DD HH:mm:ss' )
		: value;
};

export const getRequestLogs = ( params = {} ) => {
	const query = { ...params };
	if ( query.since ) {
		query.since = toUtcDateTime( query.since );
	}
	if ( query.until ) {
		query.until = toUtcDateTime( query.until );
	}
	return http.get( R, query );
};
