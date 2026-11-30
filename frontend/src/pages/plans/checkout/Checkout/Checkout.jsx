import classNames from 'classnames';
import { PageCard } from 'components/PageCard';
import { PageHeader } from 'components/PageHeader';
import { Button } from 'components/Button';
import { TextInput } from 'components/TextInput';
import { SearchableSelect } from 'components/SearchableSelect';
import {
	ArrowLeftIcon,
	CheckLucideIcon,
	PlusLucideIcon,
	XIcon,
} from 'assets/icons';
import { __ } from 'lib/i18n';
import visaBadge from 'assets/brand/cards/VisaBadge.svg';
import mastercard from 'assets/brand/cards/Mastercard.svg';
import maestro from 'assets/brand/cards/Maestro.svg';
import { PinInput } from '../../../login-security/components/PinInput';
import { PlansStage } from '../../hooks/usePlans';
import { CardFields } from 'components/CardFields';
import { FieldBubble } from 'components/FieldBubble';
import { CheckoutFeatures } from '../components/CheckoutFeatures';
import { OrderSummary } from '../components/OrderSummary';
import { PaymentMethod } from '../components/PaymentMethod';
import { useCheckout } from './hooks/useCheckout';
import {
	ProgressState,
	SignInStep,
	useCheckoutSignIn,
} from './hooks/useCheckoutSignIn';
import styles from './styles.module.css';

// Back returns to the plans, or from the code to the email step.
const BACK = __( 'Back' );
const BACK_TO_PLANS = __( 'Back to plans' );

// A saved card's logo in its 48×32 box (Figma 13306:128040), by Stripe's
// brand; another brand shows its name alone.
const CARD_LOGO = {
	visa: { src: visaBadge, width: 48, height: 26 },
	mastercard: { src: mastercard, width: 20, height: 12 },
	maestro: { src: maestro, width: 20, height: 12 },
};

/**
 * The checkout (Figma 12065:113207): the step's card — Back, the progress row,
 * the step's heading, the email, then the payment details — over the feature
 * grid, beside the order summary. A site with no connected account signs up
 * here first (`useCheckoutSignIn`): the email and "Continue", then the emailed
 * code and "Verify", while the rest of the form and "Complete purchase" stay
 * disabled and the summary shows the catalog prices with no tax.
 *
 * @param {Object} props see `useCheckout`
 */
