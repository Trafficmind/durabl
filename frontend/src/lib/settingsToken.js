/**
 * The Import/Export token: an exported settings document as one line of text to
 * paste into another site — the same document a downloaded `.json` file holds,
 * base64 encoded. The server reads the document either way.
 */

// The parts an export can carry, in display order (SettingsTransfer::PARTS).
export const SETTINGS_PARTS = [ 'blocked_ips', 'rules', 'settings' ];

const SETTINGS_FORMAT = 'durabl-settings';

const toBase64 = ( text ) =>
	window.btoa(
		encodeURIComponent( text ).replace( /%([0-9A-F]{2})/g, ( _, hex ) =>
			String.fromCharCode( parseInt( hex, 16 ) )
		)
	);

const fromBase64 = ( text ) =>
	decodeURIComponent(
		Array.from(
			window.atob( text ),
			( char ) =>
				'%' + char.charCodeAt( 0 ).toString( 16 ).padStart( 2, '0' )
		).join( '' )
	);

/**
 * Whether a parsed object is a settings document. Its version and contents are
 * the server's to judge.
 *
 * @param {*} document
 * @return {boolean} whether it can be sent for import
 */
export const isSettingsDocument = ( document ) =>
	Boolean( document ) &&
	typeof document === 'object' &&
	document.format === SETTINGS_FORMAT;

/**
 * @param {Object} document the exported settings document
 * @return {string} the token
 */
export const encodeSettingsToken = ( document ) =>
	toBase64( JSON.stringify( document ) );

/**
 * @param {string} token what was pasted
 * @return {?Object} the document, or null when the text is not a token
 */
export const decodeSettingsToken = ( token ) => {
	try {
		const document = JSON.parse( fromBase64( String( token ).trim() ) );
		return isSettingsDocument( document ) ? document : null;
	} catch {
		return null;
	}
};
