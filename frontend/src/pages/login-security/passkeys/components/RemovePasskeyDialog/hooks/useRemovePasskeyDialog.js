import { useCallback } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { useDeletePasskeyMutation } from '../../../../hooks/usePasskeysApi';

/**
 * "Remove Passkey?": confirms one row's removal. The dialog closes either way — a
 * failure is reported by the shared mutation toast, and the row is still in the list
 * to try again from.
 *
 * It cannot be dismissed while the request is in flight: `onClose` clears whichever
 * dialog the list has open, so a request finishing after an Esc would close the next
 * dialog the person opened.
 *
 * @param {Object}   props
 * @param {Object}   props.passkey The row being removed.
 * @param {Function} props.onClose
 */
export const useRemovePasskeyDialog = ( { passkey, onClose } ) => {
	const remove = useDeletePasskeyMutation();

	const handleConfirm = useCallback( async () => {
		if ( remove.isPending ) {
			return;
		}

		try {
			await remove.mutateAsync( passkey.id );
		} catch {
			// Reported by the shared mutation toast.
		} finally {
			onClose();
		}
	}, [ remove, passkey.id, onClose ] );

	return {
		message: sprintf(
			/* translators: %s: the passkey's name. */
			__(
				'Remove “%s” from your Durabl account? It may remain saved on your device or in your password manager'
			),
			passkey.label
		),
		busy: remove.isPending,
		handleConfirm,
		handleClose: () => ! remove.isPending && onClose(),
	};
};
