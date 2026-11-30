/**
 * Whether a Cache Overview card says its data is unavailable: the read failed,
 * or the edge serves no site yet and has measured nothing (TM-2909) — never an
 * empty chart that reads as "nothing cached". Read off a query from
 * `useCacheOverviewApi`, whose `select` flags the not-proxied answer.
 *
 * @param {Object} query a Cache Overview query result
 * @return {boolean} draw the card's "Data unavailable" state
 */
export const dataUnavailable = ( query ) =>
	query.isError || true === query.data?.notProxied;

/**
 * Whether a Cache Overview card has an answer to draw its controls for (PageCard
 * `hasData`). Read off the answer, never off the slice a control picked, so a
 * slice with no rows keeps the control that chose it. The not-proxied answer's
 * empty payload is not an answer: the card drops its controls as for an
 * unavailable read.
 *
 * @param {Object} query a Cache Overview query result
 * @return {boolean} the read answered with data
 */
export const dataAnswered = ( query ) =>
	Boolean( query.data?.data ) && true !== query.data?.notProxied;
