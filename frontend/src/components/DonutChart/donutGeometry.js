/**
 * Geometry for the DonutChart ring: slices clockwise from 12 o'clock, each
 * one ending in a round cap that nests into a notch at the start of the next,
 * separated by a thin crescent.
 *
 * Every slice is one filled outline rather than a stroked arc. The design has
 * each slice's *end* cap sitting on the *next* slice's start, all the way round
 * — blue over orange, orange over red, red over blue — which is a cycle no
 * paint order can produce with overlapping strokes. As outlines the slices
 * never overlap: slice i owns the annulus between its two boundary angles,
 * plus a disk of radius `thickness / 2` at its end (the cap), minus a disk of
 * radius `thickness / 2 + gap` at its start (the notch the previous cap sits
 * in). The two disks share a centre, so the crescent between them is exactly
 * `gap` wide.
 *
 * Angles are degrees clockwise from 12 o'clock.
 */

const toRad = ( deg ) => ( deg * Math.PI ) / 180;
const toDeg = ( rad ) => ( rad * 180 ) / Math.PI;

// Rounded so the markup stays readable and stable across renders.
const num = ( n ) => Math.round( n * 1000 ) / 1000;

/**
 * @param {number} size      viewBox size in px; the ring touches its edges
 * @param {number} thickness ring band width in px
 * @param {number} gap       crescent width between slices in px
 */
export const donutGeometry = ( size, thickness, gap ) => {
	const c = size / 2;
	const mid = ( size - thickness ) / 2;
	const outer = mid + thickness / 2;
	const inner = mid - thickness / 2;
	const cap = thickness / 2;
	const notch = cap + gap;

	const point = ( deg, r ) => {
		const a = toRad( deg );
		return `${ num( c + r * Math.sin( a ) ) } ${ num(
			c - r * Math.cos( a )
		) }`;
	};

	// Angle past a boundary at which the notch circle (centred on the ring's
	// mid-line at that boundary) crosses a ring edge of radius `r`.
	const crossing = ( r ) =>
		toDeg(
			Math.acos( ( mid * mid + r * r - notch * notch ) / ( 2 * mid * r ) )
		);
	const outerCross = crossing( outer );
	const innerCross = crossing( inner );

	return {
		mid,
		cap,
		// Narrowest slice that still has room for its notch before its cap.
		minSpan: Math.max( outerCross, innerCross ),

		/**
		 * Outline of the slice between boundary angles `from` and `to`.
		 *
		 * @param {number} from start boundary (the previous slice's cap centre)
		 * @param {number} to   end boundary (this slice's cap centre)
		 */
		slicePath( from, to ) {
			const outerStart = from + outerCross;
			const innerStart = from + innerCross;
			const outerLarge = to - outerStart > 180 ? 1 : 0;
			const innerLarge = to - innerStart > 180 ? 1 : 0;

			return [
				`M ${ point( outerStart, outer ) }`,
				// Outer edge, clockwise to the cap.
				`A ${ outer } ${ outer } 0 ${ outerLarge } 1 ${ point(
					to,
					outer
				) }`,
				// Round cap, bulging forward.
				`A ${ cap } ${ cap } 0 0 1 ${ point( to, inner ) }`,
				// Inner edge, back to the notch.
				`A ${ inner } ${ inner } 0 ${ innerLarge } 0 ${ point(
					innerStart,
					inner
				) }`,
				// Notch: the forward side of the circle the previous cap sits in.
				`A ${ notch } ${ notch } 0 0 0 ${ point( outerStart, outer ) }`,
				'Z',
			].join( ' ' );
		},

		/**
		 * Centre of a round dot on the ring's mid-line, for a slice too narrow
		 * to hold a notch and a cap.
		 *
		 * @param {number} deg
		 */
		dotCenter( deg ) {
			const a = toRad( deg );
			return {
				cx: num( c + mid * Math.sin( a ) ),
				cy: num( c - mid * Math.cos( a ) ),
			};
		},
	};
};

/**
 * Each slice's `[ from, to ]` boundaries, clockwise from 12 o'clock. Zero-value
 * slices are left out; with one slice left the ring is whole and needs none.
 *
 * @param {Array}  items `{ key, value }[]`
 * @param {number} total sum of the values
 * @return {Array} `{ item, from, to }[]`
 */
export const sliceBounds = ( items, total ) => {
	let cursor = 0;
	return items
		.filter( ( item ) => item.value > 0 )
		.map( ( item ) => {
			const from = cursor;
			cursor += ( item.value / total ) * 360;
			return { item, from, to: cursor };
		} );
};
