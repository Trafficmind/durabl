import { useEffect, useState } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { __, _n, sprintf } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';
import { PRIVACY_URL, TERMS_URL } from 'lib/durablSite';
import { invalidateBindingQueries } from 'lib/bindingQueries';
import { useToast } from 'components/Toast';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { useLicenseQuery, useSubscriptionsQuery } from 'hooks/useLicense';
import {
	connectionRecoveryUrl,
	isConnected,
	hasDomainConflict,
	isCopy,
	needsReconnect,
	ownsConnection,
} from 'lib/installationState';
import { fieldError } from 'lib/fieldError';
import { eventEnabled } from 'lib/notificationDelivery';
import { reportsAfterDisconnect } from '../reportDelivery';
import { useNotificationSettingsQuery } from '../../../hooks/useNotificationSettingsQuery';
import {
	useRevokeConnectionMutation,
	useSendConnectCodeMutation,
	useVerifyConnectCodeMutation,
} from './useConnectionApi';

const PASSIVE = { enabled: false };

// The Disconnect dialog's reads serve its note alone: a failed one only drops
// the note, so it stays off the page banner.
const NOTE_META = { skipErrorBanner: true };

const EMAIL_INVALID = __( 'Enter a valid email address' );
const CODE_INVALID = __( 'This code is invalid or has expired' );

const CONNECT_STEP = {
	EMAIL: 'email',
	CODE: 'code',
};

/**
 * Connecting the Trafficmind account on Settings (Settings design: Connect
 * account board): the one dialog both the activation banner's "Connect account →"
 * and the header's "Trafficmind Account" open. The dialog owns the whole
 * password-less flow inline — email address, the emailed 6-digit code, and the
 * authenticator code for a TOTP 2FA account — and closes on success, having
 * invalidated the licence and the binding queries. While a connection is
 * healthy the header's account block opens the Disconnect confirmation instead
 * (`TrafficmindService::revoke()`), which names everything disconnecting turns
 * off; so does a domain conflict, where reconnecting under the same token
 * changes nothing (`hasDomainConflict()`). While it needs a reconnect
 * otherwise the block opens Connect, since connecting again is the fix
 * (`openAccount`).
 */
/**
 * Whether the Disconnect dialog says that disconnecting does not cancel the
 * subscription and to cancel it from the Subscription card first: only while
 * the subscription is live, renews (no scheduled end in the account view), is
 * the account's own and the connection is usable — otherwise the sentence is
 * false, or points to a card with no Cancel.
 *
 * @param {Object}   root0
 * @param {Object}   [root0.license]        the licence state.
 * @param {Object}   [root0.status]         `installationStatus`.
 * @param {Object[]} [root0.activeLicenses] the account view's bindings, as read.
 * @return {boolean} Whether the cancel note is shown.
 */
export const cancelNoteApplies = ( { license, status, activeLicenses } ) => {
	const current = ( activeLicenses ?? [] ).find(
		( entry ) => true === entry?.is_current_site
	);
	return (
		true === license?.subscription?.is_live &&
		true !== license?.held_by_another_account &&
		! needsReconnect( { status, license } ) &&
		true !== current?.cancel_at_period_end
	);
};

