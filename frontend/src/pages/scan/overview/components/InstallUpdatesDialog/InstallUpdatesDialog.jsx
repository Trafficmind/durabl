import { ConfirmModal } from 'components/ConfirmModal';
import { useInstallUpdatesDialog } from './hooks/useInstallUpdatesDialog';

/**
 * Confirms installing an update task's updates (WordPress, plugins or themes)
 * from the Security Tasks block.
 *
 * @param {Object}   root0
 * @param {Object}   root0.issue
 * @param {Function} root0.onClose
 */
export const InstallUpdatesDialog = ( { issue, onClose } ) => {
	const {
		title,
		body,
		confirmLabel,
		canConfirm,
		busy,
		handleConfirm,
		handleClose,
	} = useInstallUpdatesDialog( { issue, onClose } );

	return (
		<ConfirmModal
			open={ !! issue }
			title={ title }
			confirmLabel={ confirmLabel }
			confirmDisabled={ ! canConfirm }
			busy={ busy }
			maxWidth={ 440 }
			onConfirm={ handleConfirm }
			onCancel={ handleClose }
		>
			{ body && <p>{ body }</p> }
		</ConfirmModal>
	);
};
