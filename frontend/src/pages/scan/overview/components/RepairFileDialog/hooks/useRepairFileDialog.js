import { useEffect, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { errorMessage } from 'lib/apiError';
import { getScanIssueBackup, repairScanFile } from '@api';
import { fileActionId } from '../../../../constants';
import { backupImpossible, repairLocked } from '../repairBackupModel';

// The dialog's intro, looked up rather than chosen by a ternary between `__()` calls, which the
// minifier folds into one call with a non-literal argument and both strings leave the catalogue.
const INTRO_TEXT = {
	backup: __(
		'Before repairing this file, download a backup. To restore it manually, copy the backup to the following path from the site root:'
	),
	noBackup: __(
		"This file is too large to back up here. Repairing replaces it with the original from the official release, and its current content is not saved. If you need it, copy it from your site's root first:"
	),
};

export const useRepairFileDialog = ( { issue, onSuccess, onClose } ) => {
	const [ repairing, setRepairing ] = useState( false );
	const [ error, setError ] = useState( null );
	const toast = useToast();
	const [ backupDownloading, setBackupDownloading ] = useState( false );
	const [ backupDownloaded, setBackupDownloaded ] = useState( false );
	const [ downloadError, setDownloadError ] = useState( null );
	const [ skipConfirmed, setSkipConfirmed ] = useState( false );

	// One opening owns this state — as in the delete dialog, plus the backup gate:
	// `backupDownloaded` unlocks "Repair File", so carrying it into the next
	// finding would unlock a repair whose backup was never downloaded.
	useEffect( () => {
		setRepairing( false );
		setError( null );
		setBackupDownloading( false );
		setBackupDownloaded( false );
		setDownloadError( null );
		setSkipConfirmed( false );
	}, [ issue?.id ] );

	const handleClose = () => {
		setError( null );
		setBackupDownloading( false );
		setBackupDownloaded( false );
		setDownloadError( null );
		setSkipConfirmed( false );
		onClose();
	};

	const handleDownloadBackup = async () => {
		setBackupDownloading( true );
		setError( null );
		try {
			const data = await getScanIssueBackup( fileActionId( issue ) );
			if ( ! data?.content || ! data?.filename ) {
				setError( __( 'Invalid backup response from server' ) );
				return;
			}
			const binary = atob( data.content );
			const bytes = new Uint8Array( binary.length );
			for ( let i = 0; i < binary.length; i++ ) {
				bytes[ i ] = binary.charCodeAt( i );
			}
			const blob = new Blob( [ bytes ], {
				type: 'application/octet-stream',
			} );
			const url = URL.createObjectURL( blob );
			try {
				const link = document.createElement( 'a' );
				link.href = url;
				link.download = 'backup-' + data.filename;
				document.body.appendChild( link );
				link.click();
				document.body.removeChild( link );
			} finally {
				URL.revokeObjectURL( url );
			}
			setBackupDownloaded( true );
		} catch ( err ) {
			// A file past the size limit cannot be copied: the dialog switches to repairing
			// without a backup instead of showing a dead end.
			if ( backupImpossible( null, err ) ) {
				setDownloadError( err );
			} else {
				setError(
					errorMessage( err, __( 'Could not download the backup' ) )
				);
			}
		} finally {
			setBackupDownloading( false );
		}
	};

	// As in the delete dialog: the busy flag is cleared only by failing, because
	// a successful repair closes the dialog. The reset above is what clears it —
	// and re-arms the backup gate — for the next finding.
	const handleConfirm = async () => {
		setRepairing( true );
		setError( null );
		try {
			const result = await repairScanFile( fileActionId( issue ) );
			if ( result?.needs_credentials && result?.redirect ) {
				window.location.href = result.redirect;
				return;
			}
			toast.success( __( 'File repaired' ) );
			onSuccess( issue );
		} catch ( err ) {
			setRepairing( false );
			setError( errorMessage( err, __( 'Could not repair the file' ) ) );
		}
	};

	const impossible = backupImpossible( issue?.context, downloadError );

	return {
		repairing,
		noBackup: impossible,
		intro: INTRO_TEXT[ impossible ? 'noBackup' : 'backup' ],
		skipConfirmed,
		setSkipConfirmed,
		confirmDisabled: repairLocked( {
			context: issue?.context,
			impossible,
			backupDownloaded,
			skipConfirmed,
		} ),
		error,
		backupDownloading,
		backupDownloaded,
		handleClose,
		handleDownloadBackup,
		handleConfirm,
	};
};
