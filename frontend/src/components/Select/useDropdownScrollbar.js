import { useEffect, useRef, useState } from '@wordpress/element';

// Fixed thumb size (Figma: 5 × 48). Native scrollbar thumbs are proportional
// to content and hide on macOS overlay mode, so we render our own: hide the
// native bar, and drive this thumb's position from the list's scrollTop.
const THUMB_HEIGHT = 48;

/**
 * Custom dropdown scrollbar. Returns refs for the scroll list + thumb, whether
 * the content overflows (so the caller can show/hide the bar), and an onScroll
 * handler that positions the thumb directly via the DOM (no per-frame state).
 * @param {Object}  args
 * @param {boolean} args.isOpen    whether the dropdown is mounted/open
 * @param {number}  args.itemCount option count (re-measure when it changes)
 */
export const useDropdownScrollbar = ( { isOpen, itemCount } ) => {
	const listRef = useRef( null );
	const thumbRef = useRef( null );
	const [ scrollable, setScrollable ] = useState( false );

	const positionThumb = () => {
		const list = listRef.current;
		const thumb = thumbRef.current;
		if ( ! list || ! thumb ) {
			return;
		}
		const maxScroll = list.scrollHeight - list.clientHeight;
		const track = thumb.parentElement?.clientHeight ?? list.clientHeight;
		const travel = Math.max( 0, track - THUMB_HEIGHT );
		const top = maxScroll > 0 ? ( list.scrollTop / maxScroll ) * travel : 0;
		thumb.style.transform = `translateY(${ top }px)`;
	};

	useEffect( () => {
		const list = listRef.current;
		if ( ! list ) {
			return;
		}
		const overflows = list.scrollHeight > list.clientHeight + 1;
		setScrollable( overflows );
		if ( overflows ) {
			positionThumb();
		}
	}, [ isOpen, itemCount ] );

	return { listRef, thumbRef, scrollable, onScroll: positionThumb };
};