export const Checkout = ( props ) => {
	const checkout = useCheckout( props );
	// The code is asked for with the checkout's country: a new account is
	// billed in its currency, the one the plans were priced in.
	const signIn = useCheckoutSignIn( { ...props, country: checkout.country } );
	const { stage } = checkout;
	const { locked } = signIn;

	return (
		<>
			{ checkout.header && (
				<PageHeader
					title={ checkout.header.title }
					subtitle={ checkout.header.subtitle }
					showPeriod={ false }
					showAccount={ false }
				/>
			) }
			<div className={ styles.checkout }>
				<div className={ styles.main }>
					<PageCard
						padding="none"
						rounded
						contentClassName={ styles.step }
					>
						<div className={ styles.backRow }>
							<button
								type="button"
								className={ styles.back }
								onClick={ signIn.backToEmail ?? checkout.back }
								disabled={ checkout.busy || signIn.verifying }
							>
								<ArrowLeftIcon
									width={ 20 }
									height={ 20 }
									strokeWidth={ 1.56 }
									aria-hidden="true"
								/>
								{ signIn.backToEmail || checkout.changing
									? BACK
									: BACK_TO_PLANS }
							</button>
						</div>

						{ /* A change needs no account or payment step. */ }
						{ ! checkout.changing && (
							<Progress steps={ signIn.progress } />
						) }

						<div className={ styles.heading }>
							<h2>{ signIn.title ?? checkout.title }</h2>
							<p>{ signIn.subtitle ?? checkout.subtitle }</p>
						</div>

						{ /* Signed up, the account shows no more: the payment
						     details have no Email row (Figma 12065:113207). */ }
						{ SignInStep.DONE !== signIn.step && (
							<SignIn signIn={ signIn } />
						) }

						{ checkout.review && (
							<PlanChange steps={ checkout.review.steps } />
						) }

						{ PlansStage.PAYMENT === stage && (
							// Figma 12120:116864: the payment form's parts 24px
							// apart. Until the buyer signed up all but the country,
							// which prices the plans, are disabled.
							<div className={ styles.paymentForm }>
								<fieldset
									className={ classNames(
										styles.lockable,
										locked && styles.locked
									) }
									disabled={ locked }
								>
									{ checkout.addOns.length > 0 && (
										<div className={ styles.field }>
											<span className={ styles.label }>
												{ __( 'Add to your plan' ) }{ ' ' }
												<span
													className={
														styles.optional
													}
												>
													{ __( '(optional)' ) }
												</span>
											</span>
											<div className={ styles.addOns }>
												{ checkout.addOns.map(
													( addOn ) => (
														<div
															key={ addOn.key }
															className={
																styles.addOn
															}
														>
															<div
																className={
																	styles.addOnText
																}
															>
																<b>
																	{
																		addOn.name
																	}
																</b>
																<span>
																	{
																		addOn.price
																	}
																</span>
															</div>
															{ /* Pointer or focus on Added offers
											     Remove (Figma 12120:368901). */ }
															<span
																className={
																	styles.addOnAction
																}
																onMouseEnter={ () =>
																	addOn.added &&
																	checkout.hintRemove(
																		addOn.key
																	)
																}
																onMouseLeave={
																	checkout.clearRemoveHint
																}
																onFocus={ () =>
																	addOn.added &&
																	checkout.hintRemove(
																		addOn.key
																	)
																}
																onBlur={
																	checkout.clearRemoveHint
																}
															>
																<Button
																	tone={
																		addOn.removing
																			? 'critical'
																			: 'neutral'
																	}
																	look="outline"
																	icon={
																		<AddOnIcon
																			addOn={
																				addOn
																			}
																		/>
																	}
																	ariaLabel={
																		addOn.ariaLabel
																	}
																	onClick={ () =>
																		checkout.toggleAddOn(
																			addOn.key
																		)
																	}
																	disabled={
																		checkout.busy ||
																		addOn.included
																	}
																>
																	{
																		addOn.action
																	}
																</Button>
															</span>
														</div>
													)
												) }
											</div>
										</div>
									) }

									{ checkout.changing && (
										<ChangeCard checkout={ checkout } />
									) }

									{ checkout.free && (
										<div className={ styles.field }>
											<span className={ styles.label }>
												{ __( 'Payment method' ) }
											</span>
											<p className={ styles.changeNote }>
												{ __(
													'Nothing is due today, so no card is needed.'
												) }
											</p>
										</div>
									) }

									{ ! checkout.changing &&
										! checkout.free && (
											<PaymentMethod
												cardFields={
													checkout.cardFields
												}
												express={ checkout.express }
												methods={ checkout.methods }
												method={ checkout.method }
												onMethod={ checkout.setMethod }
												loading={
													checkout.paymentLoading
												}
												error={ checkout.paymentError }
												notice={ checkout.notice }
												locked={ locked }
											/>
										) }
								</fieldset>

								{ checkout.review?.billing && (
									<div className={ styles.field }>
										<span className={ styles.label }>
											{ __( 'Billing details' ) }
										</span>
										<p className={ styles.billing }>
											{ checkout.review.billing }
										</p>
									</div>
								) }

								{ ! checkout.changing && (
									<div className={ styles.field }>
										<span
											id="durabl-checkout-country"
											className={ styles.label }
										>
											{ __( 'Country' ) }
										</span>
										<SearchableSelect
											size="lg"
											ariaLabelledBy="durabl-checkout-country"
											options={ checkout.countryOptions }
											value={ checkout.country }
											onChange={ checkout.setCountry }
											disabled={
												checkout.busy ||
												signIn.countryLocked
											}
											className={ styles.country }
										/>
										{ checkout.showPostalCode && (
											<div
												className={
													styles.bubbleAnchor
												}
											>
												<TextInput
													size="xl"
													value={
														checkout.postalCode
													}
													onChange={
														checkout.setPostalCode
													}
													onBlur={
														checkout.onPostalBlur
													}
													placeholder={ __(
														'Postal code'
													) }
													ariaLabel={ __(
														'Postal code'
													) }
													invalid={ Boolean(
														checkout.postalError
													) }
													ariaDescribedBy={
														checkout.postalError
															? 'durabl-checkout-postal-error'
															: undefined
													}
													disabled={ checkout.busy }
													notCredential
												/>
												{ checkout.postalError && (
													<FieldBubble
														id="durabl-checkout-postal-error"
														stackNarrow
													>
														{ checkout.postalError }
													</FieldBubble>
												) }
											</div>
										) }
									</div>
								) }

								{ ! checkout.changing && checkout.asksVatId && (
									<fieldset
										className={ classNames(
											styles.lockable,
											locked && styles.locked
										) }
										disabled={ locked }
									>
										{ ! checkout.changing &&
											checkout.asksVatId &&
											checkout.vatOpen && (
												// Figma 12120:368756.
												<div className={ styles.field }>
													<label
														className={
															styles.label
														}
														htmlFor="durabl-checkout-vat"
													>
														{ __( 'VAT ID' ) }
													</label>
													{ /* Figma 12224:119873: refused, the field in
								     red with its bubble beside it. */ }
													<div
														className={
															styles.bubbleAnchor
														}
													>
														<TextInput
															id="durabl-checkout-vat"
															ref={
																checkout.vatRef
															}
															size="xl"
															value={
																checkout.vatId
															}
															onChange={
																checkout.setVatId
															}
															placeholder={
																checkout.vatPlaceholder
															}
															invalid={ Boolean(
																checkout.vatError
															) }
															ariaDescribedBy={
																checkout.vatError
																	? 'durabl-checkout-vat-error'
																	: undefined
															}
															disabled={
																checkout.busy
															}
															notCredential
														/>
														{ checkout.vatError && (
															<FieldBubble
																id="durabl-checkout-vat-error"
																stackNarrow
															>
																{
																	checkout.vatError
																}
															</FieldBubble>
														) }
													</div>
												</div>
											) }
										{ ! checkout.changing &&
											checkout.asksVatId &&
											! checkout.vatOpen && (
												// Figma 12068:117226: a 16px + 4px from the label.
												<button
													type="button"
													className={ styles.vatLink }
													onClick={ checkout.openVat }
												>
													<PlusLucideIcon
														size={ 16 }
														strokeWidth={ 1.92 }
														aria-hidden="true"
													/>
													{ __( 'Add VAT ID' ) }
												</button>
											) }
									</fieldset>
								) }
							</div>
						) }
					</PageCard>
					{ ! checkout.changing && <CheckoutFeatures /> }
				</div>

				<OrderSummary { ...checkout.summary } />
			</div>
		</>
	);
};

