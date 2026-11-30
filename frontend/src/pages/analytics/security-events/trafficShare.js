/**
 * Share of all traffic for the Security tab: a label's threats over every request
 * of the window (`threats-top` → `requests.total`), never over the threat total.
 * Shared by Threat Sources by Country and the browser cards so the two cannot
 * divide by different things. The KPI cards do not show it: they show the change
 * against the previous period.
 */

/**
 * A bucket's total, or null when the answer carries none: before the read
 * answers, or from a panel too old to send the bucket. Unknown is not zero.
 *
 * @param {Object|undefined} bucket A threats-top bucket.
 * @return {number|null} Total.
 */
export const bucketTotal = ( bucket ) => {
	const total = bucket?.total;
	return undefined === total || null === total ? null : Number( total );
};

/**
 * Every request of the window, or null while it is unknown.
 *
 * @param {Object|undefined} topThreats The threats-top answer.
 * @return {number|null} Request total.
 */
export const requestsTotal = ( topThreats ) =>
	bucketTotal( topThreats?.requests );

/**
 * Percentage of all requests, or null while the denominator is unknown.
 *
 * @param {number}      value    Threats of one label.
 * @param {number|null} requests Every request of the window.
 * @return {number|null} Share in percent.
 */
export const trafficShare = ( value, requests ) =>
	requests > 0 ? ( ( Number( value ) || 0 ) * 100 ) / requests : null;

/**
 * Short text for a share. Threats are usually a small part of traffic, so a
 * share under 10% keeps one decimal and one under 0.1% is not rounded to zero.
 *
 * @param {number|null} share Share in percent.
 * @return {string} Display text.
 */
export const formatShare = ( share ) => {
	if ( null === share ) {
		return '–';
	}
	if ( share <= 0 ) {
		return '0%';
	}
	if ( share < 0.1 ) {
		return '<0.1%';
	}
	if ( share < 10 ) {
		return `${ Number( share.toFixed( 1 ) ) }%`;
	}
	return `${ Math.round( share ) }%`;
};
