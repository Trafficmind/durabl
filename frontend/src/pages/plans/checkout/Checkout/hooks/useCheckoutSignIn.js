import { useEffect, useState } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { __, _n, sprintf } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';
import { invalidateBindingQueries } from 'lib/bindingQueries';
import { fieldError } from 'lib/fieldError';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import {
	useSendConnectCodeMutation,
	useVerifyConnectCodeMutation,
} from '../../../../settings/components/ConnectAccountDialog/hooks/useConnectionApi';

const EMAIL_INVALID = __( 'Enter a valid email address' );
const CODE_INVALID = __( 'This code is invalid or has expired' );

/** Where the buyer is in signing up: the email, then the emailed code. */
export const SignInStep = {
	EMAIL: 'email',
	CODE: 'code',
	DONE: 'done',
};

// Each step's heading in the checkout's card; translated one by one (see
// frontend/CLAUDE.md → i18n).
const STEP_TITLE = {
	[ SignInStep.EMAIL ]: __( 'Enter your email' ),
	[ SignInStep.CODE ]: __( 'Verify Your Email' ),
};

const STEP_SUBTITLE = {
	[ SignInStep.EMAIL ]: __( 'We’ll sign you in or create an account' ),
	[ SignInStep.CODE ]: __( 'Enter the 6-digit code sent to your email' ),
};

/** A step of the checkout's progress row: done, the current one, or ahead. */
export const ProgressState = {
	DONE: 'done',
	CURRENT: 'current',
	AHEAD: 'ahead',
};

// The checkout's progress row (Figma 13251:128631), its labels translated one
// by one; each step is done once the buyer is past it.
const PROGRESS = [
	{ key: SignInStep.EMAIL, label: __( 'Email' ) },
	{ key: SignInStep.CODE, label: __( 'Verify' ) },
	{ key: SignInStep.DONE, label: __( 'Payment' ) },
];
const ORDER = PROGRESS.map( ( step ) => step.key );

/**
 * The progress row's steps for where the buyer is: those before it done, it
 * the current one, the rest ahead.
 *
 * @param {string} current a `SignInStep`
 * @return {Array} `{ key, label, number, state }[]`
 */
export const progressFor = ( current ) => {
	const at = ORDER.indexOf( current );
	return PROGRESS.map( ( step, index ) => {
		let state = ProgressState.AHEAD;
		if ( index < at ) {
			state = ProgressState.DONE;
		} else if ( index === at ) {
			state = ProgressState.CURRENT;
		}
		return { ...step, number: index + 1, state };
	} );
};

/**
 * Signing up in the checkout (design "Durabl Payment Flow no OAuth"): a site with
 * no connected account starts on its email and "Continue", then the emailed
 * 6-digit code and "Verify" — and, for an account with TOTP 2FA, its
 * authenticator code — while the rest of the form waits disabled. The code is
 * the password-less connect Settings' Connect dialog runs (the same routes and
 * mutations), so a verified code connects the site: the licence and the binding
 * queries are read again, and the checkout goes on as a connected account's.
 * Sending the code accepts the Terms of Service, as the route requires, and
 * names the checkout's country: a new account is billed in its currency, the
 * one the public catalog priced the plans in. Once signed in the address is
 * not shown (the design's payment details have no Email row): the site is
 * connected, and another account is connected from Settings after a
 * disconnect.
 *
 * @param {Object}  props
 * @param {boolean} props.connected    the site has a connected account
 * @param {string}  props.accountEmail the connected account's email, or ''
 * @param {string}  props.country      the checkout's country (ISO code)
 */
