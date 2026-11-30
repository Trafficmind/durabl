/**
 * The longest start of a text whose UTF-8 encoding fits in a number of bytes,
 * never cut inside a character: what the blocked-crawler page can carry of a
 * message over the limit (`Service\CrawlerBlockResponse::MAX_BYTES` counts
 * UTF-8 bytes).
 *
 * @param {string} text     the message
 * @param {number} maxBytes the limit
 * @return {string} the text, or as much of it as fits
 */
export const cutToBytes = ( text, maxBytes ) => {
	let bytes = 0;
	let cut = '';
	// `for…of` walks code points, so a character outside the BMP (an emoji)
	// is one step of four bytes, never half a surrogate pair.
	for ( const char of text ) {
		const point = char.codePointAt( 0 );
		let size = 4;
		if ( point < 0x80 ) {
			size = 1;
		} else if ( point < 0x800 ) {
			size = 2;
		} else if ( point < 0x10000 ) {
			size = 3;
		}
		if ( bytes + size > maxBytes ) {
			break;
		}
		bytes += size;
		cut += char;
	}
	return cut;
};
