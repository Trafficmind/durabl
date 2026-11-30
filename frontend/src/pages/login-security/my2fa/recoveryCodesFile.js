import { __, sprintf } from 'lib/i18n';

/**
 * How a code is shown, copied and saved: two groups of five, upper case. The backend
 * folds case and strips the dash, so the code can be typed back exactly as shown.
 *
 * @param {string} code
 * @return {string} display form
 */
export const displayRecoveryCode = ( code ) =>
	`${ code.slice( 0, 5 ) }-${ code.slice( 5 ) }`.toUpperCase();

/**
 * Plain-text contents of the downloaded recovery-codes file.
 *
 * @param {Object}   options
 * @param {string[]} options.codes
 * @param {string}   options.account
 * @param {string}   options.site
 * @return {string} file contents
 */
export const recoveryCodesFileContents = ( { codes, account, site } ) =>
	[
		sprintf(
			/* translators: 1: site name, 2: username */
			__( 'Two-Factor Authentication Recovery Codes - %1$s (%2$s)' ),
			site,
			account
		),
		'',
		__(
			'Each line is a single recovery code. After entering your username and password, enter one of them on the two-factor authentication screen instead of a verification code. Each code may be used only once.'
		),
		'',
		...codes.map( displayRecoveryCode ),
		'',
	].join( '\r\n' );

/**
 * @param {string} account username the file is named after
 * @return {string} file name
 */
export const recoveryCodesFileName = ( account ) =>
	`${ window.location.hostname }_${ account }_recoverycodes.txt`;

/**
 * Hands the browser a text file to save.
 *
 * @param {string} contents
 * @param {string} fileName
 */
export const saveTextFile = ( contents, fileName ) => {
	const blob = new Blob( [ contents ], { type: 'text/plain;charset=utf-8' } );
	const url = URL.createObjectURL( blob );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = fileName;
	link.click();
	URL.revokeObjectURL( url );
};