export const useCheckoutSignIn = ( { connected, accountEmail, country } ) => {
	// A refused email or code focuses its field.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const qc = useQueryClient();
	const send = useSendConnectCodeMutation();
	const verify = useVerifyConnectCodeMutation();

	// A site connected before the checkout began never signs in here.
	const [ signingUp ] = useState( ! connected );
	const [ step, setStep ] = useState( SignInStep.EMAIL );
	const [ email, setEmail ] = useState( '' );
	const [ code, setCode ] = useState( '' );
	const [ twoFactorRequired, setTwoFactorRequired ] = useState( false );
	const [ twoFactorCode, setTwoFactorCode ] = useState( '' );
	const [ resent, setResent ] = useState( false );
	// Seconds until the panel sends another code to the address: during the
	// cooldown a send answers 200 with the time left and mails nothing.
	const [ resendTimer, setResendTimer ] = useState( 0 );

	useEffect( () => {
		if ( resendTimer <= 0 ) {
			return undefined;
		}
		const timeout = setTimeout( () => {
			setResendTimer( ( left ) => Math.max( 0, left - 1 ) );
		}, 1000 );
		return () => clearTimeout( timeout );
	}, [ resendTimer ] );

	const busy = send.isPending || verify.isPending;
	// Done once the status says connected: until then the account's catalog,
	// prices and payment form are not this site's.
	const current = connected ? SignInStep.DONE : step;

	const sendCode = ( event ) => {
		event?.preventDefault();
		if ( busy ) {
			return;
		}
		send.mutate(
			{ email: email.trim(), terms_accepted: true, country },
			{
				onSuccess: ( answer ) => {
					setResendTimer( answer?.email_timer || 0 );
					setCode( '' );
					setTwoFactorRequired( false );
					setTwoFactorCode( '' );
					setResent( false );
					verify.reset();
					setStep( SignInStep.CODE );
				},
				onError: ( error ) => {
					if ( 'invalid_email' === error?.code ) {
						focusInvalid();
					}
				},
			}
		);
	};

	const resendCode = () => {
		// In the cooldown the panel answers 200 and mails nothing.
		if ( busy || resendTimer > 0 ) {
			return;
		}
		// A new request replaces the last answer: no "sent" beside a failure.
		setResent( false );
		send.mutate(
			{ email: email.trim(), terms_accepted: true, country },
			{
				onSuccess: ( answer ) => {
					setResendTimer( answer?.email_timer || 0 );
					verify.reset();
					setTwoFactorRequired( false );
					setTwoFactorCode( '' );
					setResent( true );
				},
			}
		);
	};

	const verifyCode = ( event ) => {
		event?.preventDefault();
		if ( busy ) {
			return;
		}
		setResent( false );
		verify.mutate(
			{
				email: email.trim(),
				code,
				...( twoFactorRequired
					? { two_factor_code: twoFactorCode }
					: {} ),
			},
			{
				onSuccess: ( answer ) => {
					// The account wants its authenticator code first; the email
					// code stays valid, so the retry sends both.
					if ( answer.two_factor_required ) {
						setTwoFactorRequired( true );
						return;
					}
					// A new connection changes the licence and everything the
					// binding decides (`lib/bindingQueries`), the status among
					// them, which moves this checkout on to the payment.
					qc.invalidateQueries( { queryKey: queryKeys.license() } );
					invalidateBindingQueries( qc );
				},
				onError: ( error ) => {
					// The email code lapsed while the authenticator code was
					// asked for: back to the email code, as after a resend.
					if ( twoFactorRequired && 'invalid_code' === error?.code ) {
						setTwoFactorRequired( false );
						setTwoFactorCode( '' );
					}
					if (
						'invalid_code' === error?.code ||
						'invalid_two_factor_code' === error?.code
					) {
						focusInvalid();
					}
				},
			}
		);
	};

	const editEmail = () => {
		if ( busy ) {
			return;
		}
		send.reset();
		verify.reset();
		setResendTimer( 0 );
		setStep( SignInStep.EMAIL );
	};

	return {
		// The step's form, holding the email or the code fields.
		formRef,
		// Whether this checkout shows the sign-up at all.
		signingUp,
		step: current,
		locked: SignInStep.DONE !== current,
		// The new account is billed in the currency of the country the code was
		// sent with, so the country holds until the code is verified or abandoned.
		countryLocked: SignInStep.CODE === current,
		progress: progressFor( current ),
		title: STEP_TITLE[ current ] ?? null,
		subtitle: STEP_SUBTITLE[ current ] ?? null,
		email: SignInStep.DONE === current ? accountEmail || email : email,
		// An edit clears its field's refusal, as every field's does.
		setEmail: ( value ) => {
			setEmail( value );
			if ( send.error ) {
				send.reset();
			}
		},
		emailError:
			SignInStep.EMAIL === current
				? fieldError( send.error, 'invalid_email', EMAIL_INVALID )
				: null,
		canSend: Boolean( email.trim() ) && ! busy,
		sending: send.isPending,
		sendCode,
		resendCode,
		canResend: 0 === resendTimer && ! busy,
		resendLabel:
			resendTimer > 0
				? sprintf(
						/* translators: %s: seconds until another code can be requested. */
						_n(
							'Resend code in %s second',
							'Resend code in %s seconds',
							resendTimer
						),
						resendTimer
				  )
				: __( 'Resend code' ),
		resentNote: resent ? __( 'We sent a new code to your email' ) : null,
		// A resend that failed, said under the code where it was asked for.
		resendError:
			SignInStep.CODE === current
				? fieldError( send.error, 'invalid_email', EMAIL_INVALID )
				: null,
		setCode: ( value ) => {
			setCode( value );
			if ( verify.error ) {
				verify.reset();
			}
		},
		codeError: twoFactorRequired
			? null
			: fieldError( verify.error, 'invalid_code', CODE_INVALID ),
		twoFactorRequired,
		setTwoFactorCode: ( value ) => {
			setTwoFactorCode( value );
			if ( verify.error ) {
				verify.reset();
			}
		},
		twoFactorError: twoFactorRequired
			? fieldError(
					verify.error,
					'invalid_two_factor_code',
					CODE_INVALID
			  )
			: null,
		verifying: verify.isPending,
		// Never both at once: a resend that lands resets the verification.
		canVerify:
			6 === code.length &&
			( ! twoFactorRequired || 6 === twoFactorCode.length ) &&
			! busy,
		verifyCode,
		editEmail,
		// The code step goes back to the email; the others leave the checkout.
		backToEmail: SignInStep.CODE === current ? editEmail : null,
	};
};
