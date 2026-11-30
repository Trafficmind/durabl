import { __, sprintf, getLocale, toUtcDate } from 'lib/i18n';

// A day, in the UI language ("Oct 12, 2026"); with no time there is no day
// period for a shared stamp helper to lower.
const DAY = { month: 'short', day: 'numeric', year: 'numeric' };

/**
 * The line under "Maintenance page": when its message last changed.
 *
 * @param {?string} updatedAt `message_updated_at` of `GET /tools/lockout`, or null before the first change
 * @return {string} "Last edited Oct 12, 2026", or '' while there is nothing to say
 */
export const editedText = ( updatedAt ) =>
	updatedAt
		? sprintf(
				/* translators: %s: a date, e.g. "Oct 12, 2026". */
				__( 'Last edited %s' ),
				new Intl.DateTimeFormat( getLocale(), DAY ).format(
					toUtcDate( updatedAt )
				)
		  )
		: '';
