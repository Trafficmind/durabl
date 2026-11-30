const toNonNegativeInteger = ( value ) => {
	const number = Number( value );
	return Number.isFinite( number ) ? Math.max( 0, Math.floor( number ) ) : 0;
};

// Whether a persisted per-run reputation snapshot belongs to the currently
// displayed run, vs a stale leftover from a prior run not yet overwritten.
// Missing/zero ids on either side are treated as "not comparable" (trust the
// snapshot) so a pre-run-id snapshot, or a page that hasn't resolved its
// current run yet, doesn't spuriously hide good data.
export const belongsToCurrentRun = ( snapshotRunId, currentRunId ) => {
	const snapshot = toNonNegativeInteger( snapshotRunId );
	const current = toNonNegativeInteger( currentRunId );
	return ! snapshot || ! current || snapshot === current;
};

/**
 * Whether a reputation card should say its check could not be completed: the
 * page shows a finished run that included the check, the reputation data has
 * loaded, and that run left no result for the card. A failed call writes no
 * snapshot, so without this the card would read "Not scanned yet" after a scan.
 *
 * @param {Object}  root0
 * @param {boolean} root0.loaded       Whether the reputation data has loaded.
 * @param {boolean} root0.hasRows      Whether the card has rows to show.
 * @param {boolean} root0.scanActive   Whether a scan is currently running.
 * @param {?number} root0.currentRunId The run the page currently displays.
 * @param {boolean} root0.checkInRun   Whether that run included the check.
 * @return {boolean} True when the card should show "Could not check".
 */
export const couldNotCheck = ( {
	loaded,
	hasRows,
	scanActive,
	currentRunId,
	checkInRun,
} ) =>
	loaded &&
	! hasRows &&
	! scanActive &&
	toNonNegativeInteger( currentRunId ) > 0 &&
	false !== checkInRun;
