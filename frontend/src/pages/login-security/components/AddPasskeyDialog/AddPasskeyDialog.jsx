import { __, sprintf } from 'lib/i18n';

import { CodeStep } from '../CodeStep';
import { METHOD, RECOVERY_CODE_LENGTH } from '../../twoFactorMethods';
import { PasskeyNameDialog } from '../PasskeyNameDialog';
import { STEP, useAddPasskeyDialog } from './hooks/useAddPasskeyDialog';

// Every string translated unconditionally and the value chosen after: the minifier folds
// a choice between two `__()` calls into one call the extractor cannot read.
const codeDescription = ( method, address ) => {
	const text = {
		fromApp: __( 'Enter the 6-digit code from your authenticator app' ),
		sentTo: sprintf(
			/* translators: %s: the email address the code was sent to */
			__( 'Enter the 6-digit code sent to %s' ),
			address
		),
		emailed: __( 'Enter the 6-digit code we emailed you' ),
	};

	if ( METHOD.EMAIL !== method ) {
		return text.fromApp;
	}

	return address ? text.sentTo : text.emailed;
};

/**
 * @param {Object}   props
 * @param {Function} props.onClose
 */
export const AddPasskeyDialog = ( { onClose } ) => {
	const {
		step,
		label,
		setLabel,
		notice,
		canSubmit,
		busy,
		handleSubmit,
		handleClose,
		factorMethod,
		factorEmail,
		codeError,
		resendAt,
		resending,
		handleResend,
		handleCode,
		handleCodeEdit,
		handleCodeBack,
	} = useAddPasskeyDialog( { onClose } );

	if ( STEP.CODE === step ) {
		return (
			<CodeStep
				method={ factorMethod }
				allowBackup
				title={ __( 'Confirm it’s you' ) }
				description={ codeDescription( factorMethod, factorEmail ) }
				submitLabel={ __( 'Continue' ) }
				backupLength={ RECOVERY_CODE_LENGTH }
				busy={ busy }
				error={ codeError }
				resendAt={ resendAt }
				resending={ resending }
				onResend={ handleResend }
				onBack={ handleCodeBack }
				onSubmit={ handleCode }
				onCodeEdit={ handleCodeEdit }
			/>
		);
	}

	return (
		<PasskeyNameDialog
			title={ __( 'Add passkey' ) }
			subtitle={ __(
				'Give this passkey a clear name so you can easily recognize and manage it later'
			) }
			submitLabel={ __( 'Continue' ) }
			value={ label }
			onChange={ setLabel }
			onSubmit={ handleSubmit }
			onClose={ handleClose }
			canSubmit={ canSubmit }
			busy={ busy }
			notice={ notice }
		/>
	);
};
