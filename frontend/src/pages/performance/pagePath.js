// A report is titled by the page's path, as the design draws it; the link
// behind the title keeps the whole address. One that does not parse is shown
// whole.
export const pagePathOf = ( url ) => {
	try {
		const { pathname, search, hash } = new URL( url );
		return `${ pathname }${ search }${ hash }`;
	} catch {
		return url;
	}
};
