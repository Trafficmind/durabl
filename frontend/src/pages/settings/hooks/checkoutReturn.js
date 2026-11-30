/**
 * The decisions behind a return from a payment that left the Plans page, kept
 * pure so they can be tested without a mounted page. The one effect that uses
 * them lives in `hooks/useCheckoutReturn.js`.
 */

/**
 * Query param the Plans checkout's Stripe `return_url` carries. Ours rather than
 * Stripe's `redirect_status`, so the marker does not depend on the method. Its
 * value is the purchase's subscription id (not a secret), so the return can ask
 * the panel about that purchase; an older return carries `1`.
 */
export const CHECKOUT_RETURN_PARAM = 'tm_checkout';

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/**
 * What Stripe adds to the `return_url`. The client secrets must not stay in the
 * address bar, the history or a reported error's URL.
 */
const STRIPE_RETURN_PARAMS = [
	'payment_intent',
	'payment_intent_client_secret',
	'setup_intent',
	'setup_intent_client_secret',
	'redirect_status',
];

/**
 * How the payment that left the page ended, by Stripe's `redirect_status`:
 * `succeeded`, `processing` or `failed`; null without one.
 *
 * @param {string} search `window.location.search`.
 */
export const checkoutReturnStatus = ( search ) =>
	new URLSearchParams( search ?? '' ).get( 'redirect_status' );

/**
 * The purchase a return from checkout is about, or null when the marker names
 * none.
 *
 * @param {string} search `window.location.search`.
 * @return {?string} The subscription id.
 */
export const checkoutReturnSubscription = ( search ) => {
	const value = new URLSearchParams( search ?? '' ).get(
		CHECKOUT_RETURN_PARAM
	);
	return value && UUID.test( value ) ? value : null;
};

/**
 * Whether the URL is a return from checkout.
 *
 * @param {string} search `window.location.search`.
 */
export const hasCheckoutReturn = ( search ) =>
	new URLSearchParams( search ?? '' ).has( CHECKOUT_RETURN_PARAM );

/**
 * The same URL with the marker dropped, for `history.replaceState` — the param is
 * meaningless once consumed, and leaving it would make every later reload of this
 * page re-read the license upstream.
 *
 * @param {{search: string, pathname: string, hash: string}} location `window.location`.
 */
export const urlWithoutCheckoutReturn = ( { search, pathname, hash } = {} ) => {
	const params = new URLSearchParams( search ?? '' );
	params.delete( CHECKOUT_RETURN_PARAM );
	STRIPE_RETURN_PARAMS.forEach( ( name ) => params.delete( name ) );
	const qs = params.toString();

	return ( pathname ?? '' ) + ( qs ? '?' + qs : '' ) + ( hash ?? '' );
};
