import { __ } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import ErrorBanner from 'components/ErrorBanner';
import styles from '../../../scan.module.css';
import { useRestoreFileDialog } from './hooks/useRestoreFileDialog';

export const RestoreFileDialog = ( { file, onSuccess, onClose } ) => {
	const { restoring, error, handleClose, handleConfirm } =
		useRestoreFileDialog( { file, onSuccess, onClose } );

	return (
		<ConfirmModal
			open={ !! file }
			title={ __( 'Restore File' ) }
			confirmLabel={ __( 'Restore' ) }
			busy={ restoring }
			onConfirm={ handleConfirm }
			onCancel={ handleClose }
		>
			{ __( 'The file will be put back where it was.' ) }{ ' ' }
			{ __(
				'If it was infected, the infection comes back with it. Run a new scan afterwards.'
			) }
			{ file?.file && (
				<p>
					<code>{ file.file }</code>
				</p>
			) }
			{ error && (
				<div className={ styles[ 'dialog-notice' ] }>
					<ErrorBanner message={ error } flush />
				</div>
			) }
		</ConfirmModal>
	);
};
