import { useEffect, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { errorMessage } from 'lib/apiError';
import { useToast } from 'components/Toast';
import { useRestoreDeletedFileMutation } from '../../../../hooks/useScanApi';
import { restoreRedirect } from '../../DeletedFiles/deletedFilesModel';

export const useRestoreFileDialog = ( { file, onSuccess, onClose } ) => {
	const [ error, setError ] = useState( null );
	const toast = useToast();
	const mutation = useRestoreDeletedFileMutation();

	// One opening owns its error: a dialog kept mounted across two files opens the
	// second one without the first one's refusal.
	useEffect( () => {
		setError( null );
	}, [ file?.id ] );

	const handleClose = () => {
		setError( null );
		onClose();
	};

	const handleConfirm = async () => {
		setError( null );
		try {
			const result = await mutation.mutateAsync( file.id );
			const redirect = restoreRedirect( result );
			if ( redirect ) {
				window.location.href = redirect;
				return;
			}
			toast.success( __( 'File restored. Run a new scan to check it.' ) );
			onSuccess( file );
		} catch ( err ) {
			setError( errorMessage( err, __( 'Could not restore the file' ) ) );
		}
	};

	return {
		restoring: mutation.isPending,
		error,
		handleClose,
		handleConfirm,
	};
};
