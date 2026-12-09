/**
 * The statuses `GET /license/checkout/status` can answer for a purchase that
 * ended without being paid: it will never turn live. One list for the two
 * places that ask about a purchase — the Plans checkout's wait after a payment
 * it confirmed (`useCheckout`) and the return to Settings from a bank or
 * wallet page (`useCheckoutReturn`) — so one answer never reads as failed on
 * one page and late on the other. `incomplete_expired` is Stripe's own status;
 * the panel stores none of it today, and it stays here for a panel that does.
 */
export const ENDED_PURCHASE_STATUSES = [
	'incomplete_expired',
	'canceled',
	'unpaid',
	'past_due',
];