export const useConnectAccount = () => {
	// A refused email or code focuses its field.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const toast = useToast();
	const qc = useQueryClient();
	// Passive: the page's own reads keep these keys current.
	const status = useInstallationStatusQuery( PASSIVE );
	const license = useLicenseQuery( PASSIVE );
	// The account view the Subscription card already read, from the cache only:
	// whether this site's subscription is set to end (`cancel_at_period_end`).
	const accountView = useSubscriptionsQuery( { enabled: false } );
	const [ open, setOpen ] = useState( false );
	const [ confirmingDisconnect, setConfirmingDisconnect ] = useState( false );
	const revokeMutation = useRevokeConnectionMutation();
	const send = useSendConnectCodeMutation();
	const verify = useVerifyConnectCodeMutation();

	// The connect flow's own state, reset every time the dialog opens.
	const [ step, setStep ] = useState( CONNECT_STEP.EMAIL );
	const [ email, setEmail ] = useState( '' );
	const [ code, setCode ] = useState( '' );
	const [ twoFactorRequired, setTwoFactorRequired ] = useState( false );
	const [ twoFactorCode, setTwoFactorCode ] = useState( '' );
	const [ resent, setResent ] = useState( false );
	const [ resendTimer, setResendTimer ] = useState( 0 );

	useEffect( () => {
		if ( resendTimer <= 0 ) {
			return undefined;
		}
		const timeout = setTimeout( () => {
			setResendTimer( ( current ) => Math.max( 0, current - 1 ) );
		}, 1000 );
		return () => clearTimeout( timeout );
	}, [ resendTimer ] );

	// Read only while the confirmation is up: its note is all it serves —
	// where scan reports go next, and whether they are on at all.
	const delivery = useNotificationSettingsQuery( {
		enabled: confirmingDisconnect,
		meta: NOTE_META,
	} );

	const resetFlow = () => {
		setStep( CONNECT_STEP.EMAIL );
		setEmail( '' );
		setCode( '' );
		setTwoFactorRequired( false );
		setTwoFactorCode( '' );
		setResent( false );
		setResendTimer( 0 );
		send.reset();
		verify.reset();
	};

	// Every way into Connect starts a fresh flow, so an earlier connection's
	// address and code are never shown again.
	const showConnect = () => {
		resetFlow();
		setOpen( true );
	};

	const flowBusy = send.isPending || verify.isPending;

	// The email step shows the Terms of Service line, and continuing is the
	// acceptance the send route requires.
	const sendCode = ( event ) => {
		event?.preventDefault();
		if ( flowBusy ) {
			return;
		}
		send.mutate(
			{ email: email.trim(), terms_accepted: true },
			{
				onSuccess: ( answer ) => {
					setResendTimer( answer.email_timer || 0 );
					setCode( '' );
					setTwoFactorRequired( false );
					setTwoFactorCode( '' );
					setResent( false );
					verify.reset();
					setStep( CONNECT_STEP.CODE );
				},
				onError: ( error ) => {
					if ( 'invalid_email' === error?.code ) {
						focusInvalid();
					}
				},
			}
		);
	};

	const verifyCode = ( event ) => {
		event?.preventDefault();
		if ( flowBusy ) {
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
					// binding decides (`lib/bindingQueries`).
					qc.invalidateQueries( { queryKey: queryKeys.license() } );
					invalidateBindingQueries( qc );
					toast.success( __( 'Trafficmind account connected' ) );
					setOpen( false );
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

	const resendCode = () => {
		if ( flowBusy ) {
			return;
		}
		// A new request replaces the last answer: no "sent" beside a failure.
		setResent( false );
		send.mutate(
			{ email: email.trim(), terms_accepted: true },
			{
				onSuccess: ( answer ) => {
					setResendTimer( answer.email_timer || 0 );
					verify.reset();
					setTwoFactorRequired( false );
					setTwoFactorCode( '' );
					setResent( true );
				},
			}
		);
	};

	// The Disconnect confirmation opens, and submits, only while the status
	// says the connection is this site's: a copy goes to the recovery form, and
	// an unread status offers nothing (the server refuses a copy either way).
	const mayDisconnect = () => {
		if ( isCopy( { status: status.data } ) ) {
			window.location.assign( connectionRecoveryUrl() );
			return false;
		}
		return ownsConnection( { status: status.data } );
	};

	const askDisconnect = () => {
		if ( mayDisconnect() ) {
			setConfirmingDisconnect( true );
		}
	};

	const disconnect = async () => {
		if ( revokeMutation.isPending ) {
			return;
		}
		if ( ! mayDisconnect() ) {
			setConfirmingDisconnect( false );
			return;
		}
		try {
			await revokeMutation.mutateAsync();
			setConfirmingDisconnect( false );
		} catch {
			// The shared mutation error toast reports it; the dialog stays for a
			// retry.
		}
	};

	return {
		// The dialog's steps, holding the email and code fields.
		formRef,
		open,
		confirmingDisconnect,
		disconnecting: revokeMutation.isPending,
		// "Disconnecting does not cancel a subscription…" only while it is true and
		// the Subscription card can act on it: a live subscription that renews,
		// is the account's own (a partner pays for a key's) and a usable
		// connection (a rejected token or a domain conflict leaves the card
		// without Cancel).
		disconnectCancelNote: cancelNoteApplies( {
			license: license.data,
			status: status.data,
			activeLicenses: accountView.data?.activeLicenses,
		} ),
		disconnectReportNote: reportsAfterDisconnect( {
			enabled: eventEnabled( delivery.data, 'scan.new_issues' ),
			recipients: delivery.data?.recipients,
			unverified: delivery.data?.unverified_recipients,
			siteRecipient: delivery.data?.site_recipient,
		} ),
		// The header's account block: the Disconnect confirmation while the
		// connection is healthy or in a domain conflict (reconnecting changes
		// nothing there), Connect otherwise. A copy of the connected site goes
		// to the recovery form instead: its disconnect would disconnect the
		// original.
		openAccount: () => {
			const account = { status: status.data, license: license.data };
			if (
				hasDomainConflict( account ) ||
				( isConnected( account ) && ! needsReconnect( account ) ) ||
				isCopy( account )
			) {
				askDisconnect();
				return;
			}
			showConnect();
		},
		askDisconnect,
		cancelDisconnect: () => setConfirmingDisconnect( false ),
		disconnect,
		show: showConnect,
		close: () => {
			if ( flowBusy ) {
				return;
			}
			setOpen( false );
		},
		// ── The inline connect flow the dialog renders ─────────────────────
		step,
		email,
		// An edit clears its field's refusal, as every field's does.
		setEmail: ( value ) => {
			setEmail( value );
			if ( send.error ) {
				send.reset();
			}
		},
		emailError: fieldError( send.error, 'invalid_email', EMAIL_INVALID ),
		sending: send.isPending,
		sendCode,
		code,
		setCode: ( value ) => {
			setCode( value );
			if ( verify.error ) {
				verify.reset();
			}
		},
		// While the authenticator code is asked for, a refusal is said under
		// it; a lapsed email code ends that step, so its refusal returns to
		// the email code's field.
		codeError: twoFactorRequired
			? null
			: fieldError( verify.error, 'invalid_code', CODE_INVALID ),
		twoFactorRequired,
		twoFactorCode,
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
			! verify.isPending &&
			! send.isPending,
		verifyCode,
		editEmail: () => setStep( CONNECT_STEP.EMAIL ),
		resendCode,
		canResend: 0 === resendTimer && ! send.isPending && ! verify.isPending,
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
		resendError:
			CONNECT_STEP.CODE === step
				? fieldError( send.error, 'invalid_email', EMAIL_INVALID )
				: null,
		resentNote: resent ? __( 'We sent a new code to your email' ) : null,
		termsUrl: TERMS_URL,
		privacyUrl: PRIVACY_URL,
	};
};
