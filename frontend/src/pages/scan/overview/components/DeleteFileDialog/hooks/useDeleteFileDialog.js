import { useEffect, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { deleteScanIssueFile } from '@api';
import { fileActionId } from '../../../../constants';

export const useDeleteFileDialog = ( { issue, onSuccess, onClose } ) => {
	const [ deleting, setDeleting ] = useState( false );
	const [ error, setError ] = useState( null );
	const toast = useToast();

	// One opening owns this state. The busy flag is never cleared by succeeding
	// (see `handleConfirm`), so without this a dialog kept mounted across two
	// findings opens the second one already disabled. The caller mounts it with
	// the pending issue, which bounds it too — this is what makes the bound the
	// component's own rather than its caller's.
	useEffect( () => {
		setDeleting( false );
		setError( null );
	}, [ issue?.id ] );

	const handleClose = () => {
		setError( null );
		onClose();
	};

	// The busy flag is cleared only by failing: on success the file is gone and
	// `onSuccess` closes the dialog, so leaving it set keeps the buttons quiet
	// until then. The reset above is what clears it for the next opening.
	const handleConfirm = async () => {
		setDeleting( true );
		setError( null );
		try {
			const result = await deleteScanIssueFile( fileActionId( issue ) );
			if ( result?.needs_credentials && result?.redirect ) {
				window.location.href = result.redirect;
				return;
			}
			toast.success( __( 'File deleted' ) );
			onSuccess( issue );
		} catch ( err ) {
			setDeleting( false );
			setError( err?.message ?? __( 'Could not delete the file' ) );
		}
	};

	return { deleting, error, handleClose, handleConfirm };
};
