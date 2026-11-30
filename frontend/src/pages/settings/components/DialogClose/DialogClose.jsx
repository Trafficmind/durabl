import { __ } from 'lib/i18n';
import { CloseIcon } from 'assets/icons';
import styles from './styles.module.css';

/**
 * The ✕ in the corner of the Settings dialogs (Settings design). The dialog
 * card is given `styles.card` (exported as `DIALOG_CLASS`) so the button can sit
 * in its corner, beside the title.
 *
 * @param {Object}   props
 * @param {Function} props.onClose    closes the dialog
 * @param {boolean}  [props.disabled]
 */
export const DialogClose = ( { onClose, disabled = false } ) => (
	<button
		type="button"
		className={ styles.close }
		aria-label={ __( 'Close' ) }
		onClick={ onClose }
		disabled={ disabled }
	>
		<CloseIcon width={ 16 } height={ 16 } />
	</button>
);

export const DIALOG_CLASS = styles.card;
