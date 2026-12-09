import { __, sprintf } from 'lib/i18n';

import TagInput from 'components/TagInput';
import { DisabledFieldset } from 'components/DisabledFieldset';
import { FieldBubble } from 'components/FieldBubble';
import { Button } from 'components/Button';
import { NumberInput } from 'components/NumberInput';
import { Toggle } from 'components/Toggle';
import { MailIcon } from 'assets/icons';
import { clickableRowProps } from '../../../../../lib/rowClick';
import { useEmailNotifications } from './hooks/useEmailNotifications';
import { NotificationGroup } from './NotificationGroup';
import { PageCard } from 'components/PageCard';
import { PageContainer } from 'components/PageContainer';
import { PageModal } from 'components/PageModal';
import { PinInput } from '../../../../login-security/components/PinInput';
import { DIALOG_CLASS, DialogClose } from '../../../components/DialogClose';
import { SCAN_REPORTS_SECTION_ID } from '../../../sections';

import s from './styles.module.css';

// The message the recipients field points at.
const RECIPIENTS_ERROR_ID = 'tm-en-recipients-error';

const SEND_TEST_LABEL = {
	idle: __( 'Send test email' ),
	sending: __( 'Sending…' ),
};

// The group the scan report step of Getting started lands on.
const SCANNER_GROUP = 'scanner';

/**
 * The Email notifications tab (Figma "Durabl Email Notifications"): who receives
 * the emails and how they are delivered, then one card per group of the event
 * catalogue — alerts for the scanner, the firewall, sign-ins and the site, and
 * the scheduled reports — each event with its own switch and parameters.
 *
 * @param {Object} props
 * @param {Object} [props.scanReports] `{ ref, landed }` — the Vulnerability
 *                                     Scanner card as a landing target
 */
