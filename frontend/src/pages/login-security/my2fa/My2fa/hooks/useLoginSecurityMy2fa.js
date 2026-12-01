import { useState } from '@wordpress/element';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { __ } from 'lib/i18n';
import { ErrorKind, errorKind, errorMessage } from 'lib/apiError';
import {
	useActivateTwoFactorMutation,
	useBeginTwoFactorSetupMutation,
	useDisableTwoFactorMutation,
	useRegenerateRecoveryCodesMutation,
	useSendTwoFactorEmailCodeMutation,
	useStartTwoFactorSetupMutation,
	useTwoFactorStatusQuery,
} from '../../../hooks/useMy2faApi';
import {
	recoveryCodesFileContents,
	recoveryCodesFileName,
	saveTextFile,
} from '../../recoveryCodesFile';
import { TWO_FACTOR_SETUP_ANCHOR } from '../../components/MethodCard/anchor';
import {
	EMAIL_CODE_PURPOSE,
	METHOD,
	RECOVERY_CODE_LENGTH,
} from '../../../twoFactorMethods';
import { twoFactorFeatureEnabled } from '../../featureState';
import {
	methodWithdrawn,
	REQUIRED_METHOD,
	requirementPanel,
} from '../../../accountPolicy';
import { useManageSettings } from '../../../hooks/useManageSettings';
import { passkeyRegistrationOffered } from 'lib/accountSurface';
import { unavailableReason } from 'lib/webauthn';
import { usePasskeysQuery } from '../../../hooks/usePasskeysApi';
import {
	addPasskeyAvailability,
	passkeyAccountFrom,
	passkeyHostNotice,
	showsAddPasskey,
} from '../../../passkeys/passkeyView';
import { TABS } from '../../../constants';
import { useLoginSecurityTabs } from '../../../tabs';

/**
 * The dialog open over the card, if any. The flows:
 * - enable:     (card) → QR → NEW_CODE → CODES        (email skips QR)
 * - change:     CHANGE_METHOD → CURRENT_CODE → QR → NEW_CODE
 * - new codes:  MANAGE_CODES → CURRENT_CODE → CODES  (Backup codes says a new set replaces the old)
 * - disable:    CONFIRM_DISABLE → CURRENT_CODE
 * - move:       CURRENT_CODE → NEW_CODE              (email codes to the account's new address)
 */
export const DIALOG = {
	QR: 'qr',
	NEW_CODE: 'new-code',
	CODES: 'codes',
	CHANGE_METHOD: 'change-method',
	CURRENT_CODE: 'current-code',
	MANAGE_CODES: 'manage-codes',
	CONFIRM_DISABLE: 'confirm-disable',
};

/**
 * What a check of the current factor is for.
 */
export const PURPOSE = {
	CHANGE: 'change',
	REGENERATE: 'regenerate',
	DISABLE: 'disable',
	MOVE: 'move',
};

// The action an emailed code for the current factor authorises.
const CURRENT_CODE_PURPOSE = {
	[ PURPOSE.MOVE ]: EMAIL_CODE_PURPOSE.ADDRESS,
	[ PURPOSE.CHANGE ]: EMAIL_CODE_PURPOSE.SWITCH,
	[ PURPOSE.REGENERATE ]: EMAIL_CODE_PURPOSE.RECOVERY_CODES,
	[ PURPOSE.DISABLE ]: EMAIL_CODE_PURPOSE.DISABLE,
};

const codeError = ( mutation ) =>
	mutation.error
		? errorMessage(
				mutation.error,
				__( 'The verification code could not be checked. Try again.' )
		  )
		: undefined;

// The resend wait is not worth a message while the code already sent is for this action:
// it still works. A code for another action does not, so then the wait is shown.
const sendError = ( mutation, sentPurpose ) => {
	if ( ! mutation.error ) {
		return undefined;
	}

	if (
		ErrorKind.RATE_LIMITED === errorKind( mutation.error ) &&
		mutation.variables === sentPurpose
	) {
		return undefined;
	}

	return errorMessage(
		mutation.error,
		__( 'The verification email could not be sent' )
	);
};

const resendAtFrom = ( seconds ) =>
	seconds > 0 ? Date.now() + seconds * 1000 : 0;

