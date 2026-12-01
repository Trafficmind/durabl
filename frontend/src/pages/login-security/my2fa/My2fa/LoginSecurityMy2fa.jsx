import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import { ShieldOffIcon } from 'assets/icons';
import { FeatureOffNotice } from '../../components/FeatureOffNotice';
import { RequirementNotice } from '../../components/RequirementNotice';
import { MethodCard } from '../components/MethodCard';
import { ProtectedCard } from '../components/ProtectedCard';
import { UnavailableCard } from '../components/UnavailableCard';
import { ChangeMethodDialog } from '../components/ChangeMethodDialog';
import { ManageCodesDialog } from '../components/ManageCodesDialog';
import { QrStep } from '../components/QrStep';
import { CodeStep } from '../../components/CodeStep';
import { RecoveryCodesStep } from '../components/RecoveryCodesStep';
import { TwoFactorUsers } from '../components/TwoFactorUsers';
import { AddPasskeyDialog } from '../../components/AddPasskeyDialog';
import { METHOD } from '../../twoFactorMethods';
import {
	DIALOG,
	PURPOSE,
	useLoginSecurityMy2fa,
} from './hooks/useLoginSecurityMy2fa';
import styles from './styles.module.css';

// The address reads in the primary text colour, the sentence around it in the
// secondary one. It is the element's content, never parsed as markup.
const sentTo = ( address ) =>
	address
		? createInterpolateElement(
				/* translators: <address />: the email address the code was sent to */
				__( 'Enter the 6-digit code sent to <address />' ),
				{
					address: (
						<span className={ styles.address }>{ address }</span>
					),
				}
		  )
		: __( 'Enter the 6-digit code we emailed you' );

const currentDescription = ( method, address ) =>
	METHOD.EMAIL === method
		? sentTo( address )
		: __( 'Enter the 6-digit code from your authenticator app' );

// The new address is shown in full: the owner must recognise it before codes go there.
const moveDescription = ( current, next ) =>
	sprintf(
		/* translators: 1: current email address, 2: the account's new email address */
		__(
			'Enter the 6-digit code sent to %1$s. A code will then be sent to %2$s to confirm it.'
		),
		current,
		next
	);

const newCodeSubmit = ( { changing, moving } ) => {
	if ( moving ) {
		return __( 'Verify & update address' );
	}

	return changing
		? __( 'Verify & switch method' )
		: __( 'Verify & enable 2FA' );
};

const CURRENT_SUBMIT = {
	[ PURPOSE.CHANGE ]: __( 'Continue' ),
	[ PURPOSE.MOVE ]: __( 'Continue' ),
	[ PURPOSE.REGENERATE ]: __( 'Generate codes' ),
	[ PURPOSE.DISABLE ]: __( 'Disable 2FA' ),
};

