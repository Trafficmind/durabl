import { pendingRefetchInterval } from '../../lib/pendingRefetch';

/**
 * The 409 codes `GET /vpn/promo-codes` answers when the site's key cannot be
 * used for the codes yet (`VpnPromoCodesService::access_error()`). Each one is
 * a state of the offer, not a failure, so the page draws it itself.
 */
export const PromoCodeAccess = {
	PENDING: 'vpn_activation_pending',
	REJECTED: 'vpn_key_rejected',
};

/** How often the list is read again while the key's registration is pending. */
export const PENDING_REFETCH_MS = 30_000;

const ACCESS_CODES = Object.values( PromoCodeAccess );

/**
 * The access state a failed read names, or null for any other failure.
 *
 * @param {any} error a failed request's error
 * @return {?string} one of `PromoCodeAccess`, or null
 */
export const accessStateOf = ( error ) =>
	ACCESS_CODES.includes( error?.code ) ? error.code : null;

/**
 * Whether a failed request is one of the access states the offer draws, which
 * the reveal's error toast therefore leaves out.
 *
 * @param {any} error a failed request's error
 * @return {boolean} true for an access state
 */
export const isAccessState = ( error ) => null !== accessStateOf( error );

/**
 * The list read's answer for an access state, and the failure itself for
 * anything else: `{ access, codes: [] }`, where `access` is one of
 * `PromoCodeAccess`.
 *
 * The state is kept as the query's data, not as its error, because TanStack
 * clears the error of a query that holds no data each time it fetches again:
 * held as an error, the pending state read as "no answer yet" during every
 * 30-second re-read, and the offer swapped its coupons for the loading block
 * and back. Data stays in place while a re-read is in flight.
 *
 * @param {any} error the list request's error
 * @return {{access: string, codes: Array}} the access state as data
 * @throws {any} the error, when it names no access state
 */
export const accessStateOrThrow = ( error ) => {
	const access = accessStateOf( error );
	if ( null === access ) {
		throw error;
	}

	return { access, codes: [] };
};

/**
 * The refetch interval of the list: every `PENDING_REFETCH_MS` while the last
 * read answered that the registration is pending, otherwise none
 * (`lib/pendingRefetch.js` has the model it shares with the Performance reads).
 *
 * @param {Object} state
 * @param {any}    state.error the list query's error, or null
 * @param {any}    state.data  the list query's data, or undefined
 * @return {number|false} the interval in milliseconds, or false
 */
export const refetchIntervalFor = pendingRefetchInterval( {
	isPending: ( data ) => PromoCodeAccess.PENDING === data?.access,
	interval: PENDING_REFETCH_MS,
} );

/**
 * What the coupon offer shows, from the outcome of the list read:
 *
 * - `cards` — the codes;
 * - `empty` — no codes, or the first read still out;
 * - `pending` — the key's registration not answered yet;
 * - `rejected` — Trafficmind refused the site's key;
 * - `unavailable` — any other failure with no codes read before it.
 *
 * An access state replaces the codes it follows, and stays while the next read
 * is in flight. Any other failure of a re-read keeps the codes already read
 * (the query keeps its last data), so a code just revealed stays on screen;
 * the page's error banner reports the failure.
 *
 * @param {Object} outcome
 * @param {any}    outcome.error the list query's error, or null
 * @param {any}    outcome.data  the list query's data, undefined before an answer
 * @return {string} the view
 */
export const offerView = ( { error, data } ) => {
	const codes = data?.codes ?? [];

	if ( error ) {
		return codes.length > 0 ? 'cards' : 'unavailable';
	}

	switch ( data?.access ) {
		case PromoCodeAccess.PENDING:
			return 'pending';
		case PromoCodeAccess.REJECTED:
			return 'rejected';
		default:
			return codes.length > 0 ? 'cards' : 'empty';
	}
};
