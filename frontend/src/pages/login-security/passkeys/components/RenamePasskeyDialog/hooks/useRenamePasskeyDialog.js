import { useCallback, useState } from '@wordpress/element';
import { useRenamePasskeyMutation } from '../../../../hooks/usePasskeysApi';

/**
 * "Rename passkey": a draft seeded from the current name — the dialog is mounted per
 * opening, so every opening starts from it.
 *
 * Save needs a non-blank name that actually differs: an unchanged one would send a
 * write for nothing. A refused name keeps the dialog open over it, since that is the
 * one the person has to correct (the shared mutation toast says why).
 *
 * It cannot be dismissed while the save is in flight: `onClose` clears whichever
 * dialog the list has open, so a save finishing after an Esc would close the next
 * dialog the person opened.
 *
 * @param {Object}   props
 * @param {Object}   props.passkey The row being renamed.
 * @param {Function} props.onClose
 */
export const useRenamePasskeyDialog = ( { passkey, onClose } ) => {
	const rename = useRenamePasskeyMutation();
	const [ label, setLabel ] = useState( passkey.label );

	const name = label.trim();
	const canSubmit =
		'' !== name && name !== passkey.label && ! rename.isPending;

	const handleSubmit = useCallback( async () => {
		if ( ! canSubmit ) {
			return;
		}

		try {
			await rename.mutateAsync( { id: passkey.id, label: name } );
			onClose();
		} catch {
			// Reported by the shared mutation toast.
		}
	}, [ canSubmit, rename, passkey.id, name, onClose ] );

	return {
		label,
		setLabel,
		canSubmit,
		busy: rename.isPending,
		handleSubmit,
		handleClose: () => ! rename.isPending && onClose(),
	};
};
