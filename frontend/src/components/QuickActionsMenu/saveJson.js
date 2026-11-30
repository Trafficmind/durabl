/**
 * Hands the browser a JSON file to save.
 *
 * @param {*}      data     What to save.
 * @param {string} baseName File name without the date and extension.
 */
export const saveJson = ( data, baseName ) => {
	const name = `${ baseName }-${ new Date()
		.toISOString()
		.slice( 0, 10 ) }.json`;
	const blob = new Blob( [ JSON.stringify( data, null, 2 ) ], {
		type: 'application/json',
	} );
	const url = URL.createObjectURL( blob );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = name;
	link.click();
	URL.revokeObjectURL( url );
};
