import { useState, useEffect } from '@wordpress/element';

// Every dropdown (Select, SearchableSelect) broadcasts this document-level event
// when it opens so the others close — only one menu is ever open at once. The
// broadcast is needed because a trigger's click stopPropagation hides the click
// from the sibling menus' outside-click handlers.
const SELECT_OPEN_EVENT = 'tm-select-open';
let selectInstanceSeq = 0;

/**
 * Shared open-coordination for dropdown components. Announces when this instance
 * opens (so every other dropdown closes) and closes this one whenever another
 * dropdown opens. `setOpen` must be a stable state setter.
 *
 * @param {boolean}  open    whether this dropdown is currently open
 * @param {Function} setOpen its state setter
 */
export const useSelectOpenGroup = ( open, setOpen ) => {
	const [ instanceId ] = useState( () => ++selectInstanceSeq );

	// Announce this menu opening so the others close.
	useEffect( () => {
		if ( open ) {
			document.dispatchEvent(
				new CustomEvent( SELECT_OPEN_EVENT, { detail: instanceId } )
			);
		}
	}, [ open, instanceId ] );

	// Close when a different dropdown opens.
	useEffect( () => {
		const handleOtherOpen = ( e ) => {
			if ( e.detail !== instanceId ) {
				setOpen( false );
			}
		};
		document.addEventListener( SELECT_OPEN_EVENT, handleOtherOpen );
		return () =>
			document.removeEventListener( SELECT_OPEN_EVENT, handleOtherOpen );
	}, [ instanceId, setOpen ] );
};
