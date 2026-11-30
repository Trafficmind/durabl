import { __ } from 'lib/i18n';
import { isDomainNotRegistered } from 'lib/queryErrors';
import {
	isTrafficmindUnavailable,
	trafficmindConnectionMessage,
} from 'lib/trafficmindConnection';

/**
 * Whether a failed read of a lapsed zone's records is a **refusal** (the panel
 * answered, and declined) rather than an outage. The read is expected to succeed
 * there; when it does not, the table shows the refusal as its empty state instead
 * of the "Data unavailable" block (which drops the label), and the page banner
 * skips it (`useDnsRecordsQuery`'s `skipErrorBanner`) since the table already says
 * it. An outage is never a refusal.
 *
 * @param {Object}  state
 * @param {boolean} state.isError  the records read failed.
 * @param {any}     state.error    what it failed with.
 * @param {boolean} state.readOnly lapsed subscription, zone still bound.
 * @return {boolean} true for a refusal of the lapsed read.
 */
export const isZoneReadRefused = ( { isError, error, readOnly = false } ) =>
	!! readOnly && !! isError && ! isTrafficmindUnavailable( error );

/**
 * What the Records table says when it has no rows.
 *
 * A failed load must not read as "no DNS records found" — that's a real,
 * plausible empty state on this table and indistinguishable from one. On a lapsed
 * zone (`readOnly`) a failure that is not an outage is the panel declining the read
 * — a zone-access refusal, not a subscription one (the panel serves this read to a
 * lapsed installation, so nothing here offers an upgrade) — and it gets a sentence
 * of its own instead of the generic one.
 *
 * @param {Object}  state
 * @param {boolean} state.isError  the records read failed.
 * @param {any}     state.error    what it failed with.
 * @param {boolean} state.readOnly lapsed subscription, zone still bound.
 * @return {string} the empty-state text.
 */
export const recordsEmptyLabel = ( { isError, error, readOnly = false } ) => {
	if ( ! isError ) {
		return __( 'No DNS records found' );
	}
	if ( isTrafficmindUnavailable( error ) ) {
		return trafficmindConnectionMessage();
	}
	if ( isZoneReadRefused( { isError, error, readOnly } ) ) {
		return __( 'Trafficmind declined to load this zone’s DNS records' );
	}
	return __( 'Failed to load DNS records.' );
};

/**
 * Whether the Records toolbar may offer Export. The export is this same read
 * (`exportDnsRecords` lists the zone), so on a lapsed zone (`readOnly`) it is
 * offered unless the read actually failed — then a click would only turn into an
 * error toast for an outcome the empty state already explains. A subscribed
 * installation keeps it as before.
 *
 * @param {Object}  state
 * @param {boolean} state.isError  the records read failed.
 * @param {boolean} state.readOnly lapsed subscription, zone still bound.
 * @return {boolean} true when Export may be shown.
 */
export const isExportAvailable = ( { isError = false, readOnly = false } ) =>
	! readOnly || ! isError;

/**
 * Whether the Records table keeps its toolbar (Add record, Import, Export,
 * search, filters) and column headers over a failed read. Only a read refused
 * for want of a linked domain does: that is a setup stage the page's notice
 * names, not a broken read. Any other failure hides them as before.
 *
 * @param {Object}  state
 * @param {boolean} state.isError the records read failed.
 * @param {any}     state.error   what it failed with.
 * @return {boolean} true while no domain is linked yet.
 */
export const keepsRecordControls = ( { isError = false, error } ) =>
	!! isError && isDomainNotRegistered( error );
