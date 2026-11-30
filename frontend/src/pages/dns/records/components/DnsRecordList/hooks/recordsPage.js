// The page-size picker's arithmetic, pure so it is tested apart from the hook
// (`test/recordsPage.test.js`).

/**
 * The `_start`/`_end` window the records read asks for.
 *
 * @param {number} page    zero-based page index
 * @param {number} perPage rows per page (10, 25 or 50)
 */
export const pageWindow = ( page, perPage ) => ( {
	_start: page * perPage,
	_end: page * perPage + perPage,
} );

/**
 * What the pager shows for that window.
 *
 * @param {Object} root0
 * @param {number} root0.page         zero-based page index
 * @param {number} root0.perPage      rows per page
 * @param {number} root0.totalCount   rows across every page
 * @param {number} root0.smallestPage the smallest page size on offer: the pager
 *                                    shows only past it, and stays on a larger
 *                                    size so the picker can be switched back
 */
export const pagerState = ( { page, perPage, totalCount, smallestPage } ) => {
	const { _start: start } = pageWindow( page, perPage );
	const rangeEnd = Math.min( totalCount, start + perPage );

	return {
		rangeStart: totalCount === 0 ? 0 : start + 1,
		rangeEnd,
		canGoPrev: page > 0,
		canGoNext: rangeEnd < totalCount,
		show: totalCount > smallestPage,
	};
};
