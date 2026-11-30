import { __, sprintf, formatRelativeTime } from 'lib/i18n';

/**
 * The line beside "Test again": when the last detection ran and how it ended.
 * Each sentence is translated whole, the relative time only fills its slot.
 *
 * @param {?string} checkedAt `last_check_at` of the settings read (UTC ISO 8601), null before the first check
 * @param {?string} result    `last_check_result`: `found`, `not_found` or `unavailable`
 * @param {Date}    [now]     the instant to measure from
 * @return {string} "Checked 2 minutes ago", "Check failed 2 minutes ago", or '' before the first check
 */
export const checkText = ( checkedAt, result, now = new Date() ) => {
	const when = checkedAt ? formatRelativeTime( checkedAt, now ) : '';
	if ( ! when || ! result ) {
		return '';
	}

	return 'unavailable' === result
		? sprintf(
				/* translators: %s: how long ago, e.g. "2 minutes ago". */
				__( 'Check failed %s' ),
				when
		  )
		: sprintf(
				/* translators: %s: how long ago, e.g. "2 minutes ago". */
				__( 'Checked %s' ),
				when
		  );
};
