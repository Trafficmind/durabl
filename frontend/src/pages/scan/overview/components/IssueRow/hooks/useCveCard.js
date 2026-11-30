import { useState, useRef, useLayoutEffect } from '@wordpress/element';

/**
 * CVE-card description expand/collapse. Measures the clamped description while
 * collapsed so the "Show more" toggle only appears when the text overflows.
 * @param {string} description
 */
export const useCveCard = ( description ) => {
	const [ expanded, setExpanded ] = useState( false );
	const [ overflowing, setOverflowing ] = useState( false );
	const descRef = useRef( null );

	useLayoutEffect( () => {
		if ( expanded ) {
			return;
		}
		const el = descRef.current;
		if ( el ) {
			setOverflowing( el.scrollHeight > el.clientHeight + 1 );
		}
	}, [ description, expanded ] );

	return {
		expanded,
		overflowing,
		descRef,
		toggle: () => setExpanded( ( v ) => ! v ),
	};
};
