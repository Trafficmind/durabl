import { __, sprintf } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';
import { Button } from 'components/Button';
import { FieldBubble } from 'components/FieldBubble';
import { PageModal } from 'components/PageModal';
import { TextInput } from 'components/TextInput';
import { DIALOG_CLASS, DialogClose } from '../../../components/DialogClose';
import { SubscriptionList } from './SubscriptionList';
import { SubscriptionDialogs } from './hooks/useSubscriptionCard';
import styles from './styles.module.css';

const NARROW = 'min(532px, 92vw)';
const WIDE = 'min(1156px, 92vw)';

const KEY_LABEL = {
	idle: __( 'Activate' ),
	pending: __( 'Activating…' ),
};

const DEACTIVATE_LABEL = {
	idle: __( 'Deactivate' ),
	pending: __( 'Deactivating…' ),
};

const CANCEL_LABEL = {
	idle: __( 'Cancel subscription' ),
	pending: __( 'Canceling…' ),
};

// What cancelling leaves, with the date the plan stays on until when it is
// known. A lookup rather than a ternary, so both strings reach the catalogue.
const CANCEL_TEXT = {
	dated: ( date ) =>
		sprintf(
			/* translators: %s: a date, e.g. "12 Oct 2027" */
			__(
				'The subscription will not renew. The sites using it stay protected until %s, then the plan ends'
			),
			date
		),
	undated: () =>
		__(
			'The subscription will not renew. The sites using it stay protected until the end of the current billing period, then the plan ends'
		),
};

const CANCEL_RESUME = __( 'You can resume it from this card until then' );

// An overdue subscription (`canCancelNow()`) ends at once.
const CANCEL_NOW = __(
	'Cancelling ends the subscription now and stops further payment attempts'
);
const CANCEL_NOW_EFFECT = __( 'Paid features stop on the sites using it' );

// The dialog's text: an overdue subscription ends now, any other one at the
// date it stays on until. Built from strings translated above, chosen by key.
const cancelText = ( card ) =>
	card.cancelEndsNow
		? joinSentences( CANCEL_NOW, CANCEL_NOW_EFFECT )
		: joinSentences(
				CANCEL_TEXT[ card.cancelEndsAt ? 'dated' : 'undated' ](
					card.cancelEndsAt
				),
				CANCEL_RESUME
		  );

const state = ( pending ) => ( pending ? 'pending' : 'idle' );

/**
 * The Subscription card's dialogs (Settings design): Switch subscription — the
 * account's plans, the current one marked Active — Cancel subscription, with
 * the date the plan lasts until, Deactivate on this site, and the licence key,
 * which shows a refused key under its field.
 *
 * @param {Object} props
 * @param {Object} props.card what `useSubscriptionCard` returns
 */
export const SubscriptionDialogsView = ( { card } ) => (
	<>
		<PageModal
			open={ SubscriptionDialogs.SWITCH === card.dialog }
			onClose={ card.close }
			width={ WIDE }
			className={ styles.switchDialog }
			title={ __( 'Switch subscription' ) }
			footerAlign={ card.heldElsewhere ? 'end' : 'space-between' }
			footer={
				<>
					{ ! card.heldElsewhere && (
						<button
							type="button"
							className={ styles.buyLink }
							onClick={ card.buy }
						>
							{ __( 'Select a plan' ) }
						</button>
					) }
					<span className={ styles.footerActions }>
						<Button
							variant="secondary"
							onClick={ card.close }
							disabled={ card.assigning }
						>
							{ __( 'Cancel' ) }
						</Button>
						<Button
							onClick={ card.activateSelected }
							disabled={ ! card.canActivateSelected }
							loading={ card.assigning }
						>
							{ __( 'Use on this site' ) }
						</Button>
					</span>
				</>
			}
		>
			<div className={ styles.dialogList }>
				<SubscriptionList
					name="tm-settings-switch-subscription"
					rows={ card.subscriptions }
					selectedId={ card.selectedId }
					onSelect={ card.select }
					disabled={ card.busy }
				/>
			</div>
		</PageModal>

		<PageModal
			open={ SubscriptionDialogs.DEACTIVATE === card.dialog }
			onClose={ card.close }
			width={ NARROW }
			className={ DIALOG_CLASS }
			title={ __( 'Deactivate on this site?' ) }
			submitLabel={ DEACTIVATE_LABEL[ state( card.deactivating ) ] }
			submitVariant="danger"
			buttonSize="lg"
			onSubmit={ card.deactivate }
			busy={ card.deactivating }
		>
			<DialogClose
				onClose={ card.close }
				disabled={ card.deactivating }
			/>
			<p className={ styles.dialogText }>
				{ __(
					'Trafficmind protection stops on this site and its seat on the plan becomes available again'
				) }
			</p>
		</PageModal>

		<PageModal
			open={ SubscriptionDialogs.CANCEL === card.dialog }
			onClose={ card.close }
			width={ NARROW }
			className={ DIALOG_CLASS }
			title={ __( 'Cancel subscription?' ) }
			submitLabel={ CANCEL_LABEL[ state( card.cancelling ) ] }
			cancelLabel={ __( 'Keep subscription' ) }
			submitVariant="danger"
			buttonSize="lg"
			onSubmit={ card.confirmCancel }
			busy={ card.cancelling }
		>
			<DialogClose onClose={ card.close } disabled={ card.cancelling } />
			<p className={ styles.dialogText }>{ cancelText( card ) }</p>
		</PageModal>

		<PageModal
			open={ SubscriptionDialogs.LICENSE_KEY === card.dialog }
			onClose={ card.close }
			width={ NARROW }
			className={ DIALOG_CLASS }
			title={ __( 'Enter license key' ) }
			asForm
			submitLabel={ KEY_LABEL[ state( card.activatingKey ) ] }
			buttonSize="lg"
			onSubmit={ card.activateKey }
			submitDisabled={ ! card.licenseKey.trim() }
			busy={ card.activatingKey }
		>
			<DialogClose
				onClose={ card.close }
				disabled={ card.activatingKey }
			/>
			<div ref={ card.keyFieldRef } className={ styles.field }>
				<label
					htmlFor="tm-settings-license-key"
					className={ styles.fieldLabel }
				>
					{ __( 'License key' ) }
				</label>
				{ /* A refusal is said over the field: it ends the dialog, and
				     under it the bubble would cover Activate. */ }
				<div className={ styles.keyInput }>
					<TextInput
						id="tm-settings-license-key"
						size="xl"
						value={ card.licenseKey }
						onChange={ card.setLicenseKey }
						placeholder="XXXX-XXXX-XXXX-XXXX"
						disabled={ card.activatingKey }
						invalid={ Boolean( card.keyError ) }
						ariaDescribedBy={
							card.keyError
								? 'tm-settings-license-key-error'
								: undefined
						}
						notCredential
					/>
					{ card.keyError && (
						<FieldBubble id="tm-settings-license-key-error" above>
							{ card.keyError }
						</FieldBubble>
					) }
				</div>
			</div>
		</PageModal>
	</>
);
