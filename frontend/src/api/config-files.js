import { ajaxActionUrl } from 'lib/ajaxUrl';
import { ErrorKind } from 'lib/apiError';
import { __ } from 'lib/i18n';
import { refreshNonce } from 'lib/nonce';

/*
 * The upload actions of the Tools -> Import/Export configuration file cards
 * (`Admin\ConfigFileRestoreHandler`): a multipart POST to its own
 * admin-ajax.php action, not the `durabl_api` transport, because a file cannot
 * travel as JSON. The body holds `nonce`, `kind`, the file and, for the
 * restore, the `token` the check answered; the URL holds the action only.
 *
 * The file goes under the neutral name `candidate`: the browser's own name
 * (`wp-config.php`, `htaccess`) would trip the firewall's upload rule and be
 * written to the request log.
 */
const CHECK_ACTION = 'durabl_config_file_check';
const RESTORE_ACTION = 'durabl_config_file_restore';
const NEUTRAL_NAME = 'candidate';

const post = async ( action, fields, file, retryOnNonce = true ) => {
	const { ajaxUrl, nonce } = window.durabl ?? {};

	const form = new FormData();
	form.append( 'nonce', nonce ?? '' );
	Object.entries( fields ).forEach( ( [ name, value ] ) =>
		form.append( name, value )
	);
	form.append( 'file', file, NEUTRAL_NAME );

	const response = await fetch( ajaxActionUrl( ajaxUrl, action ), {
		method: 'POST',
		body: form,
	} );

	let data;
	try {
		data = await response.json();
	} catch {
		// Same shape as api/http.js: not JSON means the site is malfunctioning.
		throw {
			code: 'parse_error',
			message: __(
				'The server returned a response that Durabl could not read'
			),
			data: { status: 500, kind: ErrorKind.INTERNAL },
		};
	}

	if ( ! response.ok ) {
		// An expired nonce is refreshed and the upload replayed once.
		if ( 403 === response.status && 'invalid_nonce' === data?.code ) {
			if ( retryOnNonce && ( await refreshNonce() ) ) {
				return post( action, fields, file, false );
			}
			throw {
				code: 'invalid_nonce',
				message: __(
					'Your session security token expired. Please reload the page.'
				),
				data: { status: 403, kind: ErrorKind.PERMISSION },
			};
		}
		throw data;
	}

	return data;
};

/**
 * Checks a file chosen to replace the site's `.htaccess` or `wp-config.php`.
 * Writes nothing; a refusal carries the server's own message.
 *
 * @param {'htaccess'|'wp-config'} kind which file it would replace
 * @param {File}                   file the chosen file
 * @return {Promise<{token: string, size: number}>} the check's token (to send
 *         back with the same file) and the file's size in bytes
 */
export const checkConfigFile = ( kind, file ) =>
	post( CHECK_ACTION, { kind }, file );

/**
 * Replaces the file with the one the check passed. The server verifies the
 * site afterwards and puts the previous file back if it stops working.
 *
 * @param {'htaccess'|'wp-config'} kind  which file to replace
 * @param {File}                   file  the same file the check read
 * @param {string}                 token the token the check answered
 * @return {Promise<{result: string}>} `{ result: 'restored' }`
 */
export const restoreConfigFile = ( kind, file, token ) =>
	post( RESTORE_ACTION, { kind, token }, file );
