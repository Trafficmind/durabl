import { ErrorKind } from 'lib/apiError';
import { __ } from 'lib/i18n';

/** Native file navigation: shared nonces stay in POST bodies and bytes stay streamed. */
const ACTION_FIELDS = {
	durabl_view_file: 'issue_id',
	durabl_view_diff: 'issue_id',
	durabl_view_scan_log: 'run_id',
	durabl_backup_download: 'id',
	durabl_replace_preview_csv: null,
	durabl_phpinfo: null,
	durabl_site_report: null,
	durabl_logs_download: 'file',
	durabl_config_file_export: 'kind',
};

/**
 * The one answer to a submission {@link submitFilePost} refused (no nonce, or
 * an ajaxUrl of another origin): only a reload can fix either, so a retry is
 * not suggested. Taxonomy-shaped, so `errorMessage()` shows its sentence.
 *
 * @return {Object} `{ code, message, data: { status, kind } }`
 */
export const refusedFilePost = () => ( {
	code: 'file_request_refused',
	message: __(
		'The file could not be opened. Reload the page and try again.'
	),
	data: { status: 400, kind: ErrorKind.PRECONDITION },
} );

/**
 * Submit a fixed file action synchronously with the user's click, in an isolated tab.
 *
 * @param {string} action One of the plugin's native file actions.
 * @param {Object} args   The action's existing object ID, if required.
 * @return {boolean} Whether the form was submitted.
 */
export const submitFilePost = ( action, args = {} ) => {
	const { ajaxUrl, nonce } = window.durabl ?? {};
	if (
		! Object.keys( ACTION_FIELDS ).includes( action ) ||
		'string' !== typeof ajaxUrl ||
		! ajaxUrl ||
		'string' !== typeof nonce ||
		! nonce
	) {
		return false;
	}
	let url;
	try {
		url = new URL( ajaxUrl, window.location.href );
	} catch {
		return false;
	}
	if (
		url.origin !== window.location.origin ||
		url.search ||
		url.hash ||
		url.username ||
		url.password
	) {
		return false;
	}
	const field = ACTION_FIELDS[ action ];
	const id = args?.[ field ];
	if ( field && 'string' !== typeof id && ! Number.isFinite( id ) ) {
		return false;
	}
	const fields = { action, _wpnonce: nonce };
	if ( field ) {
		fields[ field ] = id;
	}
	const form = document.createElement( 'form' );
	form.method = 'post';
	form.action = url.href;
	form.target = '_blank';
	form.setAttribute( 'rel', 'noopener noreferrer' );
	form.hidden = true;
	Object.entries( fields ).forEach( ( [ name, value ] ) => {
		const input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = name;
		input.value = String( value );
		form.appendChild( input );
	} );
	document.body.appendChild( form );
	try {
		form.submit();
	} finally {
		form.remove();
	}
	return true;
};
