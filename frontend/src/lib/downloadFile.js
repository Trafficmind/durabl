/**
 * Save text the page built as a file (an exported `.json`, a `.csv`).
 *
 * @param {string} fileName the name the browser suggests
 * @param {string} text     the file's content
 * @param {string} type     its media type
 */
export const downloadTextFile = ( fileName, text, type ) => {
	const url = URL.createObjectURL( new Blob( [ text ], { type } ) );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = fileName;
	link.click();
	URL.revokeObjectURL( url );
};
