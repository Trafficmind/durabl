import { ConfirmModal } from 'components/ConfirmModal';
import { __ } from 'lib/i18n';

import { useRemovePasskeyDialog } from './hooks/useRemovePasskeyDialog';
import styles from './styles.module.css';

// Figma 11314:259158: 532px, the 18px title with its ✕ 24px above the message,
// the buttons at the right — the default look with `spaced`, like Disable 2FA
// and the users tables' confirmations.
const DIALOG_MAX_WIDTH = 532;

/**
 * Not `destructive`: the design carries no trash icon and no "cannot be undone"
 * line — the passkey can be registered again.
 *
 * @param {Object}   props
 * @param {Object}   props.passkey The row being removed.
 * @param {Function} props.onClose
 */
export const RemovePasskeyDialog = ( { passkey, onClose } ) => {
	const { message, busy, handleConfirm, handleClose } =
		useRemovePasskeyDialog( { passkey, onClose } );

	return (
		<ConfirmModal
			open
			spaced
			maxWidth={ DIALOG_MAX_WIDTH }
			confirmVariant="danger"
			confirmIcon={ null }
			title={ __( 'Remove Passkey?' ) }
			confirmLabel={ __( 'Remove passkey' ) }
			busy={ busy }
			onConfirm={ handleConfirm }
			onCancel={ handleClose }
		>
			<span className={ styles.line }>{ message }</span>
		</ConfirmModal>
	);
};
