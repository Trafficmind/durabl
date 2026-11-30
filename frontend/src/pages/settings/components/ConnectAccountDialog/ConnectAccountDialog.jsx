import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import { FieldBubble } from 'components/FieldBubble';
import { TextInput } from 'components/TextInput';
import { PageModal } from 'components/PageModal';
import { PinInput } from '../../../login-security/components/PinInput';
import { DIALOG_CLASS, DialogClose } from '../DialogClose';
import styles from './styles.module.css';

const STEP = {
	EMAIL: 'email',
	CODE: 'code',
};

/**
 * "Connect Trafficmind account" (Settings design: Connect account board). Pure
 * render: the page owns it through `useConnectAccount`, whose return is passed
 * as `connect`. The whole password-less flow happens inline — email address,
 * the emailed 6-digit code, then the account's authenticator code when it
 * asks — and the dialog closes itself on success.
 *
 * @param {Object} props
 * @param {Object} props.connect `useConnectAccount`'s return
 */
export const ConnectAccountDialog = ( { connect } ) => {
	const busy = connect.sending || connect.verifying;

	return (
		<PageModal
			open={ connect.open }
			onClose={ connect.close }
			width="min(532px, 92vw)"
			className={ DIALOG_CLASS }
			title={ __( 'Connect Trafficmind account' ) }
			asForm
			onSubmit={
				STEP.EMAIL === connect.step
					? connect.sendCode
					: connect.verifyCode
			}
			footer={
				<>
					<Button
						variant="secondary"
						size="lg"
						onClick={ connect.close }
						disabled={ busy }
					>
						{ __( 'Cancel' ) }
					</Button>
					{ STEP.EMAIL === connect.step ? (
						<Button
							size="lg"
							type="submit"
							loading={ connect.sending }
							disabled={ ! connect.email.trim() }
						>
							{ __( 'Send code' ) }
						</Button>
					) : (
						<Button
							size="lg"
							type="submit"
							loading={ connect.verifying }
							disabled={ ! connect.canVerify }
						>
							{ __( 'Verify' ) }
						</Button>
					) }
				</>
			}
		>
			<DialogClose onClose={ connect.close } disabled={ busy } />
			<div ref={ connect.formRef } className={ styles.steps }>
				{ STEP.EMAIL === connect.step && (
					<>
						<p className={ styles.text }>
							{ __(
								'Sign in to link this WordPress site to your Trafficmind account. New users can create an account in the same window'
							) }
						</p>
						<div className={ styles.field }>
							<label
								className={ styles.label }
								htmlFor="durabl-connect-email"
							>
								{ __( 'Email' ) }
							</label>
							{ /* Its refusal floats under it, over the terms;
							     Send code stays in sight. */ }
							<div className={ styles.input }>
								<TextInput
									id="durabl-connect-email"
									type="email"
									size="xl"
									value={ connect.email }
									onChange={ connect.setEmail }
									placeholder={ __( 'Email' ) }
									autoComplete="email"
									invalid={ Boolean( connect.emailError ) }
									ariaDescribedBy={
										connect.emailError
											? 'durabl-connect-email-error'
											: undefined
									}
									disabled={ connect.sending }
								/>
								{ connect.emailError && (
									<FieldBubble
										id="durabl-connect-email-error"
										stack
									>
										{ connect.emailError }
									</FieldBubble>
								) }
							</div>
							<p className={ styles.terms }>
								{ createInterpolateElement(
									__(
										'By continuing, you agree to the <terms>Terms of Service</terms> and <privacy>Privacy Policy</privacy>'
									),
									{
										terms: (
											// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text is interpolated.
											<a
												href={ connect.termsUrl }
												target="_blank"
												rel="noopener noreferrer"
											/>
										),
										privacy: (
											// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text is interpolated.
											<a
												href={ connect.privacyUrl }
												target="_blank"
												rel="noopener noreferrer"
											/>
										),
									}
								) }
							</p>
						</div>
					</>
				) }

				{ STEP.CODE === connect.step && (
					<>
						<p className={ styles.text }>
							{ sprintf(
								/* translators: %s: the email address the code was sent to. */
								__( 'Enter the 6-digit code we sent to %s.' ),
								connect.email
							) }
						</p>
						<div className={ styles.field }>
							<span className={ styles.label }>
								{ __( 'Email' ) }
							</span>
							<div className={ styles.readonly }>
								<span className={ styles.readonlyValue }>
									{ connect.email }
								</span>
								<Button
									variant="link"
									size="sm"
									onClick={ connect.editEmail }
									disabled={ busy }
								>
									{ __( 'Edit' ) }
								</Button>
							</div>
						</div>
						<div className={ styles.field }>
							<span className={ styles.label }>
								{ __( 'Verification code' ) }
							</span>
							{ /* A refused code is said over the boxes: Resend
							     code sits under them. */ }
							<PinInput
								onChange={ connect.setCode }
								error={ connect.codeError }
								errorBubble="above"
								label={ __( 'Verification code' ) }
								disabled={
									connect.verifying ||
									connect.twoFactorRequired
								}
							/>
							{ connect.twoFactorRequired && (
								<>
									<span className={ styles.label }>
										{ __( 'Authenticator code' ) }
									</span>
									<span className={ styles.note }>
										{ __(
											'Enter the 6-digit code from your authenticator app'
										) }
									</span>
									<PinInput
										onChange={ connect.setTwoFactorCode }
										error={ connect.twoFactorError }
										errorBubble="above"
										label={ __( 'Authenticator code' ) }
										disabled={ connect.verifying }
									/>
								</>
							) }
							<Button
								variant="link"
								size="sm"
								className={ styles.resend }
								loading={ connect.sending }
								disabled={ ! connect.canResend }
								onClick={ connect.resendCode }
							>
								{ connect.resendLabel }
							</Button>
							<span className={ styles.note } aria-live="polite">
								{ connect.resentNote }
							</span>
							<span className={ styles.error } aria-live="polite">
								{ connect.resendError }
							</span>
						</div>
					</>
				) }
			</div>
		</PageModal>
	);
};