export const useLoginSecurityMy2fa = () => {
	const { data: status } = useTwoFactorStatusQuery();
	const start = useStartTwoFactorSetupMutation();
	const setup = useBeginTwoFactorSetupMutation();
	const activation = useActivateTwoFactorMutation();
	const deactivation = useDisableTwoFactorMutation();
	const regeneration = useRegenerateRecoveryCodesMutation();
	const emailCode = useSendTwoFactorEmailCodeMutation();
	const passkeys = usePasskeysQuery();
	const { hasTab } = useLoginSecurityTabs();
	const [ addingPasskey, setAddingPasskey ] = useState( false );

	const [ dialog, setDialog ] = useState( null );
	const [ purpose, setPurpose ] = useState( null );
	// The setup card's pick, which its Continue starts (Figma 8750:79980): the
	// recommended authenticator app to begin with.
	const [ selected, setSelected ] = useState( METHOD.TOTP );
	const [ chosen, setChosen ] = useState( null );
	const [ pending, setPending ] = useState( null );
	const [ codes, setCodes ] = useState( null );
	const [ resendAt, setResendAt ] = useState( 0 );
	// The action the latest emailed code is for, until it is used.
	const [ sentPurpose, setSentPurpose ] = useState( null );

	const onManageSettings = useManageSettings();
	const setupLanding = useScrollToHash(
		TWO_FACTOR_SETUP_ANCHOR,
		undefined !== status
	);

	const account = status?.user_login ?? '';
	const site = status?.issuer ?? '';
	const activeMethod = status?.method ?? null;
	const activeEmail = METHOD.EMAIL === activeMethod;
	const changing = PURPOSE.CHANGE === purpose;
	// "Add a passkey" on the protected card: offered where the Passkeys tab would
	// offer it (the listing has landed, passkeys are on, the account's roles allow
	// them, the page's host can run a ceremony), inert where it would be.
	const passkeyAccount = passkeyAccountFrom( passkeys.data, passkeys );
	const offersPasskey =
		passkeyAccount.loaded &&
		passkeyAccount.featureEnabled &&
		showsAddPasskey( passkeyAccount ) &&
		'' ===
			passkeyHostNotice(
				passkeyRegistrationOffered(),
				window.location.hostname,
				false
			);

	// A dialog never shows the previous one's error.
	const open = ( next ) => {
		setup.reset();
		activation.reset();
		deactivation.reset();
		regeneration.reset();
		emailCode.reset();
		setDialog( next );
	};

	const close = () => {
		setPurpose( null );
		setChosen( null );
		setPending( null );
		setCodes( null );
		open( null );
	};

	const requestEmailCode = ( codePurpose ) =>
		emailCode.mutate( codePurpose, {
			onSuccess: ( data ) => {
				setSentPurpose( codePurpose );
				setResendAt( resendAtFrom( data?.resend_in ?? 0 ) );
			},
			onError: ( error ) =>
				setResendAt(
					resendAtFrom( Number( error?.data?.retry_after ?? 0 ) )
				),
		} );

	// Asking for the current factor's code sends it when that factor is email.
	const askCurrentCode = ( why ) => {
		setPurpose( why );
		open( DIALOG.CURRENT_CODE );
		if ( activeEmail ) {
			requestEmailCode( CURRENT_CODE_PURPOSE[ why ] );
		}
	};

	// `mutation` is the card's start or the dialog's switch: the same request,
	// reporting a refusal in different places (see useMy2faApi).
	const startSetup = ( mutation, method, code = '', expectedEmail = '' ) =>
		mutation.mutate(
			{ method, code, expectedEmail },
			{
				onSuccess: ( data ) => {
					setPending( data );
					if ( METHOD.EMAIL === data?.method ) {
						setSentPurpose( EMAIL_CODE_PURPOSE.SETUP );
						setResendAt( resendAtFrom( data?.resend_in ?? 0 ) );
						open( DIALOG.NEW_CODE );
					} else {
						// A switch spent the emailed code, if there was one.
						setSentPurpose( null );
						open( DIALOG.QR );
					}
				},
			}
		);

	const handleEnable = ( code ) =>
		activation.mutate( code, {
			onSuccess: ( data ) => {
				setSentPurpose( null );
				// A switch of method keeps the existing backup codes.
				if ( Array.isArray( data?.recovery_codes ) ) {
					setPending( null );
					setCodes( {
						list: data.recovery_codes,
						justEnabled: true,
					} );
					open( DIALOG.CODES );
				} else {
					close();
				}
			},
		} );

	const handleCurrentCode = ( code ) => {
		if ( PURPOSE.MOVE === purpose ) {
			// The server refuses the move if the account's email is no longer the one shown.
			startSetup( setup, chosen, code, status?.account_email ?? '' );
		} else if ( PURPOSE.CHANGE === purpose ) {
			startSetup( setup, chosen, code );
		} else if ( PURPOSE.REGENERATE === purpose ) {
			regeneration.mutate( code, {
				onSuccess: ( data ) => {
					setSentPurpose( null );
					setCodes( {
						list: data?.recovery_codes ?? [],
						justEnabled: false,
					} );
					open( DIALOG.CODES );
				},
			} );
		} else {
			deactivation.mutate( code, {
				onSuccess: () => {
					setSentPurpose( null );
					close();
				},
			} );
		}
	};

	const currentMutation =
		{
			[ PURPOSE.CHANGE ]: setup,
			[ PURPOSE.MOVE ]: setup,
			[ PURPOSE.REGENERATE ]: regeneration,
			[ PURPOSE.DISABLE ]: deactivation,
		}[ purpose ] ?? setup;

	const handleDownload = () =>
		saveTextFile(
			recoveryCodesFileContents( {
				codes: codes?.list ?? [],
				account,
				site,
			} ),
			recoveryCodesFileName( account )
		);

	const pendingEmail = METHOD.EMAIL === pending?.method;

	return {
		loaded: undefined !== status,
		setupLanding,
		dialog,
		purpose,
		backupLength: RECOVERY_CODE_LENGTH,

		// The installation's switch, beside the account's own factor. Off, the
		// tab keeps everything on screen and closes only what the routes refuse —
		// leaving 2FA included, which they deliberately do not.
		featureEnabled: twoFactorFeatureEnabled( status ),
		onManageSettings,

		// What the account's roles make of 2FA: withdrawn closes a new setup (and a
		// switch), a requirement it does not meet shows the deadline or lock-out.
		roleWithdrawn: methodWithdrawn( status ),
		requirementPanel: requirementPanel(
			status?.requirement,
			REQUIRED_METHOD.TWO_FACTOR
		),

		enabled: true === status?.enabled,
		method: activeMethod,
		remaining: status?.recovery_codes_remaining ?? 0,
		total: status?.recovery_codes_total ?? 0,

		// The card shown while 2FA is off.
		selectedMethod: selected,
		handleSelectMethod: setSelected,
		setupBusy: start.isPending,
		handleContinue: () => startSetup( start, selected ),

		// The card shown while 2FA is on.
		handleChangeMethod: () => {
			// Switching preselects the other method.
			setChosen( activeEmail ? METHOD.TOTP : METHOD.EMAIL );
			setPurpose( PURPOSE.CHANGE );
			open( DIALOG.CHANGE_METHOD );
		},
		handleManageCodes: () => open( DIALOG.MANAGE_CODES ),
		// Codes go to the address the factor was proven with; the account's own email has
		// moved since, and the owner moves them there by proving both.
		emailMismatch: true === status?.email_mismatch,
		accountEmail: status?.account_email ?? '',
		handleMoveAddress: () => {
			setChosen( METHOD.EMAIL );
			askCurrentCode( PURPOSE.MOVE );
		},
		handleDisable: () => open( DIALOG.CONFIRM_DISABLE ),
		showAddPasskey: offersPasskey,
		addPasskeyDisabled: addPasskeyAvailability(
			passkeyAccount,
			unavailableReason()
		).blocked,
		addingPasskey,
		handleAddPasskey: () => setAddingPasskey( true ),
		closeAddPasskey: () => setAddingPasskey( false ),
		// The users table is the site's administration: where Settings is.
		showUsers: hasTab( TABS.SETTINGS ),

		chosenMethod: chosen,
		handleChooseMethod: setChosen,
		handleChangeContinue: () => askCurrentCode( PURPOSE.CHANGE ),

		handleNewCodes: () => askCurrentCode( PURPOSE.REGENERATE ),
		handleConfirmDisable: () => askCurrentCode( PURPOSE.DISABLE ),

		// Email codes, for whichever code dialog is open.
		activeEmailAddress: status?.email ?? '',
		pendingEmailAddress: pending?.email ?? '',
		resendAt,
		resending: emailCode.isPending,
		sendError: sendError( emailCode, sentPurpose ),
		handleResend: () =>
			requestEmailCode(
				DIALOG.NEW_CODE === dialog
					? EMAIL_CODE_PURPOSE.SETUP
					: CURRENT_CODE_PURPOSE[ purpose ]
			),

		currentBusy: currentMutation.isPending,
		currentError: codeError( currentMutation ),
		handleCurrentEdit: currentMutation.reset,
		handleCurrentBack: () =>
			changing ? open( DIALOG.CHANGE_METHOD ) : close(),
		handleCurrentCode,

		secret: pending?.secret ?? '',
		otpauthUri: pending?.otpauth_uri ?? '',
		handleQrBack: () =>
			changing ? open( DIALOG.CHANGE_METHOD ) : close(),
		handleQrContinue: () => open( DIALOG.NEW_CODE ),

		pendingMethod: pending?.method ?? METHOD.TOTP,
		changing,
		moving: PURPOSE.MOVE === purpose,
		enabling: activation.isPending,
		enableError: codeError( activation ),
		handleEnableEdit: activation.reset,
		handleEnableBack: () => {
			if ( ! pendingEmail ) {
				open( DIALOG.QR );
			} else if ( changing ) {
				open( DIALOG.CHANGE_METHOD );
			} else {
				close();
			}
		},
		handleEnable,

		codes: codes?.list ?? [],
		justEnabled: Boolean( codes?.justEnabled ),
		handleDownload,
		handleClose: close,
	};
};
