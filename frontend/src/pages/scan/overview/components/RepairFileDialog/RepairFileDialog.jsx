import { __ } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import ErrorBanner from 'components/ErrorBanner';
import { Checkbox } from 'components/Checkbox';
import styles from '../../../scan.module.css';
import { useRepairFileDialog } from './hooks/useRepairFileDialog';

export const RepairFileDialog = ( { issue, onSuccess, onClose } ) => {
	const {
		repairing,
		noBackup,
		intro,
		skipConfirmed,
		setSkipConfirmed,
		confirmDisabled,
		error,
		backupDownloading,
		handleClose,
		handleDownloadBackup,
		handleConfirm,
	} = useRepairFileDialog( { issue, onSuccess, onClose } );

	return (
		<ConfirmModal
			open={ !! issue }
			title={ __( 'Download Backup File' ) }
			confirmLabel={ __( 'Repair File' ) }
			confirmVariant="danger"
			confirmDisabled={ confirmDisabled }
			busy={ repairing }
			onConfirm={ handleConfirm }
			onCancel={ handleClose }
		>
			<p className={ styles[ 'repair-dialog-intro' ] }>{ intro }</p>
			{ issue?.context?.real_file && (
				<p className={ styles[ 'repair-dialog-path' ] }>
					<code>{ issue.context.real_file }</code>
				</p>
			) }
			{ issue?.context?.can_view && ! noBackup && (
				<p className={ styles[ 'repair-dialog-action' ] }>
					<button
						type="button"
						className={ styles[ 'download-backup-btn' ] }
						disabled={ backupDownloading }
						onClick={ handleDownloadBackup }
					>
						{ backupDownloading
							? __( 'Downloading…' )
							: __( 'Download Backup' ) }
					</button>
				</p>
			) }
			{ noBackup && (
				<p className={ styles[ 'repair-dialog-action' ] }>
					<label htmlFor="tm-repair-without-backup">
						<Checkbox
							id="tm-repair-without-backup"
							filled
							checked={ skipConfirmed }
							onChange={ ( event ) =>
								setSkipConfirmed( event.target.checked )
							}
						/>{ ' ' }
						{ __( 'Repair without a backup' ) }
					</label>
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
