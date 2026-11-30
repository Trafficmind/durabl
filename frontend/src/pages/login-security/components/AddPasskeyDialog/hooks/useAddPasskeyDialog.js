import { useCallback, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { errorMessage } from 'lib/apiError';
import {
	creationOptionsFrom,
	credentialToJson,
	describeCeremonyError,
	unavailableReason,
} from 'lib/webauthn';
import { useToast } from 'components/Toast';
import {
	useBeginPasskeyRegistrationMutation,
	useCompletePasskeyRegistrationMutation,
	usePasskeysQuery,
} from '../../../hooks/usePasskeysApi';
import {
	useSendTwoFactorEmailCodeMutation,
	useTwoFactorStatusQuery,
} from '../../../hooks/useMy2faApi';
import { EMAIL_CODE_PURPOSE, METHOD } from '../../../twoFactorMethods';
import {
	addPasskeyAvailability,
	isSecondFactorError,
	passkeyAccountFrom,
} from '../../../passkeys/passkeyView';

/** The dialog's two screens: the passkey's name, then the account's second factor. */
export const STEP = {
	NAME: 'name',
	CODE: 'code',
};

const resendAtFrom = ( seconds ) =>
	seconds > 0 ? Date.now() + seconds * 1000 : 0;

/**
 * "Add passkey": the name, the second factor when the account holds one, then the
 * registration.
 *
 * **A registration is one user action spanning three steps** — ask the server for a
 * challenge, hand it to the authenticator, send back what it signed — and the middle
 * one is a browser dialog with no timeout we control. `busy` is therefore this hook's
 * own flag rather than either mutation's `isPending`: it has to stay set across the
 * gap between them, where neither is running.
 *
 * **An account with 2FA proves it first.** A passkey stands in for the code step at
 * sign-in, so the server refuses to start a registration without the current factor
 * (`PasskeyService::begin_registration()`); the code step asks for it, mailing an email
 * code on the way in. A refusal of that code is shown under its field; anything else
 * still goes to the shared mutation toast. Once a code is accepted it is spent, and the
 * server remembers the proof for this session for a few minutes — so the dialog goes
 * back to the name and a retry (after a cancelled prompt, say) asks for no new code; a
 * proof that has run out by then sends it back to the code step.
 *
 * **Only the browser's refusals are reported from here** otherwise. A failed request
 * already raises the shared mutation toast (`lib/queryClient`), and the success carries
 * `meta.successToast`; what the toast layer cannot see is the ceremony itself, which
 * happens entirely in the browser and never reaches a mutation.
 *
 * Mounted per opening, so the field starts empty every time — and a failed ceremony
 * keeps the dialog open over the name worth retrying with.
 *
 * @param {Object}   props
 * @param {Function} props.onClose
 */
export const useAddPasskeyDialog = ( { onClose } ) => {
	const toast = useToast();
	const { data, isLoading, isError } = usePasskeysQuery();
	const twoFactorQuery = useTwoFactorStatusQuery();
	const twoFactor = twoFactorQuery.data;
	const begin = useBeginPasskeyRegistrationMutation();
	const complete = useCompletePasskeyRegistrationMutation();
	const emailCode = useSendTwoFactorEmailCodeMutation();

	const [ label, setLabel ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ step, setStep ] = useState( STEP.NAME );
	const [ codeError, setCodeError ] = useState( undefined );
	const [ resendAt, setResendAt ] = useState( 0 );
	// The server remembers a verified factor for this session for a few minutes
	// (`PasskeyService::FACTOR_PROOF_TTL`): a retry after a cancelled browser prompt
	// starts without a new code, since the one already entered is spent.
	const [ proven, setProven ] = useState( false );

	const { blocked, notice } = addPasskeyAvailability(
		passkeyAccountFrom( data, { isLoading, isError } ),
		unavailableReason()
	);
	const name = label.trim();
	const canSubmit = ! blocked && ! busy && '' !== name;
	const factor = twoFactor?.enabled ? twoFactor.method : null;

	const requestEmailCode = useCallback(
		() =>
			emailCode.mutate( EMAIL_CODE_PURPOSE.PASSKEY, {
				onSuccess: ( sent ) =>
					setResendAt( resendAtFrom( sent?.resend_in ?? 0 ) ),
				onError: ( error ) => {
					setResendAt(
						resendAtFrom( Number( error?.data?.retry_after ?? 0 ) )
					);
					setCodeError(
						errorMessage(
							error,
							__( 'The verification email could not be sent' )
						)
					);
				},
			} ),
		[ emailCode ]
	);

	// `method` defaults to the status this render read; the fallback below passes the
	// one it has just re-read, since that render's answer is the one that was wrong.
	const openCodeStep = useCallback(
		( method = factor ) => {
			setCodeError( undefined );
			setStep( STEP.CODE );
			if ( METHOD.EMAIL === method ) {
				requestEmailCode();
			}
		},
		[ factor, requestEmailCode ]
	);

	const register = useCallback(
		async ( factorCode ) => {
			setBusy( true );

			try {
				let ceremony;

				try {
					ceremony = await begin.mutateAsync( {
						label: name,
						factorCode,
					} );
				} catch ( error ) {
					if ( isSecondFactorError( error ) ) {
						// Asked without a code: the remembered proof has run out, or the
						// status had not loaded or was read before the factor was set up
						// elsewhere. Re-read it first, so an email factor is mailed its code
						// rather than left waiting for one nobody sent.
						if ( STEP.CODE !== step ) {
							setProven( false );
							const fresh = await twoFactorQuery
								.refetch()
								.then( ( result ) => result?.data )
								.catch( () => undefined );
							openCodeStep(
								fresh?.enabled ? fresh.method : factor
							);
						}
						setCodeError(
							errorMessage(
								error,
								__(
									'The verification code could not be checked. Try again.'
								)
							)
						);
					}
					// Anything else has already raised the shared mutation toast.
					return;
				}

				// The factor is proven for this session, and the code just entered is
				// spent: whatever happens in the browser prompt, a retry goes back to the
				// name and starts without one.
				setProven( true );
				setStep( STEP.NAME );

				let credential;

				try {
					credential = await window.navigator.credentials.create( {
						publicKey: creationOptionsFrom( ceremony.options ),
					} );
				} catch ( ceremonyError ) {
					// A cancelled prompt is not a failure to report: the person who
					// dismissed the dialog knows they dismissed it.
					const message = describeCeremonyError( ceremonyError );

					if ( message ) {
						toast.error( message );
					}

					return;
				}

				if ( ! credential ) {
					toast.error(
						__( 'The passkey could not be created. Try again.' )
					);
					return;
				}

				await complete.mutateAsync( {
					token: ceremony.token,
					label: ceremony.label,
					credential: credentialToJson( credential ),
				} );

				onClose();
			} catch {
				// The finish failed; the shared mutation toast has already said so.
				// Swallowed rather than rethrown so the flag below always clears.
			} finally {
				setBusy( false );
			}
		},
		[
			begin,
			complete,
			factor,
			name,
			step,
			openCodeStep,
			twoFactorQuery,
			toast,
			onClose,
		]
	);

	const handleSubmit = useCallback( () => {
		if ( ! canSubmit ) {
			return;
		}

		if ( factor && ! proven ) {
			openCodeStep();
			return;
		}

		return register( '' );
	}, [ canSubmit, factor, proven, openCodeStep, register ] );

	return {
		step,
		label,
		setLabel,
		notice,
		canSubmit,
		busy,
		handleSubmit,
		// Not while the browser prompt is up: closing would orphan a ceremony the
		// page can no longer finish.
		handleClose: () => ! busy && onClose(),
		factorMethod: factor ?? METHOD.TOTP,
		factorEmail: twoFactor?.email ?? '',
		codeError,
		resendAt,
		resending: emailCode.isPending,
		handleResend: requestEmailCode,
		handleCode: ( code ) => ! busy && register( code ),
		handleCodeEdit: () => setCodeError( undefined ),
		handleCodeBack: () => ! busy && setStep( STEP.NAME ),
	};
};
