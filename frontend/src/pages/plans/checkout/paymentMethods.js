/**
 * The payment methods the checkout's row offers (Figma 13251:128649): a card in
 * Stripe's card fields, or PayPal or Klarna, which take the buyer to their own
 * page to approve the payment and back to Settings' purchase return. Apple Pay
 * and Google Pay are not in this row: Stripe draws those buttons itself
 * (`Checkout/hooks/useExpressCheckout.js`).
 */
export const PayMethod = {
	CARD: 'card',
	PAYPAL: 'paypal',
	KLARNA: 'klarna',
};

/** The row's order. */
export const PAY_METHODS = [
	PayMethod.CARD,
	PayMethod.PAYPAL,
	PayMethod.KLARNA,
];

/** Stripe's wallet buttons, a cell each after PayPal in the row's order. */
export const WALLETS = [ 'applePay', 'googlePay' ];
