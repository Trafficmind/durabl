import { __ } from 'lib/i18n';

/**
 * The synchronous upload check (`durabl_upload_validation`) as a row of
 * Advanced Scan Options. Not a consent — it sends nothing anywhere — but a
 * signature gate whose reach is decided by the settings beside it on this page
 * (scanned paths, exclusions, file content scanning, the non-code switch), so it
 * is configured here. It has its own route and is saved with the form's Save.
 */

export const UPLOAD_CHECK_LABEL = __(
	'Block files that match known malware signatures'
);

// Why an enabled upload check is not doing what its row says. Coverage outranks
// the catalogue: with nothing in scope, a missing catalogue refuses nothing. The
// non-code note comes last: the check works, but not for the formats most uploads
// are — the default, so it is stated rather than left for the operator to infer.
const NOT_COVERING = __(
	'Uploads are not checked: the uploads folder is outside the scanned paths or excluded from the scan, or file content scanning is turned off'
);
const NO_CATALOGUE = __(
	'Malware signatures have not been downloaded yet, so every upload the check covers is refused. Run a full scan to download them.'
);
// Ticked but not saved yet: nothing is refused, and turning the check on is
// itself what downloads the signatures (`UploadValidationService::update()`).
const NO_CATALOGUE_UNSAVED = __(
	'Malware signatures have not been downloaded yet. Saving downloads them; if the download fails, every upload the check covers is refused until it succeeds.'
);
const NO_NON_CODE = __(
	'Images, media and archives are not checked while “Inspect images, binaries and other files for executable code” is off. Documents such as PDF files are never checked.'
);

/**
 * The warning under the row, or null.
 *
 * Follows the checkbox as drawn rather than the stored switch, so ticking it
 * says at once what it will not cover. The coverage fields describe the saved
 * scan settings, which is what an upload is judged against.
 *
 * @param {boolean} enabled Whether the row is ticked.
 * @param {Object}  status  `GET /scanner/upload-validation`; undefined while unread.
 * @return {string|null} The warning text.
 */
export const uploadCheckWarning = ( enabled, status ) => {
	if ( ! enabled || ! status ) {
		return null;
	}
	if ( false === status.covers_uploads ) {
		return NOT_COVERING;
	}
	if ( false === status.catalogue_ready ) {
		return status.enabled ? NO_CATALOGUE : NO_CATALOGUE_UNSAVED;
	}
	if ( false === status.covers_non_code ) {
		return NO_NON_CODE;
	}
	return null;
};

// The anchor the setup drawer's "Block malware uploads" links to: this row, on
// Vulnerability Scanner → Settings.
export const UPLOAD_CHECK_ANCHOR = 'upload-check';
