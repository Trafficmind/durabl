import { __, formatDate, sprintf } from 'lib/i18n';

/** Statuses `GET /vpn/promo-codes` reports for a code. */
export const PromoCodeStatus = {
	AVAILABLE: 'available',
	REDEEMED: 'redeemed',
};

const day = ( iso ) =>
	iso ? formatDate( iso, { day: '2-digit', month: 'short' } ) : '';

/**
 * "Coupon 3", built from the code's slot rather than ApexGuard's `label`,
 * which is English whatever the admin's language.
 *
 * @param {Object} code a code from `GET /vpn/promo-codes`
 */
const couponLabel = ( code ) =>
	sprintf(
		/* translators: %d: the coupon's number, from 1. */
		__( 'Coupon %d' ),
		code.slot
	);

/**
 * "Redeemed 12 Sep", or "Redeemed" when ApexGuard sent no date.
 *
 * @param {Object} code a redeemed code
 */
const redeemedOn = ( code ) =>
	sprintf(
		/* translators: %s: the day a coupon was redeemed, e.g. "12 Sep". */
		__( 'Redeemed %s' ),
		day( code.redeemed_at )
	).trim();

/**
 * The card a code is drawn as: `field` names the `CodeField` variant, `action`
 * the button under it — `reveal` for a hidden code, `getVpn` for a revealed
 * one (ApexGuard's page for it), `redeemed` for a spent one.
 *
 * @param {Object} code a code from `GET /vpn/promo-codes`
 */
export const couponCard = ( code ) => {
	const base = { key: code.id, id: code.id, label: couponLabel( code ) };

	if ( PromoCodeStatus.REDEEMED === code.status ) {
		return {
			...base,
			field: 'note',
			text: redeemedOn( code ),
			action: 'redeemed',
		};
	}
	if ( code.code ) {
		return {
			...base,
			field: 'code',
			text: code.code,
			action: 'getVpn',
			redeemUrl: code.redeem_url ?? '',
		};
	}
	return { ...base, field: 'hidden', action: 'reveal' };
};

/**
 * The cards drawn while the site's key is being registered: one hidden coupon
 * per coupon the plan includes, numbered from 1, so the grid keeps its shape
 * under the notice. They name no code, so nothing on them can be revealed.
 *
 * @param {number} total coupons the plan includes
 * @return {Array<Object>} cards as `couponCard()` builds them
 */
export const pendingCouponCards = ( total ) =>
	Array.from( { length: total }, ( _, index ) =>
		couponCard( { id: `pending-${ index + 1 }`, slot: index + 1 } )
	);
