/**
 * A card as "Visa •••• 4242", or '' without one: the receipt, the plan change
 * and Settings' Update card name a card this way.
 *
 * @param {?string} brand Stripe's brand, e.g. `visa`.
 * @param {?string} last4 The card's last four digits.
 * @return {string} The label.
 */
export const cardLabel = ( brand, last4 ) => {
	if ( ! last4 ) {
		return '';
	}
	const name = brand
		? brand.charAt( 0 ).toUpperCase() + brand.slice( 1 )
		: '';
	return `${ name } •••• ${ last4 }`.trim();
};
