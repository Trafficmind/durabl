/**
 * One page of the locally-paginated rules list.
 *
 * The page number is clamped rather than trusted: the list shrinks under it
 * whenever a rule is deleted or the action filter narrows the set, and an
 * out-of-range page renders as an empty grid reading "No rules found" with a
 * pager that offers no way back (the Prev/Next buttons are disabled against
 * a `totalPages` the page already sits past, and at one page the pager is not
 * rendered at all).
 *
 * It also gives the "X–Y of Z" range `components/TablePagination` prints:
 * the 1-based first and last rule on the page, and the filtered total.
 *
 * @param {Array}  rules   Filtered rules, in display order.
 * @param {number} page    1-based page the UI currently holds.
 * @param {number} perPage Rows per page.
 * @return {{totalPages: number, page: number, rules: Array, rangeStart: number, rangeEnd: number, total: number}} Clamped page.
 */
export const rulesPage = ( rules, page, perPage ) => {
	const totalPages = Math.max( 1, Math.ceil( rules.length / perPage ) );
	const safePage = Math.min( Math.max( 1, page ), totalPages );

	const offset = ( safePage - 1 ) * perPage;
	const pageRules = rules.slice( offset, offset + perPage );

	return {
		totalPages,
		page: safePage,
		rules: pageRules,
		rangeStart: pageRules.length ? offset + 1 : 0,
		rangeEnd: offset + pageRules.length,
		total: rules.length,
	};
};
