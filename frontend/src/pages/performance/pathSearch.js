/**
 * The path Enter in the path picker's search chooses: the first one the server
 * found for the text typed, once the list shows those results. The field is
 * debounced and the paths are read from the server, so until then the list may
 * still be an earlier search's, and Enter chooses nothing. The home page, always
 * the first option, is not a result.
 *
 * @param {Object}  args
 * @param {string}  args.typed    the search field's text
 * @param {string}  args.search   the search the list was read for
 * @param {boolean} args.fetching that read is still in flight
 * @param {Array}   args.options  the picker's options, the home page first
 * @return {Object|null} the option to choose, or null for none yet
 */
export const firstFoundPath = ( { typed, search, fetching, options } ) => {
	if ( ! typed.trim() || typed !== search || fetching ) {
		return null;
	}

	return options.find( ( option ) => '' !== option.value ) ?? null;
};
