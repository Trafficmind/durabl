import { ConfirmModal } from 'components/ConfirmModal';
import { useSetupStepDialog } from './hooks/useSetupStepDialog';

/**
 * Confirms a setting task's one-click fix (brute force protection, firewall
 * blocking, the recommended security headers) before it is applied.
 *
 * @param {Object}   root0
 * @param {Object}   root0.issue
 * @param {Function} root0.onClose
 */
export const SetupStepDialog = ( { issue, onClose } ) => {
	const { title, body, confirmLabel, busy, handleConfirm, handleClose } =
		useSetupStepDialog( { issue, onClose } );

	return (
		<ConfirmModal
			open={ !! issue }
			title={ title }
			confirmLabel={ confirmLabel }
			busy={ busy }
			maxWidth={ 440 }
			onConfirm={ handleConfirm }
			onCancel={ handleClose }
		>
			<p>{ body }</p>
		</ConfirmModal>
	);
};
