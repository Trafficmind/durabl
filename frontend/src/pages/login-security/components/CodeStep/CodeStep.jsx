import { __, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import { TwoFactorDialog } from '../TwoFactorDialog';
import { PinInput } from '../PinInput';
import { METHOD } from '../../twoFactorMethods';
import { useCodeStep } from './hooks/useCodeStep';
import styles from './styles.module.css';

/**
 * A code dialog: an authenticator or email code, or, where allowed, a backup code.
 *
 * @param {Object}   props
 * @param {string}   props.title
 * @param {string}   props.description     what to enter (the backup-code mode has its own)
 * @param {string}   props.submitLabel
 * @param {string}   [props.submitVariant] Button variant of the submit (`danger` to disable)
 * @param {string}   [props.method]        where the code comes from: `totp` (default) or `email`
 * @param {number}   [props.resendAt]      epoch ms when another email code may be sent
 * @param {boolean}  [props.resending]
 * @param {Function} props.onResend        sends another email code (email method)
 * @param {boolean}  [props.allowBackup]   offer a backup code (not while enabling)
 * @param {number}   props.backupLength
 * @param {boolean}  props.busy
 * @param {string}   [props.error]         the server's answer to the last attempt
 * @param {Function} props.onBack
 * @param {Function} props.onSubmit        receives the code
 * @param {Function} props.onCodeEdit
 */
export const CodeStep = ( {
	title,
	description,
	submitLabel,
	submitVariant = 'primary',
	method = METHOD.TOTP,
	resendAt = 0,
	resending = false,
	onResend,
	allowBackup = false,
	backupLength,
	busy,
	error,
	onBack,
	onSubmit,
	onCodeEdit,
} ) => {
	const {
		entryRef,
		mode,
		backup,
		length,
		resendIn,
		validationError,
		handleChange,
		handleToggleMode,
		handleSubmit,
	} = useCodeStep( {
		backupLength,
		onSubmit,
		onCodeEdit,
		resendAt,
		error,
	} );
	const email = METHOD.EMAIL === method;

	return (
		<TwoFactorDialog
			// Leaving while a code is checked would drop its answer, and the backup codes in it.
			onClose={ busy ? undefined : onBack }
			as="form"
			onSubmit={ handleSubmit }
			centered
			// Figma 11314:257053: 482px, the six 64px code boxes filling the row.
			maxWidth={ 482 }
			title={ backup ? __( 'Enter a backup code' ) : title }
			description={
				backup
					? __(
							'Enter one of your backup codes. Each code can be used only once.'
					  )
					: description
			}
			footer={
				<>
					<Button
						size="lg"
						variant="tertiary"
						onClick={ onBack }
						disabled={ busy }
					>
						{ __( 'Back' ) }
					</Button>
					<Button
						size="lg"
						type="submit"
						variant={ submitVariant }
						loading={ busy }
					>
						{ submitLabel }
					</Button>
				</>
			}
		>
			<div ref={ entryRef } className={ styles.entry }>
				{ /* A refused code is said over the boxes: the resend and
				     backup-code links sit under them. */ }
				<PinInput
					key={ mode }
					length={ length }
					groupSize={ backup ? 5 : 0 }
					allowLetters={ backup }
					onChange={ handleChange }
					error={ validationError || error }
					errorBubble="above"
					disabled={ busy }
					label={
						backup ? __( 'Backup code' ) : __( 'Verification code' )
					}
				/>
				{ email && ! backup && (
					<div className={ styles.resend }>
						<button
							type="button"
							className={ styles.link }
							onClick={ onResend }
							disabled={ busy || resending || resendIn > 0 }
						>
							{ __( 'Didn’t receive a code?' ) }
						</button>
						{ resendIn > 0 && (
							<span className={ styles.wait }>
								{ sprintf(
									/* translators: %d: seconds until another code may be sent */
									__( 'Resend in %ds' ),
									resendIn
								) }
							</span>
						) }
					</div>
				) }
				{ allowBackup && (
					<button
						type="button"
						className={ styles.link }
						onClick={ handleToggleMode }
						disabled={ busy }
					>
						{ backup
							? __( 'Use a verification code' )
							: __( 'Use a backup code' ) }
					</button>
				) }
			</div>
		</TwoFactorDialog>
	);
};
