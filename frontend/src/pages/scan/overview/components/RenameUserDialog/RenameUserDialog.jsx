import { __, sprintf } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import { FieldBubble } from 'components/FieldBubble';
import { Note } from 'components/Note';
import { TextInput } from 'components/TextInput';
import styles from '../../../scan.module.css';
import { useRenameUserDialog } from './hooks/useRenameUserDialog';

// The refusal the field points at.
const RENAME_ERROR_ID = 'tm-scan-rename-user-error';

/**
 * Asks for a new username for an administrator whose login brute-force bots try
 * first, and renames the account in place.
 *
 * @param {Object}   root0
 * @param {Object}   root0.issue
 * @param {Function} root0.onClose
 */
export const RenameUserDialog = ( { issue, onClose } ) => {
	const {
		fieldRef,
		currentLogin,
		login,
		busy,
		error,
		canConfirm,
		handleChange,
		handleConfirm,
		handleClose,
	} = useRenameUserDialog( { issue, onClose } );

	return (
		<ConfirmModal
			open={ !! issue }
			title={ __( 'Rename user' ) }
			confirmLabel={ __( 'Rename' ) }
			busy={ busy }
			confirmDisabled={ ! canConfirm }
			maxWidth={ 440 }
			onConfirm={ handleConfirm }
			onCancel={ handleClose }
			asForm
		>
			<p className={ styles.renameIntro }>
				{ sprintf(
					/* translators: %s: the account's current username */
					__(
						'Choose a new username for “%s”. The account keeps its password, posts and settings; it signs in with the new username from now on.'
					),
					currentLogin
				) }
			</p>
			<div className={ styles.renameNote }>
				<Note tone="caution" fill>
					{ __(
						'Every browser signed in to this account is signed out, except yours when you rename yourself, and apps that use its application passwords with the old username stop working until they use the new one'
					) }
				</Note>
			</div>
			{ /* The field ends the dialog, Rename right under it: the refusal
			     floats over the field, moving nothing. */ }
			<div className={ styles.renameField }>
				<TextInput
					ref={ fieldRef }
					value={ login }
					onChange={ handleChange }
					ariaLabel={ __( 'New username' ) }
					placeholder={ __( 'New username' ) }
					invalid={ !! error }
					ariaDescribedBy={ error ? RENAME_ERROR_ID : undefined }
					maxLength={ 60 }
				/>
				{ error && (
					<FieldBubble id={ RENAME_ERROR_ID } above>
						{ error }
					</FieldBubble>
				) }
			</div>
		</ConfirmModal>
	);
};