/**
 * The sign-up's part of the card: the email and "Continue"; then the address
 * with Edit, the 6-digit code, "Verify" and "Resend code" (and the authenticator
 * code of a 2FA account). Once verified it is gone: the payment details show no
 * Email row (Figma 12065:113207).
 *
 * @param {Object} props
 * @param {Object} props.signIn `useCheckoutSignIn`'s answer
 */
const SignIn = ( { signIn } ) => {
	if ( SignInStep.EMAIL === signIn.step ) {
		return (
			<form
				ref={ signIn.formRef }
				className={ styles.field }
				noValidate
				onSubmit={ signIn.sendCode }
			>
				<label
					className={ styles.label }
					htmlFor="durabl-checkout-email"
				>
					{ __( 'Email address' ) }
				</label>
				<div className={ styles.inline }>
					<div className={ styles.grow }>
						{ /* Its refusal floats under it; Continue stays in
						     sight. */ }
						<div className={ styles.bubbleAnchor }>
							<TextInput
								id="durabl-checkout-email"
								type="email"
								size="xl"
								value={ signIn.email }
								onChange={ signIn.setEmail }
								placeholder="users@durabl.net"
								autoComplete="email"
								invalid={ Boolean( signIn.emailError ) }
								ariaDescribedBy={
									signIn.emailError
										? 'durabl-checkout-email-error'
										: undefined
								}
								disabled={ signIn.sending }
							/>
							{ signIn.emailError && (
								<FieldBubble
									id="durabl-checkout-email-error"
									stack
								>
									{ signIn.emailError }
								</FieldBubble>
							) }
						</div>
					</div>
					<Button
						type="submit"
						size="lg"
						loading={ signIn.sending }
						disabled={ ! signIn.canSend }
					>
						{ __( 'Continue' ) }
					</Button>
				</div>
			</form>
		);
	}

	if ( SignInStep.CODE === signIn.step ) {
		return (
			<form
				ref={ signIn.formRef }
				className={ styles.signIn }
				onSubmit={ signIn.verifyCode }
			>
				<div className={ styles.field }>
					<label
						className={ styles.label }
						htmlFor="durabl-checkout-email"
					>
						{ __( 'Email' ) }
					</label>
					<div className={ styles.emailBox }>
						<TextInput
							id="durabl-checkout-email"
							type="email"
							size="xl"
							value={ signIn.email }
							onChange={ signIn.setEmail }
							disabled
						/>
						<button
							type="button"
							className={ styles.inlineLink }
							onClick={ signIn.editEmail }
							disabled={ signIn.verifying }
						>
							{ __( 'Edit' ) }
						</button>
					</div>
				</div>
				<div className={ styles.field }>
					<span className={ styles.label }>
						{ __( 'Verification code' ) }
					</span>
					<div className={ styles.codeRow }>
						{ /* A refused code is said over the boxes: Resend
						     code sits under them. */ }
						<div className={ styles.codeBoxes }>
							<PinInput
								onChange={ signIn.setCode }
								error={ signIn.codeError }
								errorBubble="above"
								label={ __( 'Verification code' ) }
								disabled={ signIn.verifying }
							/>
						</div>
						{ ! signIn.twoFactorRequired && (
							<Button
								type="submit"
								size="lg"
								loading={ signIn.verifying }
								disabled={ ! signIn.canVerify }
							>
								{ __( 'Verify' ) }
							</Button>
						) }
					</div>
					<div className={ styles.resend }>
						<button
							type="button"
							className={ styles.inlineLink }
							disabled={ ! signIn.canResend }
							onClick={ signIn.resendCode }
						>
							{ signIn.resendLabel }
						</button>
						<span className={ styles.hint } aria-live="polite">
							{ signIn.resentNote }
						</span>
						<span className={ styles.error } aria-live="polite">
							{ signIn.resendError }
						</span>
					</div>
				</div>
				{ signIn.twoFactorRequired && (
					<div className={ styles.field }>
						<span className={ styles.label }>
							{ __( 'Authenticator code' ) }
						</span>
						<div className={ styles.codeRow }>
							<div className={ styles.codeBoxes }>
								<PinInput
									onChange={ signIn.setTwoFactorCode }
									error={ signIn.twoFactorError }
									errorBubble="above"
									label={ __( 'Authenticator code' ) }
									disabled={ signIn.verifying }
								/>
							</div>
							<Button
								type="submit"
								size="lg"
								loading={ signIn.verifying }
								disabled={ ! signIn.canVerify }
							>
								{ __( 'Verify' ) }
							</Button>
						</div>
					</div>
				) }
			</form>
		);
	}

	return null;
};