export const EmailNotifications = ( { scanReports } ) => {
	const {
		formRef,
		ready,
		draft,
		groups,
		recipientsRef,
		owner,
		recipientNote,
		fieldErrors,
		alertLimitError,
		alertLimitStatus,
		deliveryDirty,
		setRecipients,
		recipientVerification,
		validateRecipient,
		handleInvalidRecipient,
		clearRecipientsError,
		setAlertLimit,
		restoreEmptyAlertLimit,
		testState,
		testError,
		lastEmails,
		handleSave,
		enterSaves,
		handleSendTest,
	} = useEmailNotifications();

	// Until the settings have actually been read the layout renders the default
	// draft with every control disabled — no swap, so the page doesn't jump on
	// reload. A read that failed stays disabled too: the empty recipient list on
	// screen is not this installation's.

	return (
		<>
			<DisabledFieldset disabled={ ! ready }>
				<PageContainer
					ref={ formRef }
					as="form"
					direction="column"
					onSubmit={ handleSave }
					noValidate
				>
					{ /* Saving is the page's "Unsaved changes" bar's (the form
				     registers with it); Enter in a field submits the same save.
				     Save failures go to the shared mutation error toast, like
				     every other write in the app. */ }

					{ /* The form's default button, which Enter in a field presses:
				     a form with several fields and no submit button is never
				     sent by Enter. Hidden, since the bar is the visible Save;
				     disabled while nothing is left to save. */ }
					<button
						type="submit"
						className={ s.enterSubmit }
						tabIndex={ -1 }
						aria-hidden="true"
						disabled={ ! enterSaves }
					>
						{ __( 'Save' ) }
					</button>

					<div className={ s.topGrid }>
						<PageCard
							className={ s.card }
							contentClassName={ s.cardBody }
							title={ __( 'Recipients' ) }
							subtitle={ __(
								'Email addresses that receive alerts and reports'
							) }
						>
							{ owner && (
								<div
									className={ s.ownerChip }
									title={ owner.email || undefined }
								>
									<span className={ s.ownerChipLabel }>
										{ __( 'Trafficmind account' ) }
									</span>
									{ owner.email && (
										<span>{ owner.email }</span>
									) }
								</div>
							) }
							<div
								className={ s.recipientsField }
								ref={ recipientsRef }
							>
								<TagInput
									variant="silver"
									value={ draft.recipients }
									onChange={ setRecipients }
									disabled={
										recipientVerification.sending ||
										recipientVerification.verifying
									}
									validate={ validateRecipient }
									onInvalid={ handleInvalidRecipient }
									onInputChange={ clearRecipientsError }
									tagNote={ recipientNote }
									placeholder={ __(
										'Enter an email address'
									) }
									ariaInvalid={ Boolean(
										fieldErrors.recipients
									) }
									ariaDescribedBy={
										fieldErrors.recipients
											? RECIPIENTS_ERROR_ID
											: undefined
									}
								/>
								{ fieldErrors.recipients && (
									// Under the field, floating over the card's
									// footer: beside it is the Delivery card.
									<FieldBubble
										id={ RECIPIENTS_ERROR_ID }
										stack
									>
										{ fieldErrors.recipients }
									</FieldBubble>
								) }
							</div>
							<div className={ s.footer }>
								<Button
									variant="secondary"
									size="lg"
									icon={
										<MailIcon
											size={ 20 }
											strokeWidth={ 1.5 }
										/>
									}
									onClick={ handleSendTest }
									disabled={
										testState === 'sending' || deliveryDirty
									}
									title={
										deliveryDirty
											? __(
													'Save changes first — the test is sent to the saved recipients'
											  )
											: undefined
									}
								>
									{
										SEND_TEST_LABEL[
											'sending' === testState
												? 'sending'
												: 'idle'
										]
									}
								</Button>
								{ testState === 'sent' && (
									<span className={ s.testOk }>
										{ __( 'Test email sent' ) }
									</span>
								) }
								{ testState === 'failed' && (
									<span className={ s.testError }>
										{ testError }
									</span>
								) }
								{ testState !== 'sent' &&
									testState !== 'failed' &&
									lastEmails.map( ( line ) => (
										<span
											key={ line }
											className={ s.lastEmail }
										>
											{ line }
										</span>
									) ) }
							</div>
						</PageCard>

						<PageCard
							className={ s.card }
							contentClassName={ s.cardBody }
							title={ __( 'Delivery' ) }
							subtitle={ __( 'How Durabl sends email' ) }
						>
							<div className={ s.deliveryRow }>
								<div className={ s.field }>
									{ /* Named by `ariaLabel`, not by a <label> linked
									to an id: with the id and the linked label,
									LastPass took the field for a username and
									wrote the saved login into it. */ }
									<span className={ s.fieldLabel }>
										{ __( 'Alert limit' ) }
									</span>
									<div className={ s.limitField }>
										<NumberInput
											ariaLabel={ __( 'Alert limit' ) }
											size="lg"
											className={ s.limitInput }
											value={ draft.alert_limit.per_hour }
											min={ 1 }
											onChange={ ( per_hour ) =>
												setAlertLimit( { per_hour } )
											}
											onBlur={ restoreEmptyAlertLimit }
											invalid={ Boolean(
												alertLimitError
											) }
											ariaDescribedBy={
												alertLimitError
													? 'tm-en-alert-limit-error'
													: undefined
											}
										/>
										<span className={ s.limitUnit }>
											{ __(
												'per hour for each alert type'
											) }
										</span>
									</div>
									{ alertLimitError && (
										<span
											id="tm-en-alert-limit-error"
											className={ s.fieldError }
											role="alert"
										>
											{ alertLimitError }
										</span>
									) }
									{ alertLimitStatus && (
										<span className={ s.lastEmail }>
											{ alertLimitStatus }
										</span>
									) }
								</div>
								<div
									className={ s.toggleRow }
									{ ...clickableRowProps(
										ready &&
											( () =>
												setAlertLimit( {
													enabled:
														! draft.alert_limit
															.enabled,
												} ) )
									) }
								>
									<span>{ __( 'Enable alert limit' ) }</span>
									<Toggle
										active={ draft.alert_limit.enabled }
										onClick={ () =>
											setAlertLimit( {
												enabled:
													! draft.alert_limit.enabled,
											} )
										}
										label={ __( 'Enable alert limit' ) }
									/>
								</div>
							</div>
						</PageCard>
					</div>

					{ groups.map( ( group ) => (
						<NotificationGroup
							key={ group.id }
							group={ group }
							ready={ ready }
							anchor={
								SCANNER_GROUP === group.id
									? SCAN_REPORTS_SECTION_ID
									: undefined
							}
							landing={
								SCANNER_GROUP === group.id
									? scanReports
									: undefined
							}
						/>
					) ) }
				</PageContainer>
			</DisabledFieldset>

			<PageModal
				open={ recipientVerification.open }
				onClose={ recipientVerification.close }
				width="min(532px, 92vw)"
				className={ DIALOG_CLASS }
				title={ __( 'Verify email address' ) }
				asForm
				onSubmit={ recipientVerification.verify }
				footer={
					<>
						<Button
							variant="secondary"
							size="lg"
							onClick={ recipientVerification.close }
							disabled={
								recipientVerification.sending ||
								recipientVerification.verifying
							}
						>
							{ __( 'Cancel' ) }
						</Button>
						<Button
							size="lg"
							type="submit"
							loading={ recipientVerification.verifying }
							disabled={ ! recipientVerification.canVerify }
						>
							{ __( 'Verify email' ) }
						</Button>
					</>
				}
			>
				<DialogClose
					onClose={ recipientVerification.close }
					disabled={
						recipientVerification.sending ||
						recipientVerification.verifying
					}
				/>
				<p className={ s.verificationText }>
					{ sprintf(
						/* translators: %s: the email address the code was sent to. */
						__(
							'We sent a 6-digit code to %s. Enter it to add this address to the recipients'
						),
						recipientVerification.email
					) }
				</p>
				<div className={ s.verificationField }>
					<PinInput
						key={ recipientVerification.resetKey }
						onChange={ recipientVerification.setCode }
						error={ recipientVerification.codeError }
						errorBubble="above"
						label={ __( 'Verification code' ) }
						disabled={
							recipientVerification.sending ||
							recipientVerification.verifying
						}
					/>
					<div className={ s.verificationMeta }>
						<span>{ recipientVerification.expiryText }</span>
						<Button
							variant="link"
							size="sm"
							loading={ recipientVerification.sending }
							disabled={ ! recipientVerification.canResend }
							onClick={ recipientVerification.resend }
						>
							{ recipientVerification.resendLabel }
						</Button>
					</div>
					<span className={ s.verificationNote } aria-live="polite">
						{ recipientVerification.resentNote }
					</span>
				</div>
			</PageModal>
		</>
	);
};
