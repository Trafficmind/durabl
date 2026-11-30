import { useLayoutEffect, useRef, useState } from '@wordpress/element';
import { token } from 'lib/colors';
import { __, sprintf } from 'lib/i18n';
import { useRowFit } from 'hooks/useRowFit';
import {
	legendParts,
	shareText,
	splitParts,
	sumSize,
	tailSizes,
} from '../sizeBreakdownParts';

// The bar's tooltip follows the pointer, as Analytics → Core Web Vitals'
// summary bar does: 12px right of it and 16px under it.
const TIP_GAP_X = 12;
const TIP_GAP_Y = 16;
// Keeps a tooltip moved to the pointer's left off the window's very edge.
const VIEWPORT_MARGIN = 8;

// The tooltip's dots: the roles the stylesheet's series classes paint.
const SERIES_COLOR = {
	blue: token( 'bg-accent' ),
	purple: token( 'bg-pink' ),
	orange: token( 'bg-caution' ),
	teal: token( 'bg-turquoise' ),
	grey: token( 'border-neutral-high' ),
};

const px = ( value ) => parseFloat( value ) || 0;

/**
 * What each part after the first adds before its own width: the gap, plus the
 * inset and the rule the part before it ends with. Every drawn entry but the
 * last carries that inset and rule, so with two drawn (an entry and "+N More"
 * at least, whenever there is anything to fit) the first says how wide they are.
 *
 * @param {HTMLElement} row the legend's list
 * @return {number} px
 */
const ruleSeparator = ( row ) => {
	const gap = px( window.getComputedStyle( row ).columnGap );
	const ruled = row.children.length > 1 ? row.children[ 0 ] : null;
	if ( ! ruled ) {
		return gap;
	}
	const style = window.getComputedStyle( ruled );
	return gap + px( style.paddingRight ) + px( style.borderRightWidth );
};

/**
 * The size breakdown's legend on one row: as many parts as fit the card's
 * width, the rest behind "+N More" with their summed size (`hooks/useRowFit`).
 * Where nothing can be measured the legend keeps wrapping, as it did. Over
 * the bar, a tooltip beside the pointer lists every part with its share of the
 * total (the legend already prints the sizes); one that would pass the
 * window's right edge moves to the pointer's left.
 *
 * @param {Array<Object>} parts `{ key, label, size, series? }`
 * @param {number}        total bytes
 * @return {Object} the parts, the split, the measuring refs and the tooltip
 */
export const useSizeBreakdown = ( parts, total ) => {
	const [ pointer, setPointer ] = useState( null );
	const [ tipLeft, setTipLeft ] = useState( null );
	const tipRef = useRef( null );

	// Measured before the browser paints, so a move to the left never shows.
	// A fixed element's `left` resolves against the width without the page's
	// scrollbar, hence `clientWidth` (as `MapChart` does).
	useLayoutEffect( () => {
		if ( ! pointer || ! tipRef.current ) {
			return;
		}
		const { width } = tipRef.current.getBoundingClientRect();
		const right = pointer.x + TIP_GAP_X;
		const fits =
			right + width <=
			document.documentElement.clientWidth - VIEWPORT_MARGIN;
		setTipLeft(
			fits
				? right
				: Math.max( VIEWPORT_MARGIN, pointer.x - TIP_GAP_X - width )
		);
	}, [ pointer ] );

	const entries = legendParts( parts );
	const fitting = useRowFit( {
		enabled: entries.length > 1,
		contentKey: entries
			.map(
				( part ) => `${ part.key }|${ part.label }|${ part.sizeText }`
			)
			.join( '\n' ),
		separator: ruleSeparator,
	} );
	const { shown, hidden } = splitParts( entries, fitting.fit );

	return {
		entries,
		shown,
		hidden,
		hiddenSize: hidden.length > 0 ? sumSize( hidden ) : null,
		measuring: fitting.measuring,
		rowRef: fitting.rowRef,
		copyRef: fitting.copyRef,
		// The copy's "+N More": its largest count and every sum it can print.
		copyMoreCount: Math.max( 1, entries.length - 1 ),
		copyMoreSizes: tailSizes( entries ),

		tip: pointer
			? {
					ref: tipRef,
					style: {
						left: tipLeft ?? pointer.x + TIP_GAP_X,
						top: pointer.y + TIP_GAP_Y,
					},
			  }
			: null,
		// Every part, those behind "+N More" too.
		tipRows: entries.map( ( part ) => ( {
			color: SERIES_COLOR[ part.series ],
			text: sprintf(
				/* translators: 1: a part of the total, e.g. "Uploads", 2: its share of the total, e.g. "81.8%". */
				__( '%1$s: %2$s' ),
				part.label,
				shareText( part.size, total )
			),
		} ) ),
		handleBarMove: ( event ) =>
			setPointer( { x: event.clientX, y: event.clientY } ),
		handleBarLeave: () => {
			setPointer( null );
			setTipLeft( null );
		},
	};
};
