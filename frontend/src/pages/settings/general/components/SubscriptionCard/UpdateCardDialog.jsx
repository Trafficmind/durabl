import { __, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import { CardFields } from 'components/CardFields';
import { Note } from 'components/Note';
import { PageModal } from 'components/PageModal';
import { DIALOG_CLASS, DialogClose } from '../../../components/DialogClose';
import styles from './styles.module.css';

const NARROW = 'min(532px, 92vw)';

const SAVE_LABEL = {
	idle: __( 'Save card' ),
	pending: __( 'Saving…' ),
};

// What became of an overdue invoice the new card was charged for.
const OVERDUE_NOTE = {
	paid: {
		tone: 'success',
		text: __( 'The overdue payment was taken from this card.' ),
	},
	failed: {
		tone: 'caution',
		text: __(
			'The overdue payment was declined. Stripe will try this card again.'
		),
	},
	// The bank confirmed it but still processes it: not paid yet, and it may
	// yet fail.
	processing: {
		tone: 'info',
		text: __(
			'Your bank is still processing the overdue payment with this card.'
		),
	},
	// The bank asked to confirm the payment, and it was not confirmed.
	unconfirmed: {
		tone: 'caution',
		text: __(
			'Your bank did not confirm the overdue payment. Stripe will try this card again.'
		),
	},
};

/**
 * Update card (Settings, the plan's menu; the Plans change checkout shows the
 * same form in place, through `useUpdateCard`): the card
 * the subscription is paid with now, Stripe's separate card fields in the page
 * (`components/CardFields`), and after
 * the save the new card.
 *
 * @param {Object} props
 * @param {Object} props.update what `useUpdateCard` returns
 */
export const UpdateCardDialog = ( { update } ) => {
	const overdue = OVERDUE_NOTE[ update.saved?.overdue ];

	if ( update.saved ) {
		return (
			<PageModal
				open={ update.open }
				onClose={ update.close }
				width={ NARROW }
				className={ DIALOG_CLASS }
				title={ __( 'Card updated' ) }
				buttonSize="lg"
				footer={
					<Button size="lg" onClick={ update.close }>
						{ __( 'Done' ) }
					</Button>
				}
			>
				<DialogClose onClose={ update.close } />
				<p className={ styles.dialogText }>
					{ sprintf(
						/* translators: %s: the card, e.g. "Visa •••• 4242" */
						__( 'The subscription is now paid with %s.' ),
						update.saved.card
					) }
				</p>
				{ overdue && (
					<Note tone={ overdue.tone } fill>
						{ overdue.text }
					</Note>
				) }
			</PageModal>
		);
	}

	return (
		<PageModal
			open={ update.open }
			onClose={ update.close }
			width={ NARROW }
			className={ DIALOG_CLASS }
			title={ __( 'Update card' ) }
			submitLabel={ SAVE_LABEL[ update.saving ? 'pending' : 'idle' ] }
			buttonSize="lg"
			onSubmit={ update.save }
			submitDisabled={ ! update.ready }
			busy={ update.saving }
		>
			<DialogClose onClose={ update.close } disabled={ update.saving } />
			{ update.current && (
				<p className={ styles.dialogText }>
					{ sprintf(
						/* translators: %s: the card, e.g. "Visa •••• 4242" */
						__( 'Current card: %s' ),
						update.current
					) }
				</p>
			) }
			{ update.loading && (
				<p className={ styles.fieldHint }>{ __( 'Loading…' ) }</p>
			) }
			<CardFields
				fields={ update.fields }
				idPrefix="durabl-update-card"
			/>
			<span className={ styles.fieldError } aria-live="polite">
				{ update.error }
			</span>
		</PageModal>
	);
};
