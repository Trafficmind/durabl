import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { Note } from 'components/Note';
import { usePendingDisconnectNotice } from './hooks/usePendingDisconnectNotice';
import styles from './styles.module.css';

/**
 * Settings → General: a disconnect the panel did not confirm. The site is
 * already disconnected here, so this is a caution, not an error: it says the
 * panel may still hold the connection, that Durabl keeps retrying, and offers
 * the retry on demand while the site can still make it, then the note's ✕
 * once it gave up. A standing state, so a `Note`, not a live region.
 */
export const PendingDisconnectNotice = () => {
	const { text, canRetry, retrying, retry, canDismiss, dismiss } =
		usePendingDisconnectNotice();

	if ( ! text ) {
		return null;
	}

	return (
		<Note
			tone="caution"
			fill
			className={ styles.notice }
			onClose={ canDismiss ? dismiss : undefined }
		>
			<span className={ styles.text }>{ text }</span>
			{ canRetry && (
				<Button
					variant="secondary"
					loading={ retrying }
					onClick={ retry }
				>
					{ __( 'Retry now' ) }
				</Button>
			) }
		</Note>
	);
};
