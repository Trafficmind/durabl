import { verifiedRecipients } from 'lib/notificationDelivery';

/**
 * Where scan reports go after a disconnect, as the Disconnect dialog says it,
 * kept pure so the decision is testable without rendering. The account owner's
 * copy stops with the connection (spec D1: only a connected account has an
 * owner); the verified recipients keep theirs through WordPress, and so does the
 * site's own address (the administrator email a fresh install saved), which
 * receives email in every state. Any other address that waits for verification
 * receives nothing. The report is the `scan.new_issues` event, and the
 * dispatcher sends nothing while it or its group is off (`eventEnabled()`), so
 * the dialog then names no destination.
 *
 * @param {Object}   delivery
 * @param {boolean}  delivery.enabled       Whether scan reports are on; undefined while unread.
 * @param {string[]} delivery.recipients    The saved recipients; undefined while unread.
 * @param {string[]} delivery.unverified    The saved addresses that wait for verification.
 * @param {string}   delivery.siteRecipient The site's own address, `''` when there is none.
 * @return {'recipients'|'noRecipients'|null} The dialog's note, or none.
 */
export const reportsAfterDisconnect = ( {
	enabled,
	recipients,
	unverified,
	siteRecipient,
} ) => {
	if ( true !== enabled || ! Array.isArray( recipients ) ) {
		return null;
	}
	return verifiedRecipients( recipients, unverified ).length > 0 ||
		Boolean( siteRecipient )
		? 'recipients'
		: 'noRecipients';
};