/**
 * A change's payment method: the subscription's saved card with Change, which
 * opens Stripe's card form in its place (the Payment details step's form, no
 * dialog) with a way back to the saved card. "Change plan" saves a card typed
 * there before it applies the change.
 *
 * @param {Object} props
 * @param {Object} props.checkout `useCheckout`'s answer
 */
const ChangeCard = ( { checkout } ) => {
	const { cardForm } = checkout;
	return (
		<div className={ styles.field }>
			{ /* The card form names its own fields: the label is the saved
			     card's alone. */ }
			{ ! cardForm && (
				<span className={ styles.label }>
					{ __( 'Payment method' ) }
				</span>
			) }
			{ cardForm ? (
				<>
					{ cardForm.loading && (
						<p className={ styles.changeNote }>
							{ __( 'Loading the payment form…' ) }
						</p>
					) }
					<CardFields
						fields={ cardForm.fields }
						idPrefix="durabl-change-card"
					/>
					{ cardForm.error && (
						<p className={ styles.cardError } role="alert">
							{ cardForm.error }
						</p>
					) }
					<button
						type="button"
						className={ styles.inlineLink }
						onClick={ checkout.keepCard }
						disabled={ cardForm.saving }
					>
						{ __( 'Keep current card' ) }
					</button>
				</>
			) : (
				<div className={ styles.savedCard }>
					<span className={ styles.cardFace }>
						{ CARD_LOGO[ checkout.changeCardBrand ] && (
							<span
								className={ styles.cardLogo }
								aria-hidden="true"
							>
								<img
									src={
										CARD_LOGO[ checkout.changeCardBrand ]
											.src
									}
									alt=""
									width={
										CARD_LOGO[ checkout.changeCardBrand ]
											.width
									}
									height={
										CARD_LOGO[ checkout.changeCardBrand ]
											.height
									}
								/>
							</span>
						) }
						<span className={ styles.card }>
							{ checkout.changeCard }
						</span>
					</span>
					<button
						type="button"
						className={ classNames(
							styles.inlineLink,
							styles.cardChange
						) }
						onClick={ checkout.openUpdateCard }
						disabled={ ! checkout.canChangeCard }
						aria-label={ __( 'Change the payment method' ) }
					>
						{ __( 'Change' ) }
					</button>
				</div>
			) }
		</div>
	);
};

