import { useLayoutEffect, useRef, useState } from '@wordpress/element';

/**
 * Whether a box sits on another line than the box before it in a wrapping row:
 * entirely below it, or entirely above it in a row that wraps in reverse.
 * Boxes on one line, centred against each other at any height, always overlap
 * vertically.
 *
 * @param {{top: number, bottom: number}|null} previous the box before it in the row, if any
 * @param {{top: number, bottom: number}}      box      the box itself
 * @return {boolean} True once it has wrapped to a line of its own.
 */
export const startsLine = ( previous, box ) =>
	Boolean( previous ) &&
	( box.top >= previous.bottom || box.bottom <= previous.top );

/**
 * Tracks whether the element behind the returned ref has wrapped to a line of
 * its own in its parent's wrapping row, re-measured as the row resizes. The
 * element before it must draw a box of its own (not `display: contents`).
 * Without `ResizeObserver` (Jest) it stays false.
 *
 * @param {boolean} enabled whether to measure at all
 * @return {[Object, boolean]} the ref to attach, and whether it starts a line
 */
export const useStartsLine = ( enabled ) => {
	const ref = useRef( null );
	const [ wrapped, setWrapped ] = useState( false );

	useLayoutEffect( () => {
		const node = ref.current;
		if (
			! enabled ||
			! node?.parentElement ||
			'undefined' === typeof ResizeObserver
		) {
			setWrapped( false );
			return undefined;
		}
		const measure = () =>
			setWrapped(
				startsLine(
					node.previousElementSibling?.getBoundingClientRect() ??
						null,
					node.getBoundingClientRect()
				)
			);
		measure();
		const observer = new ResizeObserver( measure );
		observer.observe( node.parentElement );
		observer.observe( node );
		return () => observer.disconnect();
	}, [ enabled ] );

	return [ ref, wrapped ];
};
