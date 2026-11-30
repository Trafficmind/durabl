import { useState } from '@wordpress/element';

/**
 * Open state of the rule-group accordions — every group collapsed at first.
 *
 * @return {{isOpen: Function, toggle: Function}} Accordion state.
 */
export const useOwaspMatches = () => {
	const [ open, setOpen ] = useState( () => new Set() );
	const isOpen = ( group ) => open.has( group );
	const toggle = ( group ) =>
		setOpen( ( prev ) => {
			const next = new Set( prev );
			if ( next.has( group ) ) {
				next.delete( group );
			} else {
				next.add( group );
			}
			return next;
		} );

	return { isOpen, toggle };
};
