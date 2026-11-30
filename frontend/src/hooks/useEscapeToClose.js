import { useEffect } from '@wordpress/element';
import { isTopSurface } from './useModalFocus';

/**
 * Close an open modal surface (`Dialog`, `Drawer`) on Escape — only the one on
 * top. Every surface listens on the same root node, so a dialog raised over a
 * drawer would otherwise close together with the drawer under it.
 *
 * The listener is bound to the surface's own root node (`getRootNode()`), not
 * `document`, so it still fires on the shadow-DOM pages — a key event inside a
 * shadow root is retargeted, and a document-level listener would only see it
 * after it crosses the boundary.
 *
 * @param {Object}   root0
 * @param {boolean}  root0.open    whether the surface is open.
 * @param {Function} root0.onClose called on Escape.
 * @param {Object}   root0.ref     ref to the surface's element, the one its
 *                                 `useModalFocus` holds (the dialog card, the
 *                                 drawer panel).
 */
export const useEscapeToClose = ( { open, onClose, ref } ) => {
	useEffect( () => {
		if ( ! open ) {
			return;
		}

		const handleKeyDown = ( e ) => {
			if ( e.key === 'Escape' && isTopSurface( ref.current ) ) {
				onClose();
			}
		};

		const root = ref.current?.getRootNode() ?? document;
		root.addEventListener( 'keydown', handleKeyDown );

		return () => root.removeEventListener( 'keydown', handleKeyDown );
	}, [ open, onClose, ref ] );
};
