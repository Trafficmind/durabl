import { http } from './http';

const R = '/vpn/promo-codes';

/**
 * The installation's ApexGuard promo codes:
 * `{ total, available, codes: [ { id, slot, label, status, revealed, code, redeem_url, redeemed_at } ] }`.
 */
export const getVpnPromoCodes = () => http.get( R );

/**
 * Reveals one code and answers with it, `code` and `redeem_url` filled — or
 * `redeemed` when it was redeemed in the meantime.
 *
 * @param {number} id The code's ApexGuard id, from the list.
 */
export const revealVpnPromoCode = ( id ) =>
	http.post( `${ R }/${ encodeURIComponent( id ) }/reveal` );
