import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { vettedErrorMessage } from 'lib/apiError';
import { renameScanIssueUser } from '@api';
import { useScanIssueMutations } from '../../../../hooks/useScanApi';

/**
 * "Rename user" on a risky-username finding: a new login, checked by the server
 * (format, availability, not another predictable name), written over the old one.
 * A refusal keeps the dialog open with the server's reason in a bubble over the
 * field.
 *
 * @param {Object}   root0
 * @param {Object}   root0.issue
 * @param {Function} root0.onClose
 */
export const useRenameUserDialog = ( { issue, onClose } ) => {
	// A refused rename focuses the field.
	const { ref: fieldRef, focusInvalid } = useFocusFirstInvalid();
	const [ login, setLogin ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const toast = useToast();
	const { invalidate } = useScanIssueMutations();

	useEffect( () => {
		setLogin( '' );
		setBusy( false );
		setError( null );
	}, [ issue?.id ] );

	const handleChange = ( value ) => {
		setLogin( value );
		setError( null );
	};

	const handleConfirm = async () => {
		setBusy( true );
		setError( null );
		try {
			const result = await renameScanIssueUser( issue.id, login.trim() );
			toast.success(
				sprintf(
					/* translators: %s: the account's new username */
					__( 'The account is now called %s' ),
					result?.user_login ?? login.trim()
				)
			);
			invalidate();
			onClose();
		} catch ( err ) {
			setError(
				vettedErrorMessage( err ) ??
					__( 'The account could not be renamed' )
			);
			focusInvalid();
		} finally {
			setBusy( false );
		}
	};

	return {
		fieldRef,
		currentLogin: issue?.context?.user_login ?? '',
		login,
		busy,
		error,
		canConfirm: login.trim() !== '' && ! busy,
		handleChange,
		handleConfirm,
		handleClose: onClose,
	};
};
