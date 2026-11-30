export const LIST_STATE = {
	SCANNING: 'scanning',
	UNAVAILABLE: 'unavailable',
	NO_RUN: 'no_run',
	LOADING: 'loading',
	READY: 'ready',
};

/**
 * What the results list may claim. Only READY may say "no issues": every other
 * state means nobody has read the findings yet. A failed refetch that still
 * holds rows stays READY, so real findings are not hidden behind the error.
 * With no scan yet the list may still hold background-monitoring findings, so
 * NO_RUN stands only for an empty list (and LOADING while it is read).
 * A running scan writes its issues as it goes, so SCANNING stands only for a
 * list with no row yet: the rows found so far are READY, and an empty list is
 * never told "no issues" mid-scan. The plugin or theme view lists installed
 * components rather than findings, so a scan never empties it.
 *
 * @param {Object}  root0
 * @param {boolean} root0.scanActive
 * @param {boolean} root0.componentView
 * @param {boolean} root0.unavailable
 * @param {boolean} root0.noRun
 * @param {boolean} root0.hasRun
 * @param {boolean} root0.loading
 * @param {boolean} root0.hasRows
 * @return {string} One of LIST_STATE.
 */
export const listStateFor = ( {
	scanActive,
	componentView = false,
	unavailable,
	noRun,
	hasRun,
	loading,
	hasRows,
} ) => {
	if ( scanActive && ! hasRows && ! componentView ) {
		return LIST_STATE.SCANNING;
	}
	if ( unavailable && ! hasRows ) {
		return LIST_STATE.UNAVAILABLE;
	}
	if ( noRun && ! hasRows ) {
		return loading ? LIST_STATE.LOADING : LIST_STATE.NO_RUN;
	}
	if ( loading || ( ! hasRun && ! noRun ) ) {
		return LIST_STATE.LOADING;
	}
	return LIST_STATE.READY;
};
