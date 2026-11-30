import { useEffect, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { vettedErrorMessage } from 'lib/apiError';
import { blockScanIssueAccess } from '@api';
import { useScanIssueMutations } from '../../../../hooks/useScanApi';

// Why the rule has to be added by hand: the server ignored a rule that was written,
// is nginx, or could not be recognised, so nothing was written.
const manualReason = ( result ) => {
	if ( result?.blocked ) {
		return 'written';
	}
	return result?.server === 'nginx' ? 'nginx' : 'other';
};

/**
 * "Block access" on a public-file finding. The server writes a deny rule into the
 * root .htaccess and requests the file again: a refused file resolves the finding
 * and closes the dialog; a file that still answers — or a server that does not read
 * .htaccess (nginx) — leaves the dialog open with the rule to add by hand.
 *
 * @param {Object}   root0
 * @param {Object}   root0.issue
 * @param {Function} root0.onClose
 */
export const useBlockAccessDialog = ( { issue, onClose } ) => {
	const [ busy, setBusy ] = useState( false );
	const [ manual, setManual ] = useState( null );
	const toast = useToast();
	const { invalidate } = useScanIssueMutations();

	useEffect( () => {
		setBusy( false );
		setManual( null );
	}, [ issue?.id ] );

	const handleConfirm = async () => {
		setBusy( true );
		try {
			const result = await blockScanIssueAccess( issue.id );
			if ( result?.verified ) {
				toast.success( __( 'Access to the file is now blocked' ) );
				invalidate();
				onClose();
				return;
			}
			setManual( {
				snippet: result?.snippet ?? '',
				reason: manualReason( result ),
			} );
			if ( result?.blocked ) {
				invalidate();
			}
		} catch ( err ) {
			const snippet = err?.data?.snippet;
			if ( snippet ) {
				setManual( { snippet, reason: 'unwritten' } );
			}
			toast.error( __( 'Access could not be blocked' ), {
				description: vettedErrorMessage( err ),
			} );
		} finally {
			setBusy( false );
		}
	};

	return { busy, manual, handleConfirm, handleClose: onClose };
};
