import { useRef, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { vettedErrorMessage } from 'lib/apiError';
import { useCardFields } from 'hooks/useCardFields';
import { cardLabel } from '../../../../../../lib/paymentCard';
import {
	useCompleteCardChangeMutation,
	useStartCardChangeMutation,
} from 'hooks/useLicense';

const FAILED = __( 'Could not update the card. Please try again.' );
const FORM_FAILED = __(
	'The card form could not be loaded. Please try again.'
);

// Stripe's word on the overdue payment → what the dialog says of it.
const OVERDUE_OUTCOME = {
	succeeded: 'paid',
	processing: 'processing',
};

/**
 * What became of the overdue invoice once the bank asked to confirm its
 * payment with the new card (3-D Secure): Stripe's word on the payment intent.
 *
 * @param {Object} stripe       Stripe.js.
 * @param {string} clientSecret The invoice payment's client secret.
 * @param {string} card         The new card's payment method.
 * @return {Promise<string>} `paid`, `processing` while the bank still holds it (it may yet fail), or `unconfirmed` when the bank or the buyer did not confirm it.
 */
const confirmOverdue = async ( stripe, clientSecret, card ) => {
	const { paymentIntent, error } =
		await stripe.retrievePaymentIntent( clientSecret );
	if ( error || ! paymentIntent ) {
		return 'unconfirmed';
	}
	let answer = { paymentIntent };
	if ( 'requires_action' === paymentIntent.status ) {
		answer = await stripe.handleNextAction( { clientSecret } );
	} else if (
		[ 'requires_payment_method', 'requires_confirmation' ].includes(
			paymentIntent.status
		)
	) {
		answer = await stripe.confirmCardPayment(
			clientSecret,
			card ? { payment_method: card } : {}
		);
	}
	if ( answer.error ) {
		return 'unconfirmed';
	}
	return OVERDUE_OUTCOME[ answer.paymentIntent?.status ] ?? 'unconfirmed';
};

/**
 * The Update card dialog: the panel opens a card change (a SetupIntent),
 * Stripe's separate card fields (`useCardFields`) save the card in the page —
 * 3-D Secure in Stripe's own frame —
 * and the panel makes it the subscription's card. An overdue invoice whose
 * payment with the new card needs the bank's confirmation is confirmed here
 * too; its client secret is used once and never kept. `openDialog( uuid )`
 * picks the subscription.
 */
export const useUpdateCard = () => {
	const [ subscriptionUuid, setSubscriptionUuid ] = useState( null );
	const start = useStartCardChangeMutation();
	const complete = useCompleteCardChangeMutation();
	const [ open, setOpen ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ result, setResult ] = useState( null );
	// A card Stripe confirmed: a retry after a failed completion only completes
	// it again, since Stripe refuses a second confirmation.
	const confirmed = useRef( '' );
	// The payment method that card became, for an overdue payment to use.
	const card = useRef( '' );

	const session = start.data;

	// Loaded once the panel opened the card change: its answer names the key.
	const fields = useCardFields( {
		enabled: open && Boolean( session?.client_secret ),
		publishableKey: session?.publishable_key,
	} );

	const openDialog = ( uuid ) => {
		if ( ! uuid ) {
			return;
		}
		setSubscriptionUuid( uuid );
		confirmed.current = '';
		card.current = '';
		setError( '' );
		setResult( null );
		setOpen( true );
		start.mutate(
			{ subscription_uuid: uuid },
			{ onError: ( e ) => setError( vettedErrorMessage( e ) || FAILED ) }
		);
	};

	const close = () => {
		if ( ! saving ) {
			setOpen( false );
			start.reset();
		}
	};

	// Answers the saved card (`{ card }`), or false: the Plans change checkout
	// saves it before applying the change and names it on the receipt.
	const save = async () => {
		if (
			! fields.ready ||
			( ! fields.complete && ! confirmed.current ) ||
			saving
		) {
			return false;
		}
		setSaving( true );
		setError( '' );
		try {
			if ( ! confirmed.current ) {
				const { error: refused, setupIntent } =
					await fields.stripe.confirmCardSetup(
						session.client_secret,
						{ payment_method: { card: fields.card } }
					);
				if ( refused ) {
					// A refusal about one field is said at that field.
					if ( ! fields.showError( refused ) ) {
						setError( refused.message || FAILED );
					}
					return false;
				}
				confirmed.current = setupIntent.id;
				card.current =
					'string' === typeof setupIntent.payment_method
						? setupIntent.payment_method
						: setupIntent.payment_method?.id ?? '';
			}
			const { overdue_client_secret: overdueSecret, ...answer } =
				await complete.mutateAsync( {
					subscription_uuid: subscriptionUuid,
					setup_intent_id: confirmed.current,
				} );
			if ( 'requires_action' === answer.overdue && overdueSecret ) {
				answer.overdue = await confirmOverdue(
					fields.stripe,
					overdueSecret,
					card.current
				);
			}
			setResult( answer );
			return {
				card: cardLabel( answer.card_brand, answer.card_last4 ),
			};
		} catch ( e ) {
			setError( vettedErrorMessage( e ) || FAILED );
			return false;
		} finally {
			setSaving( false );
		}
	};

	return {
		open,
		openDialog,
		close,
		save,
		fields,
		loading:
			start.isPending ||
			( Boolean( session ) &&
				! fields.ready &&
				! fields.failed &&
				! error ),
		ready:
			fields.ready && ( fields.complete || Boolean( confirmed.current ) ),
		saving,
		// No key in the panel's answer, or Stripe.js did not load.
		error: error || ( session && fields.failed ? FORM_FAILED : '' ),
		current: cardLabel( session?.card_brand, session?.card_last4 ),
		// After the save: the new card, and whether an overdue invoice was paid.
		saved: result
			? {
					card: cardLabel( result.card_brand, result.card_last4 ),
					overdue: result.overdue || '',
			  }
			: null,
	};
};
