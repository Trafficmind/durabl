import { useEffect, useState } from '@wordpress/element';
import { loadStripe } from 'lib/stripe';

/** The three card fields, in the order the form lays them out. */
export const CardField = {
	NUMBER: 'number',
	EXPIRY: 'expiry',
	CVC: 'cvc',
};

// Stripe's element type and placeholder per field.
const ELEMENT = {
	[ CardField.NUMBER ]: {
		type: 'cardNumber',
		// Our own card glyph sits in front of the field, and no Link button.
		options: {
			placeholder: '1234 1234 1234 1234',
			showIcon: false,
			disableLink: true,
		},
	},
	[ CardField.EXPIRY ]: {
		type: 'cardExpiry',
		options: { placeholder: 'MM / YY' },
	},
	[ CardField.CVC ]: { type: 'cardCvc', options: { placeholder: 'CVC' } },
};

const FIELDS = Object.values( CardField );

const EMPTY_STATE = { complete: false, error: '', empty: true };

/**
 * Which field a Stripe error is about, from its code (`incomplete_number`,
 * `invalid_expiry_year_past`, `incorrect_cvc`…); '' for a card's refusal.
 *
 * @param {?Object} error Stripe's error.
 * @return {string} a `CardField`, or ''.
 */
export const cardFieldOf = ( error ) => {
	const code = String( error?.code ?? '' );
	if ( /number/.test( code ) ) {
		return CardField.NUMBER;
	}
	// `invalid_expiry_*`, `incomplete_expiry` and a refused `expired_card`.
	if ( /expir/.test( code ) ) {
		return CardField.EXPIRY;
	}
	if ( /cvc/.test( code ) ) {
		return CardField.CVC;
	}
	return '';
};

// A single sentence carries no closing period here (Stripe adds one).
const sentence = ( text ) => String( text ?? '' ).replace( /\.\s*$/, '' );

// The text inside Stripe's frames reads the page's own type and colours. A
// frame cannot read a custom property, so the values are resolved on the page.
const styleFrom = ( node ) => {
	const css = window.getComputedStyle( node );
	const cssValue = ( name ) => css.getPropertyValue( name ).trim();
	const primary = cssValue( '--tmc-color-text-primary' );
	return {
		base: {
			color: primary,
			fontFamily: 'Inter, sans-serif',
			fontSize: '16px',
			fontWeight: '400',
			lineHeight: '20px',
			'::placeholder': { color: cssValue( '--tmc-color-text-disabled' ) },
		},
		// A refused value keeps its colour: the field's frame says it.
		invalid: { color: primary },
	};
};

/**
 * Stripe's card number, expiry and security code as three separate fields
 * (Stripe's iframes, so card data never reaches this site), each mounted where
 * its `refs[ field ]` is set: the layout around them is the page's own (Figma
 * "Card Details", `components/CardFields`). Confirm a payment or a setup with
 * `stripe` and `card` (the number field: Stripe reads the other two from it).
 *
 * @param {Object}  args
 * @param {boolean} args.enabled        Whether the fields show.
 * @param {string}  args.publishableKey The Stripe key to load them with.
 * @return {Object} the fields' refs, Stripe, the card, and each field's state.
 */
export const useCardFields = ( { enabled, publishableKey } ) => {
	const [ nodes, setNodes ] = useState( {} );
	const [ stripe, setStripe ] = useState( null );
	const [ card, setCard ] = useState( null );
	const [ fields, setFields ] = useState( {} );
	const [ focused, setFocused ] = useState( '' );
	const [ failed, setFailed ] = useState( false );

	// One ref callback per field for the hook's life: a new one each render
	// would detach and attach the field again on every render.
	const [ refs ] = useState( () =>
		Object.fromEntries(
			FIELDS.map( ( field ) => [
				field,
				( node ) =>
					setNodes( ( current ) =>
						current[ field ] === node
							? current
							: { ...current, [ field ]: node }
					),
			] )
		)
	);

	const mounted = FIELDS.every( ( field ) => nodes[ field ] );

	useEffect( () => {
		if ( ! enabled || ! publishableKey || ! mounted ) {
			return;
		}
		let gone = false;
		const elements = [];
		setFailed( false );
		loadStripe()
			.then( ( Stripe ) => {
				if ( gone ) {
					return;
				}
				const instance = Stripe( publishableKey );
				// No custom font: Stripe's frames fetch it from their own origin,
				// and a site's font file carries no CORS header for them, so the
				// fields read Inter where it is installed, else the system sans.
				const group = instance.elements();
				const style = styleFrom( nodes[ CardField.NUMBER ] );
				FIELDS.forEach( ( field ) => {
					const element = group.create( ELEMENT[ field ].type, {
						...ELEMENT[ field ].options,
						style,
					} );
					element.on( 'change', ( event ) =>
						setFields( ( state ) => ( {
							...state,
							[ field ]: {
								complete: event.complete,
								empty: event.empty,
								error: sentence( event.error?.message ),
							},
						} ) )
					);
					element.on( 'focus', () => setFocused( field ) );
					element.on( 'blur', () =>
						setFocused( ( current ) =>
							current === field ? '' : current
						)
					);
					element.mount( nodes[ field ] );
					elements.push( element );
				} );
				setStripe( instance );
				setCard( elements[ 0 ] );
			} )
			.catch( () => ! gone && setFailed( true ) );

		return () => {
			gone = true;
			elements.forEach( ( element ) => element.destroy() );
			setStripe( null );
			setCard( null );
			setFields( {} );
			setFocused( '' );
		};
		// The nodes are read once all three are set; a new node remounts.
	}, [ enabled, publishableKey, mounted, nodes ] );

	const state = ( field ) => fields[ field ] ?? EMPTY_STATE;

	return {
		refs,
		stripe,
		card,
		ready: Boolean( card ),
		loading: Boolean( enabled && publishableKey && ! card && ! failed ),
		// No key, no fields: said instead of waiting for one forever.
		failed: failed || Boolean( enabled && ! publishableKey ),
		focused,
		complete: FIELDS.every( ( field ) => state( field ).complete ),
		errors: Object.fromEntries(
			FIELDS.map( ( field ) => [ field, state( field ).error ] )
		),
		// A refusal Stripe tied to a field on confirmation: said at that field.
		showError: ( error ) => {
			const field = cardFieldOf( error );
			if ( ! field ) {
				return false;
			}
			setFields( ( current ) => ( {
				...current,
				[ field ]: {
					...( current[ field ] ?? EMPTY_STATE ),
					error: sentence( error.message ),
				},
			} ) );
			return true;
		},
	};
};