/**
 * A change's "Plan change" (Figma 13306:128161): in one bordered box, what
 * ends — its grey dot, the credit for its unused time in green — and what
 * starts, its accent dot, a rule joining the two dots.
 *
 * @param {Object} props
 * @param {Array}  props.steps `{ key, title, amount, note }[]`, `changeReview`'s
 */
const PlanChange = ( { steps } ) => (
	<div className={ styles.field }>
		<span className={ styles.label }>{ __( 'Plan change' ) }</span>
		<ol className={ styles.planChange }>
			{ steps.map( ( step ) => (
				<li
					key={ step.key }
					className={ classNames(
						styles.planStep,
						styles[ step.key ]
					) }
				>
					<span className={ styles.planStepHead }>
						<span className={ styles.planDot } aria-hidden="true" />
						<span className={ styles.planStepTitle }>
							{ step.title }
						</span>
						{ step.amount && (
							<span className={ styles.planCredit }>
								{ step.amount }
							</span>
						) }
					</span>
					{ step.note && (
						<span className={ styles.planNote }>{ step.note }</span>
					) }
				</li>
			) ) }
		</ol>
	</div>
);

/**
 * The progress row (Figma 13251:128631): Account, Verify email and Payment, a
 * done step's green check or the step's number in its 24px disc, a rule
 * between them.
 *
 * @param {Object} props
 * @param {Array}  props.steps `useCheckoutSignIn`'s `progress`
 */
const Progress = ( { steps } ) => (
	<ol className={ styles.progress }>
		{ steps.map( ( step ) => (
			<li
				key={ step.key }
				className={ styles.progressStep }
				aria-current={
					ProgressState.CURRENT === step.state ? 'step' : undefined
				}
			>
				<span
					className={ classNames(
						styles.progressDisc,
						styles[ step.state ]
					) }
					aria-hidden="true"
				>
					{ ProgressState.DONE === step.state ? (
						<CheckLucideIcon size={ 12 } strokeWidth={ 2 } />
					) : (
						step.number
					) }
				</span>
				{ step.label }
			</li>
		) ) }
	</ol>
);

// An add-on button's 16px glyph: + to add, ✓ once added, × while it offers the
// removal.
const AddOnIcon = ( { addOn } ) => {
	if ( addOn.removing ) {
		return <XIcon size={ 16 } strokeWidth={ 2 } aria-hidden="true" />;
	}
	if ( addOn.added || addOn.included ) {
		return <CheckLucideIcon size={ 16 } aria-hidden="true" />;
	}
	return <PlusLucideIcon size={ 16 } aria-hidden="true" />;
};
