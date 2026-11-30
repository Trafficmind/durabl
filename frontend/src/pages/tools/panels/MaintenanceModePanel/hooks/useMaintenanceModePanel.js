import { useState } from '@wordpress/element';
import { clickableRowProps } from 'lib/rowClick';
import { isBlankMessage, sanitizeMessage } from '../../../lib/lockoutMessage';
import { useLockoutPreview } from '../../../hooks/useLockoutPreview';
import {
	useLockoutQuery,
	useSetLockoutMutation,
} from '../../../hooks/useVisitorLockoutApi';
import { editedText } from '../editedText';

/**
 * Business hook for the Maintenance Mode panel: the switch that locks the site
 * (asking first before closing it), and the stored page visitors see — shown
 * small, previewed in full, and edited on Settings' Maintenance mode page card.
 *
 * @param {Object}   props
 * @param {Function} props.onEditPage opens the card that edits the page
 */
export const useMaintenanceModePanel = ( { onEditPage } ) => {
	const query = useLockoutQuery();
	const setLock = useSetLockoutMutation();
	const stored = query.data;
	const ready = undefined !== stored;
	const message = stored?.message ?? '';

	const [ confirmingLock, setConfirmingLock ] = useState( false );
	const preview = useLockoutPreview( message );

	const locked = stored?.enabled;
	// A locked site with an empty page would tell visitors nothing.
	const canLock = ready && ! isBlankMessage( message );
	const lockDisabled =
		! ready || setLock.isPending || ( ! locked && ! canLock );
	// Opening the site again needs no question; closing it does.
	const handleLockClick = () => {
		if ( locked ) {
			setLock.mutate( { enabled: false } );
		} else {
			setConfirmingLock( true );
		}
	};

	return {
		ready,
		locked,
		lockBusy: setLock.isPending,
		lockDisabled,
		handleLockClick,
		// The whole row flips the switch, as a settings row does elsewhere;
		// nothing while the switch itself is disabled.
		switchRowProps: clickableRowProps(
			lockDisabled ? undefined : handleLockClick
		),
		confirmingLock,
		cancelLock: () => setConfirmingLock( false ),
		confirmLock: () =>
			setLock.mutate(
				{ enabled: true },
				{ onSettled: () => setConfirmingLock( false ) }
			),

		editedText: editedText( stored?.message_updated_at ),
		// The stored message passes the editor's own sanitiser before it is
		// drawn: it may come from another administrator or an import.
		pageHtml: sanitizeMessage( message ),
		host: window.location.hostname,
		onEditPage,

		...preview,
	};
};
