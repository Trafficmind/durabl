/**
 * Stripe.js, loaded from Stripe on the checkout's payment step only. Stripe does
 * not allow it to be self-hosted or bundled; it draws the payment form in its
 * own frames, so card details never reach this site.
 */
export const STRIPE_JS_URL = 'https://js.stripe.com/v3/';

let loading = null;

/**
 * Load Stripe.js once.
 *
 * @return {Promise<Function>} `window.Stripe`
 */
export const loadStripe = () => {
	if ( window.Stripe ) {
		return Promise.resolve( window.Stripe );
	}
	if ( ! loading ) {
		loading = new Promise( ( resolve, reject ) => {
			const script = document.createElement( 'script' );
			script.src = STRIPE_JS_URL;
			script.async = true;
			script.onload = () =>
				window.Stripe
					? resolve( window.Stripe )
					: reject( new Error( 'Stripe.js did not load' ) );
			script.onerror = () => {
				// A later attempt may load it.
				loading = null;
				script.remove();
				reject( new Error( 'Stripe.js did not load' ) );
			};
			document.head.appendChild( script );
		} );
	}
	return loading;
};
