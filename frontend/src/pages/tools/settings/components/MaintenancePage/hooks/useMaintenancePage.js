import { useEffect, useState } from '@wordpress/element';
import { useUnsavedForm } from 'components/UnsavedChanges';
import { isBlankMessage } from '../../../../lib/lockoutMessage';
import { useLockoutPreview } from '../../../../hooks/useLockoutPreview';
import {
	useLockoutQuery,
	useSaveLockoutMessageMutation,
} from '../../../../hooks/useVisitorLockoutApi';

/**
 * Business hook for the Maintenance mode page card of Tools → Settings: the
 * message visitors see while the site is locked, as a draft saved by the
 * page's "Unsaved changes" bar, and its preview. Locking the site is not
 * here — that is the header's Maintenance Mode.
 *
 * The draft is seeded from the stored message and reseeded only when that
 * message changes, so a refetch does not wipe an edit in progress.
 */
export const useMaintenancePage = () => {
	const query = useLockoutQuery();
	const saveMessage = useSaveLockoutMessageMutation();
	const storedMessage = query.data?.message;
	const ready = undefined !== query.data;

	const [ draft, setDraft ] = useState( '' );
	const preview = useLockoutPreview( draft );

	useEffect( () => {
		if ( undefined !== storedMessage ) {
			setDraft( storedMessage );
		}
	}, [ storedMessage ] );

	const blank = isBlankMessage( draft );

	useUnsavedForm( 'tools-maintenance-page', {
		dirty: ready && draft !== storedMessage,
		saving: saveMessage.isPending,
		// A locked site with an empty page would tell visitors nothing.
		canSave: ready && ! blank,
		onSave: () =>
			new Promise( ( resolve, reject ) => {
				if ( blank ) {
					resolve();
					return;
				}
				saveMessage.mutate(
					{ message: draft },
					{ onSuccess: resolve, onError: reject }
				);
			} ),
		onDiscard: () => setDraft( storedMessage ?? '' ),
	} );

	return {
		ready,
		draft,
		setDraft,
		...preview,
	};
};
