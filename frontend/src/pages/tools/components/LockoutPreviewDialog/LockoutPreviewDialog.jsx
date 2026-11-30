import { __ } from 'lib/i18n';
import { XIcon } from 'assets/icons';
import { Dialog } from 'components/Dialog';
import { IconButton } from 'components/IconButton';
import styles from './styles.module.css';

/**
 * What visitors see while the site is locked, in a dialog: the message as a
 * sandboxed page, so it is shown and nothing in it runs.
 *
 * @param {Object}   props
 * @param {boolean}  props.open     shown
 * @param {Function} props.onClose  closes it
 * @param {string}   props.document the page to show (`lockoutPreviewDocument()`)
 */
export const LockoutPreviewDialog = ( { open, onClose, document } ) => (
	<Dialog
		open={ open }
		onClose={ onClose }
		width="100%"
		maxWidth={ 960 }
		label={ __( 'Preview page' ) }
		className={ styles.preview }
	>
		<div className={ styles.previewHead }>
			<span className={ styles.previewTitle }>
				{ __( 'Preview page' ) }
			</span>
			<IconButton label={ __( 'Close' ) } onClick={ onClose }>
				<XIcon />
			</IconButton>
		</div>
		<iframe
			className={ styles.previewFrame }
			title={ __( 'What visitors see while the website is locked' ) }
			sandbox=""
			srcDoc={ document }
		/>
	</Dialog>
);
