/**
 * Map the shared HeaderFilters selection ({ crawler, company, category }) to the
 * request-param subset the AI-crawler endpoints expect. Omits empty filters so
 * they don't narrow the query. Spread into each crawl-control query's params.
 *
 * Shared by every Crawl Control sub-tab (overview / metrics / robots) — they
 * all consume the same page-level HeaderFilters output.
 *
 * @param {Object} [filters] { crawler?, company?, category? }
 * @return {Object} request-param subset (possibly empty).
 */
export const buildFilterParams = ( filters = {} ) => ( {
	...( filters.crawler && { crawler_name: filters.crawler } ),
	...( filters.company && { company: filters.company } ),
	...( filters.category && { category: filters.category } ),
} );
