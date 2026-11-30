import { useId } from '@wordpress/element';
import { token } from 'lib/colors';

/**
 * Segmented status ring drawn the Figma way: round-capped arcs that nest into
 * each other, each painted over a slightly wider white "halo" arc. The segment
 * painted on top carves a thin curved gap into its neighbour's cap with its
 * halo, so every junction reads as two rounded tips separated by a crescent —
 * not a straight cut. (recharts' filled-sector corner-radius can't reproduce
 * this.)
 *
 * Every gap faces the same way: the segment before a junction (clockwise)
 * shows its rounded tip and carves the one after it. Painting the segments
 * last to first gives that at every junction but the wrap-around one at the
 * top, where the first segment is painted over the last; the first segment is
 * therefore clipped around the last one's trailing cap, halo included, so the
 * last segment carves it.
 *
 * Purely presentational: sized by viewBox, so CSS can scale the rendered SVG
 * (e.g. the mobile 2× donut) without touching the geometry. The ring fills the
 * box edge to edge (Figma 10696:258339: 113px across, 8px thick); the halos
 * reach past it and are clipped there, where they are invisible anyway.
 *
 * @param {Object}   props
 * @param {Array}    props.items            `{ key, value, color }[]`
 * @param {number}   [props.size]           viewBox size (px at 1×)
 * @param {number}   [props.thickness]      ring stroke width
 * @param {number}   [props.haloWidth]      white outline carving the gaps
 * @param {number}   [props.overlapDeg]     how far each trailing cap nests into
 *                                          the next segment
 * @param {Function} [props.onSegmentMove]  `(item, event)` hover tracking
 * @param {Function} [props.onSegmentLeave] hover end
 */
export const StatusRing = ( {
	items,
	size = 113,
	thickness = 8,
	haloWidth = 2.5,
	overlapDeg = 2,
	onSegmentMove,
	onSegmentLeave,
} ) => {
	const clipId = `status-ring-${ useId().replace( /:/g, '' ) }`;
	const total = items.reduce( ( sum, i ) => sum + ( i.value || 0 ), 0 ) || 1;
	const c = size / 2;
	const r = ( size - thickness ) / 2;
	// Round caps extend half the stroke width past the path end — inset each
	// end so a segment's painted extent stays inside its true angular span.
	const capDeg = ( ( thickness / 2 / r ) * 180 ) / Math.PI;
	const pt = ( deg ) => {
		const a = ( deg * Math.PI ) / 180;
		return [ c + r * Math.cos( a ), c + r * Math.sin( a ) ];
	};

	let cursor = -90; // start at top, sweep clockwise
	const segs = items
		.map( ( item ) => {
			const span = ( item.value / total ) * 360;
			const start = cursor + capDeg;
			const end = cursor + span - capDeg + overlapDeg;
			cursor += span;
			return { item, key: item.key, color: item.color, start, end };
		} )
		.filter( ( s ) => s.end > s.start );

	const arc = ( s ) => {
		const [ x0, y0 ] = pt( s.start );
		const [ x1, y1 ] = pt( s.end );
		const large = s.end - s.start > 180 ? 1 : 0;
		return `M ${ x0 } ${ y0 } A ${ r } ${ r } 0 ${ large } 1 ${ x1 } ${ y1 }`;
	};

	// The wrap-around junction: the box with a hole the size of the last
	// segment's haloed trailing cap, cut out of the first segment (`evenodd`).
	// A lone segment has no junction and would cut into itself.
	const first = segs.length > 1 ? segs[ 0 ] : null;
	let wrapClip = null;
	if ( first ) {
		const [ hx, hy ] = pt( segs[ segs.length - 1 ].end );
		const hr = thickness / 2 + haloWidth;
		wrapClip =
			`M 0 0 H ${ size } V ${ size } H 0 Z ` +
			`M ${ hx - hr } ${ hy } a ${ hr } ${ hr } 0 1 0 ${ hr * 2 } 0 ` +
			`a ${ hr } ${ hr } 0 1 0 ${ -hr * 2 } 0 Z`;
	}

	return (
		<svg
			width={ size }
			height={ size }
			viewBox={ `0 0 ${ size } ${ size }` }
		>
			{ wrapClip && (
				<defs>
					<clipPath id={ clipId }>
						<path d={ wrapClip } clipRule="evenodd" />
					</clipPath>
				</defs>
			) }
			{ [ ...segs ].reverse().map( ( s ) => (
				<g
					key={ s.key }
					clipPath={ s === first ? `url(#${ clipId })` : undefined }
				>
					<path
						d={ arc( s ) }
						fill="none"
						stroke={ token( 'bg-card' ) }
						strokeWidth={ thickness + haloWidth * 2 }
						strokeLinecap="round"
					/>
					<path
						d={ arc( s ) }
						fill="none"
						stroke={ s.color }
						strokeWidth={ thickness }
						strokeLinecap="round"
						onMouseMove={ ( e ) => onSegmentMove?.( s.item, e ) }
						onMouseLeave={ () => onSegmentLeave?.() }
					/>
				</g>
			) ) }
		</svg>
	);
};
