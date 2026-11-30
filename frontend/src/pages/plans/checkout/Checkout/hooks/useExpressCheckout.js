import { useEffect, useRef, useState } from '@wordpress/element';
import { loadStripe } from 'lib/stripe';
import { WALLETS } from '../../paymentMethods';

// One wallet per element: each button is then a cell of the checkout's method
// row, one column wide, as the design's tiles (an element holding both lays
// them out itself and folds the second under "See more" in a narrow cell). The
// checkout draws its own PayPal and Klarna, and Link and Amazon Pay are not
// offered. `always` shows Apple Pay outside Safari too (desktop Chrome, Edge,
// Firefox) and each wallet without a card saved in it, where the browser
// supports it at all.
const onlyWallet = ( wallet ) => ( {
	applePay: 'applePay' === wallet ? 'always' : 'never',
	googlePay: 'googlePay' === wallet ? 'always' : 'never',
	link: 'never',
	paypal: 'never',
	klarna: 'never',
	amazonPay: 'never',
} );

/**
 * Apple Pay and Google Pay through Stripe's Express Checkout Element, one
 * element per wallet, each mounted where `refs[ wallet ]` is set: Stripe draws
 * the button (its brand's own look, here outlined and wordmark-only) and shows
 * it only where the browser, the device and a domain registered with Stripe
 * allow it — never on plain HTTP. `shown` names the wallets Stripe shows, so
 * the page keeps no cell for a wallet until Stripe shows it (no placeholder:
 * the row grows once Stripe answers). A paid subscription is priced in each element
 * (`amount` in cents, `currency`); approving in a wallet's sheet calls
 * `onConfirm( { stripe, elements, event } )`, which starts the purchase and
 * confirms it with Stripe.
 *
 * @param {Object}   args
 * @param {boolean}  args.enabled        Whether the buttons may show.
 * @param {string}   args.publishableKey The panel's Stripe key.
 * @param {number}   args.amount         Due today, in cents.
 * @param {string}   args.currency       ISO code.
 * @param {Function} args.onConfirm      Pays with the approved wallet.
 * @return {{ refs: Object, shown: string[], available: boolean, count: number }}
 *         each wallet's container, and the wallets shown.
 */
export const useExpressCheckout = ( {
	enabled,
	publishableKey,
	amount,
	currency,
	onConfirm,
} ) => {
	const [ nodes, setNodes ] = useState( {} );
	const [ ready, setReady ] = useState( {} );
	const groups = useRef( [] );
	// The latest handler, so the elements are not built again on every render.
	const confirm = useRef( onConfirm );
	confirm.current = onConfirm;

	// One ref callback per wallet for the hook's life.
	const [ refs ] = useState( () =>
		Object.fromEntries(
			WALLETS.map( ( wallet ) => [
				wallet,
				( node ) =>
					setNodes( ( current ) =>
						current[ wallet ] === node
							? current
							: { ...current, [ wallet ]: node }
					),
			] )
		)
	);

	const live = enabled && Boolean( publishableKey && currency ) && amount > 0;
	const mounted = WALLETS.every( ( wallet ) => nodes[ wallet ] );

	useEffect( () => {
		if ( ! live || ! mounted ) {
			return;
		}
		const elements = [];
		let gone = false;
		loadStripe()
			.then( ( Stripe ) => {
				if ( gone ) {
					return;
				}
				const stripe = Stripe( publishableKey );
				WALLETS.forEach( ( wallet ) => {
					const group = stripe.elements( {
						mode: 'subscription',
						amount,
						currency: currency.toLowerCase(),
						appearance: { variables: { borderRadius: '8px' } },
					} );
					groups.current.push( group );
					const element = group.create( 'expressCheckout', {
						paymentMethods: onlyWallet( wallet ),
						// Both sit in the row's own grey frame, which hides the
						// button's outer 2px: Google Pay's dark outline, which no
						// option removes, is cropped there.
						buttonHeight: 46,
						buttonTheme: {
							applePay: 'white',
							googlePay: 'white',
						},
						buttonType: { applePay: 'plain', googlePay: 'plain' },
					} );
					element.on( 'ready', ( { availablePaymentMethods } ) =>
						setReady( ( current ) => ( {
							...current,
							[ wallet ]: Boolean(
								availablePaymentMethods?.[ wallet ]
							),
						} ) )
					);
					element.on( 'confirm', ( event ) =>
						confirm.current?.( { stripe, elements: group, event } )
					);
					element.mount( nodes[ wallet ] );
					elements.push( element );
				} );
			} )
			// No Stripe.js, no wallets: the card fields say why.
			.catch( () => {} );

		return () => {
			gone = true;
			elements.forEach( ( element ) => element.destroy() );
			groups.current = [];
			setReady( {} );
		};
		// The amount follows through `update()` below, without new buttons.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ live, mounted, nodes, publishableKey, currency ] );

	useEffect( () => {
		if ( amount > 0 ) {
			groups.current.forEach( ( group ) => group.update( { amount } ) );
		}
	}, [ amount ] );

	const shown = WALLETS.filter( ( wallet ) => ready[ wallet ] );

	return {
		refs,
		shown,
		available: shown.length > 0,
		count: shown.length,
	};
};
