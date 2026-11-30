/**
 * Page index to show after deleting one rule.
 *
 * Deleting the last remaining row on a page (other than the first) would leave
 * the current page index pointing past the end of the shrunk result set, so the
 * next fetch would request a non-existent page (empty envelope → a "No data"
 * flash and a wasted refetch). Stepping back one page keeps the request on a
 * valid page; every other deletion stays put and lets the list backfill.
 *
 * @param {number} rowsOnPage Rows currently shown on the active page.
 * @param {number} safePage   Current (clamped) zero-based page index.
 * @return {number} Zero-based page index to show after the deletion.
 */
export const pageAfterDeletion = ( rowsOnPage, safePage ) =>
	rowsOnPage <= 1 && safePage > 0 ? safePage - 1 : safePage;
