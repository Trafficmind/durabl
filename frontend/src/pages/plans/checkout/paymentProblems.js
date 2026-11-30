import { ErrorKind, errorKind } from 'lib/apiError';

/**
 * What the payment step can say about a purchase, by the code the purchase
 * answers (Figma 12224:120195): a refusal the buyer can act on, the bank's
 * confirmation still pending, or a plan the site already has.
 */
export const PaymentNotice = {
	DECLINED: 'card_declined',
	INSUFFICIENT_FUNDS: 'insufficient_funds',
	AUTHENTICATION_FAILED: 'authentication_failed',
	FAILED: 'payment_failed',
	TOO_MANY_ATTEMPTS: 'too_many_attempts',
	CONFIRM_IN_BANK: 'requires_action',
	ALREADY_ACTIVE: 'plan_already_active',
	// PayPal or Klarna chosen for a payment Stripe does not take it for.
	METHOD_UNAVAILABLE: 'payment_method_unavailable',
};

/** The payment fields a refusal can point at (Figma 12224:119778). */
export const PaymentField = {
	NUMBER: 'number',
	EXPIRY: 'expiry',
	CVC: 'cvc',
	VAT_ID: 'vat_id',
};

// A field refusal's code → the field it is about.
const FIELD_CODES = {
	invalid_card_number: PaymentField.NUMBER,
	card_expired: PaymentField.EXPIRY,
	incomplete_cvc: PaymentField.CVC,
	invalid_vat_id: PaymentField.VAT_ID,
};

// The refusals said by their own notice.
const NOTICE_CODES = [
	PaymentNotice.DECLINED,
	PaymentNotice.INSUFFICIENT_FUNDS,
	PaymentNotice.AUTHENTICATION_FAILED,
	PaymentNotice.ALREADY_ACTIVE,
	PaymentNotice.METHOD_UNAVAILABLE,
];

/**
 * The fields a purchase refusal points at: its code, and every code in its
 * `data.fields`. Nothing here checks a value — the codes are the purchase's
 * (or the payment provider's) answer.
 *
 * @param {any} error the purchase's error, or null
 * @return {string[]} `PaymentField`s, each once
 */
export const refusedFields = ( error ) => {
	if ( ! error ) {
		return [];
	}
	const codes = [
		error.code,
		...( Array.isArray( error.data?.fields ) ? error.data.fields : [] ),
	];
	return [
		...new Set( codes.map( ( code ) => FIELD_CODES[ code ] ) ),
	].filter( Boolean );
};

/**
 * The notice a purchase refusal shows over the card fields: its own for a
 * declined card, short funds, a failed authentication or a plan already
 * active; "Too many attempts" for a rate-limited answer; none when it points
 * at fields (they say it themselves); "Something went wrong" for anything else.
 *
 * @param {any} error the purchase's error, or null
 * @return {?string} a `PaymentNotice`, or null
 */
export const paymentNotice = ( error ) => {
	if ( ! error ) {
		return null;
	}
	if ( NOTICE_CODES.includes( error.code ) ) {
		return error.code;
	}
	if (
		PaymentNotice.TOO_MANY_ATTEMPTS === error.code ||
		ErrorKind.RATE_LIMITED === errorKind( error )
	) {
		return PaymentNotice.TOO_MANY_ATTEMPTS;
	}
	if ( refusedFields( error ).length ) {
		return null;
	}
	return PaymentNotice.FAILED;
};
