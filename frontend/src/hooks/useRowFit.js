import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { naturalWidth, rowFitCount } from 'lib/rowFit';

const sameFit = ( a, b ) =>
	a === b ||
	( null !== a &&
		null !== b &&
		a.fit === b.fit &&
		a.minWidths.length === b.minWidths.length &&
		a.minWidths.every(
			( width, index ) => width === b.minWidths[ index ]
		) );

/**
 * How many entries of a legend drawn as one row fit its width, the rest going
 * behind "+N More", and the minimum each drawn entry keeps (`lib/rowFit`).
 *
 * The caller renders two things and hands over their refs:
 * - `rowRef`: the box whose width is the room the entries have. It must not
 *   hug them: a box sized by what is drawn shrinks with every entry hidden and
 *   never measures room for them again.
 * - `copyRef`: a hidden copy of **every** entry at its natural width, each
 *   marked `data-fit-entry`, plus the "+N More" entry marked `data-fit-more`.
 *   The entries behind "+N More" are not drawn, so they are measured there.
 *   Lay it out clipped in a zero-size box (it must widen no scroll area) and
 *   out of flow, and keep each line at its own width (`align-items:
 *   flex-start`): a stretched line measures its entry, not its text.
 *
 * Re-measured when the row resizes, when the copy does (a web font landing)
 * and when `contentKey` changes (a new figure can keep the copy's width), in a
 * layout effect, so an overflowing row never paints. `measuring` is false where
 * nothing can be measured (no `ResizeObserver`, as under Jest): the caller then
 * renders no copy, `fit` stays `null` and its own maximum applies.
 *
 * @param {Object}   args
 * @param {boolean}  args.enabled    more than one entry to fit
 * @param {string}   args.contentKey changes whenever an entry's text does
 * @param {Function} args.minWidth   `( entryElement ) => px`, an entry's
 *                                   narrowest drawing (its natural width when
 *                                   omitted)
 * @param {Function} args.separator  `( rowElement ) => px`, what each entry
 *                                   after the first adds before its own width
 * @param {Function} [args.inset]    `( rowElement ) => px`, the part of the
 *                                   separator inside a border-box entry, added
 *                                   to the minimum of each one after the first
 * @param {Function} [args.oneRow]   `( rowElement ) => boolean`, false while
 *                                   the layout wraps instead (a phone grid)
 * @return {Object} `{ measuring, rowRef, copyRef, fit, minWidths }`
 */
export const useRowFit = ( {
	enabled,
	contentKey,
	minWidth = naturalWidth,
	separator,
	inset,
	oneRow,
} ) => {
	const measuring = enabled && 'undefined' !== typeof ResizeObserver;
	const [ row, rowRef ] = useState( null );
	const [ copy, copyRef ] = useState( null );
	const [ result, setResult ] = useState( null );
	// The latest callbacks, so the observer set up once reads them.
	const read = useRef();
	read.current = { minWidth, separator, inset, oneRow };

	const measure = useRef( () => null );
	measure.current = () => {
		if ( ! measuring || ! row || ! copy ) {
			return null;
		}
		const callbacks = read.current;
		const available = row.clientWidth;
		if (
			! available ||
			( callbacks.oneRow && ! callbacks.oneRow( row ) )
		) {
			return null;
		}
		const widths = Array.from(
			copy.querySelectorAll( '[data-fit-entry]' ),
			( entry ) => callbacks.minWidth( entry )
		);
		const entryInset = callbacks.inset ? callbacks.inset( row ) : 0;
		return {
			fit: rowFitCount( {
				available,
				widths,
				separator: callbacks.separator( row ),
				more: naturalWidth( copy.querySelector( '[data-fit-more]' ) ),
			} ),
			minWidths: widths.map(
				( width, index ) => width + ( index > 0 ? entryInset : 0 )
			),
		};
	};

	useLayoutEffect( () => {
		const next = measure.current();
		setResult( ( previous ) =>
			sameFit( previous, next ) ? previous : next
		);
	}, [ measuring, row, copy, contentKey ] );

	useEffect( () => {
		if ( ! measuring || ! row || ! copy ) {
			return undefined;
		}
		let live = true;
		const update = () => {
			if ( ! live ) {
				return;
			}
			const next = measure.current();
			setResult( ( previous ) =>
				sameFit( previous, next ) ? previous : next
			);
		};
		const observer = new ResizeObserver( update );
		observer.observe( row );
		observer.observe( copy );
		window.document.fonts?.ready?.then( update );
		return () => {
			live = false;
			observer.disconnect();
		};
	}, [ measuring, row, copy ] );

	return {
		measuring,
		rowRef,
		copyRef,
		fit: result?.fit ?? null,
		minWidths: result?.minWidths ?? null,
	};
};