export const LoginSecurityMy2fa = () => {
	const {
		loaded,
		setupLanding,
		dialog,
		purpose,
		backupLength,
		featureEnabled,
		onManageSettings,
		roleWithdrawn,
		requirementPanel,
		enabled,
		method,
		remaining,
		total,
		selectedMethod,
		handleSelectMethod,
		setupBusy,
		handleContinue,
		handleChangeMethod,
		handleManageCodes,
		emailMismatch,
		accountEmail,
		handleMoveAddress,
		moving,
		handleDisable,
		showAddPasskey,
		addPasskeyDisabled,
		addingPasskey,
		handleAddPasskey,
		closeAddPasskey,
		showUsers,
		chosenMethod,
		handleChooseMethod,
		handleChangeContinue,
		handleNewCodes,
		handleConfirmDisable,
		activeEmailAddress,
		pendingEmailAddress,
		resendAt,
		resending,
		sendError,
		handleResend,
		currentBusy,
		currentError,
		handleCurrentEdit,
		handleCurrentBack,
		handleCurrentCode,
		secret,
		otpauthUri,
		handleQrBack,
		handleQrContinue,
		pendingMethod,
		changing,
		enabling,
		enableError,
		handleEnableEdit,
		handleEnableBack,
		handleEnable,
		codes,
		justEnabled,
		handleDownload,
		handleClose,
	} = useLoginSecurityMy2fa();

	// A failed status read is reported by the page banner; never guess whether 2FA is on.
	if ( ! loaded ) {
		return null;
	}

	const email = { resendAt, resending, onResend: handleResend };

	const renderDialog = () => {
		switch ( dialog ) {
			case DIALOG.QR:
				return (
					<QrStep
						secret={ secret }
						otpauthUri={ otpauthUri }
						onBack={ handleQrBack }
						onContinue={ handleQrContinue }
					/>
				);
			case DIALOG.NEW_CODE: {
				const byEmail = METHOD.EMAIL === pendingMethod;

				return (
					// Keyed per dialog: the two code steps can follow each other directly
					// (a switch to email, a move of address), and an unkeyed step would carry
					// the code typed for the first into the second.
					<CodeStep
						key={ dialog }
						{ ...email }
						method={ pendingMethod }
						title={
							byEmail
								? __( 'Verify your email' )
								: __( 'Verify your authenticator' )
						}
						description={
							byEmail
								? sentTo( pendingEmailAddress )
								: __(
										'Enter your app’s 6-digit code to enable 2FA'
								  )
						}
						submitLabel={ newCodeSubmit( { changing, moving } ) }
						backupLength={ backupLength }
						busy={ enabling }
						error={ enableError || sendError }
						onBack={ handleEnableBack }
						onSubmit={ handleEnable }
						onCodeEdit={ handleEnableEdit }
					/>
				);
			}
			case DIALOG.CODES:
				return (
					<RecoveryCodesStep
						codes={ codes }
						method={ method }
						justEnabled={ justEnabled }
						onDownload={ handleDownload }
						onDone={ handleClose }
					/>
				);
			case DIALOG.CHANGE_METHOD:
				return (
					<ChangeMethodDialog
						method={ chosenMethod }
						current={ method }
						onSelect={ handleChooseMethod }
						onCancel={ handleClose }
						onContinue={ handleChangeContinue }
					/>
				);
			case DIALOG.CURRENT_CODE:
				return (
					<CodeStep
						key={ dialog }
						{ ...email }
						method={ method }
						allowBackup
						title={ __( 'Confirm it’s you' ) }
						description={
							PURPOSE.MOVE === purpose
								? moveDescription(
										activeEmailAddress,
										accountEmail
								  )
								: currentDescription(
										method,
										activeEmailAddress
								  )
						}
						submitLabel={ CURRENT_SUBMIT[ purpose ] }
						submitVariant={
							PURPOSE.DISABLE === purpose ? 'danger' : 'primary'
						}
						backupLength={ backupLength }
						busy={ currentBusy }
						error={ currentError || sendError }
						onBack={ handleCurrentBack }
						onSubmit={ handleCurrentCode }
						onCodeEdit={ handleCurrentEdit }
					/>
				);
			case DIALOG.MANAGE_CODES:
				return (
					<ManageCodesDialog
						method={ method }
						remaining={ remaining }
						total={ total }
						onNewCodes={ handleNewCodes }
						onDone={ handleClose }
					/>
				);
			case DIALOG.CONFIRM_DISABLE:
				return (
					// Figma 11495:322068: 532px, the 18px title with its ✕ 24px above
					// the message, the buttons at the right.
					<ConfirmModal
						open
						spaced
						maxWidth={ 532 }
						title={ __( 'Disable two-factor authentication?' ) }
						confirmLabel={ __( 'Disable 2FA' ) }
						confirmVariant="danger"
						onConfirm={ handleConfirmDisable }
						onCancel={ handleClose }
					>
						{ __(
							'Your account will no longer require a verification code when you sign in'
						) }
					</ConfirmModal>
				);
			default:
				return null;
		}
	};

	return (
		<div className={ styles.tab }>
			{ ! featureEnabled && (
				<FeatureOffNotice
					icon={ <ShieldOffIcon size={ 28 } /> }
					title={ __(
						'Two-factor authentication is turned off for this site'
					) }
					onManage={ onManageSettings }
				>
					{ __(
						'Nobody is asked for a verification code when they sign in. Methods and recovery codes already set up are kept and work again as soon as it is turned back on.'
					) }
				</FeatureOffNotice>
			) }
			<RequirementNotice panel={ requirementPanel } />
			{ enabled && (
				<ProtectedCard
					method={ method }
					remaining={ remaining }
					featureEnabled={ featureEnabled }
					roleWithdrawn={ roleWithdrawn }
					emailAddress={ activeEmailAddress }
					emailMismatch={ emailMismatch }
					accountEmail={ accountEmail }
					onChangeMethod={ handleChangeMethod }
					onMoveAddress={ handleMoveAddress }
					onManageCodes={ handleManageCodes }
					onDisable={ handleDisable }
					onAddPasskey={ showAddPasskey ? handleAddPasskey : null }
					addPasskeyDisabled={ addPasskeyDisabled }
				/>
			) }
			{ ! enabled && roleWithdrawn && <UnavailableCard /> }
			{ ! enabled && ! roleWithdrawn && (
				<MethodCard
					landing={ setupLanding }
					method={ selectedMethod }
					disabled={ ! featureEnabled }
					onSelect={ handleSelectMethod }
					busy={ setupBusy }
					onContinue={ handleContinue }
				/>
			) }
			{ showUsers && <TwoFactorUsers /> }
			{ renderDialog() }
			{ addingPasskey && (
				<AddPasskeyDialog onClose={ closeAddPasskey } />
			) }
		</div>
	);
};
