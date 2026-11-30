import { __ } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';

const RESTORE_DEFAULTS = __(
	'Are you sure you want to restore the default Scan settings? This will undo any custom changes you have made to the options on this page'
);

// Restoring turns off a protective control, so the dialog names it while it is on.
const RESTORE_UPLOAD_CHECK_NOTE = __(
	'This also turns off the upload malware check, which refuses uploads that match a malware signature'
);

/**
 * The question the Restore Defaults dialog asks.
 *
 * @param {boolean} turnsOffUploadCheck Whether restoring turns off the upload malware check.
 * @return {string} The dialog's message.
 */
export const restoreDefaultsMessage = ( turnsOffUploadCheck ) =>
	turnsOffUploadCheck
		? joinSentences( RESTORE_DEFAULTS, RESTORE_UPLOAD_CHECK_NOTE )
		: RESTORE_DEFAULTS;
