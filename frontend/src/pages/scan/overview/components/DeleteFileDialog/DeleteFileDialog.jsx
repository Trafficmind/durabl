import { __ } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import ErrorBanner from 'components/ErrorBanner';
import styles from '../../../scan.module.css';
import { useDeleteFileDialog } from './hooks/useDeleteFileDialog';

export const DeleteFileDialog = ( { issue, onSuccess, onClose } ) => {
	const { deleting, error, handleClose, handleConfirm } = useDeleteFileDialog(
		{
			issue,
			onSuccess,
			onClose,
		}
	);

	return (
		<ConfirmModal
			open={ !! issue }
			title={ __( 'Delete File' ) }
			// Not `destructive`: that shape appends "This action cannot be undone",
			// and a deleted file keeps a restorable copy.
			confirmVariant="danger"
			confirmLabel={ __( 'Delete' ) }
			busy={ deleting }
			onConfirm={ handleConfirm }
			onCancel={ handleClose }
		>
			{ __( 'Delete this file?' ) }{ ' ' }
			{ __(
				'A backup copy is kept, and you can restore the file from Deleted Files'
			) }
			{ issue?.context?.delete_reason === 'unofficial_in_component' && (
				<p>
					{ __(
						'If the plugin or theme loads this file, deleting it can break the site'
					) }
				</p>
			) }
			{ issue?.context?.delete_reason === 'must_use' && (
				<p>
					{ __(
						'This is a must-use plugin. If your host installed it, deleting it turns off what it does.'
					) }
				</p>
			) }
			{ issue?.context?.real_file && (
				<p>
					<code>{ issue.context.real_file }</code>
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
