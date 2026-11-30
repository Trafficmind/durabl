import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { fitChipCount } from 'lib/chipFit';
import { naturalWidth } from 'lib/rowFit';

/**
 * How many chips a collapsed `TagInput` draws on its one line, the rest going
 * behind "+N more".
 *
 * The caller renders two things and hands over their refs:
 * - `lineRef`: the line inside the field's frame, without the frame's padding,
 *   whose width is the room the chips have. It fills the frame, so its width
 *   never follows what is drawn on it.
 * - `copyRef`: a hidden copy of **every** chip at its natural width, each
 *   marked `data-chip-entry`, plus the "+N more" text marked `data-chip-more`.
 *   Chips behind "+N more" are not rendered on the line, so they are measured
 *   there.
 *
 * Measured in a layout effect, so an overflowing line never paints, and again
 * when the line or the copy resizes. `measuring` is false where nothing can be
 * measured (no `ResizeObserver`, as under Jest): the caller then renders no
 * copy and `max` alone decides. A line with no width (a hidden tab) falls back
 * to `max` too.
 *
 * @param {Object}  args
 * @param {boolean} args.enabled    the field collapses
 * @param {number}  args.count      how many chips there are
 * @param {number}  args.max        the most chips drawn collapsed
 * @param {string}  args.contentKey changes whenever a chip's text does
 * @return {Object} `{ measuring, lineRef, copyRef, shown }`
 */
export const useCollapsedChips = ( { enabled, count, max, contentKey } ) => {
	const measuring = enabled && 'undefined' !== typeof ResizeObserver;
	const [ line, lineRef ] = useState( null );
	const [ copy, copyRef ] = useState( null );
	const [ fit, setFit ] = useState( null );

	const measure = useRef( () => null );
	measure.current = () => {
		if ( ! measuring || ! line || ! copy ) {
			return null;
		}
		const available = line.clientWidth;
		if ( ! available ) {
			return null;
		}
		const style = line.ownerDocument.defaultView.getComputedStyle( line );
		return fitChipCount( {
			available,
			widths: Array.from(
				copy.querySelectorAll( '[data-chip-entry]' ),
				naturalWidth
			),
			gap: parseFloat( style.columnGap ) || 0,
			more: naturalWidth( copy.querySelector( '[data-chip-more]' ) ),
			max,
		} );
	};

	useLayoutEffect( () => {
		setFit( measure.current() );
	}, [ measuring, line, copy, contentKey, max ] );

	useEffect( () => {
		if ( ! measuring || ! line || ! copy ) {
			return undefined;
		}
		let live = true;
		const update = () => {
			if ( live ) {
				setFit( measure.current() );
			}
		};
		const observer = new ResizeObserver( update );
		observer.observe( line );
		observer.observe( copy );
		window.document.fonts?.ready?.then( update );
		return () => {
			live = false;
			observer.disconnect();
		};
	}, [ measuring, line, copy ] );

	const ceiling = Math.max( 1, Math.min( count, max ) );
	return {
		measuring,
		lineRef,
		copyRef,
		shown: Math.min( count, null === fit ? ceiling : fit ),
	};
};
