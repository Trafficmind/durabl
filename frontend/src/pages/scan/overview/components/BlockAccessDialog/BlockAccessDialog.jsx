import { __ } from 'lib/i18n';
import { ConfirmModal } from 'components/ConfirmModal';
import { Note } from 'components/Note';
import styles from '../../../scan.module.css';
import { useBlockAccessDialog } from './hooks/useBlockAccessDialog';

// Why the rule has to be added by hand, keyed by what the server answered.
const MANUAL_TEXT = {
	written: __(
		'The rule was added to .htaccess, but the file still answers. The server may not read .htaccess files (AllowOverride None). Add this rule to its configuration:'
	),
	nginx: __(
		'This server does not read .htaccess files. Add this block to the site’s nginx configuration and reload nginx:'
	),
	other: __(
		'The web server could not be recognised, so nothing was written. If it reads .htaccess files, add this rule to the one in the WordPress root:'
	),
	unwritten: __(
		'The rule could not be written. Add it to the .htaccess file in the WordPress root:'
	),
};

/**
 * Confirms "Block access" on a public-file finding and, when the server could not be
 * made to refuse the file, shows the rule to add by hand.
 *
 * @param {Object}   root0
 * @param {Object}   root0.issue
 * @param {Function} root0.onClose
 */
export const BlockAccessDialog = ( { issue, onClose } ) => {
	const { busy, manual, handleConfirm, handleClose } = useBlockAccessDialog( {
		issue,
		onClose,
	} );

	return (
		<ConfirmModal
			open={ !! issue }
			title={ __( 'Block access' ) }
			confirmLabel={ __( 'Block access' ) }
			cancelLabel={ __( 'Close' ) }
			busy={ busy }
			maxWidth={ 520 }
			onConfirm={ handleConfirm }
			onCancel={ handleClose }
		>
			{ __(
				'A rule denying this file will be added to the .htaccess file in the WordPress root, and the file will be requested again to confirm it is no longer served'
			) }
			{ issue?.context?.url && (
				<p>
					<code>{ issue.context.url }</code>
				</p>
			) }
			{ manual && (
				<div className={ styles[ 'dialog-notice' ] }>
					<Note tone="caution" fill>
						{ MANUAL_TEXT[ manual.reason ] }
					</Note>
					{ manual.snippet && (
						<pre className={ styles.dialogSnippet }>
							{ manual.snippet }
						</pre>
					) }
				</div>
			) }
		</ConfirmModal>
	);
};
