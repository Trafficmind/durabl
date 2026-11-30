/**
 * Where scan reports go after a disconnect, as the Disconnect dialog says it,
 * kept pure so the decision is testable without rendering. The account owner's
 * copy stops with the connection (spec D1: only a connected account has an
 * owner); the recipients keep theirs through WordPress. The report is the
 * `scan.new_issues` event, and the dispatcher sends nothing while it or its
 * group is off (`eventEnabled()`), so the dialog then names no destination.
 *
 * @param {Object}   delivery
 * @param {boolean}  delivery.enabled    Whether scan reports are on; undefined while unread.
 * @param {string[]} delivery.recipients The recipients; undefined while unread.
 * @return {'recipients'|'noRecipients'|null} The dialog's note, or none.
 */
export const reportsAfterDisconnect = ( { enabled, recipients } ) => {
	if ( true !== enabled || ! Array.isArray( recipients ) ) {
		return null;
	}

	return recipients.length > 0 ? 'recipients' : 'noRecipients';
};
