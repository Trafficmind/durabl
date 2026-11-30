import { getPeriodOptions } from 'constants/periods';

// Figma 10696:258255: 93% cached, 7% origin and dynamic.
const CACHED_POTENTIAL = 93;

// The drawing, not the label, sets the shares (developer's instruction): the
// ring and the bars follow the Figma geometry (10696:258219, 10696:258228,
// 10696:258239), which is not proportional to the 93% and 7% labels.

// Bar fills: 341 and 72 of the 400px track.
const CACHED_BAR = 85.25;
const ORIGIN_BAR = 18;

// The 120px ring: a 9px band centred on radius 55.5, so it spans radii 51 to 60.
const RING_CENTER = 60;
const RING_RADIUS = 55.5;
const RING_BAND = 9;
// The card-coloured gap on each side of the origin arc.
const RING_GAP = 2.16;
const RING_GAP_BAND = RING_BAND + 2 * RING_GAP;

// Angles are in degrees, clockwise from 12 o'clock. The green ends at 322.2°
// (an 89.5% share).
const CACHED_END = 322.2;
// How far a round cap of the band reaches past the end of its arc.
const CAP_ANGLE = ( RING_BAND / 2 / RING_RADIUS ) * ( 180 / Math.PI );
// The grey stops one cap short of 360°, so its round cap ends at 12 o'clock.
const ORIGIN_END = 360 - CAP_ANGLE;

const round = ( value ) => Math.round( value * 1000 ) / 1000;

const ringPoint = ( angle ) => {
	const radians = ( angle * Math.PI ) / 180;
	const x = round( RING_CENTER + RING_RADIUS * Math.sin( radians ) );
	const y = round( RING_CENTER - RING_RADIUS * Math.cos( radians ) );

	return `${ x } ${ y }`;
};

// A clockwise arc on the band's centreline from one angle to another.
const ringArc = ( from, to ) =>
	`M ${ ringPoint( from ) } A ${ RING_RADIUS } ${ RING_RADIUS } 0 ${
		to - from > 180 ? 1 : 0
	} 1 ${ ringPoint( to ) }`;

const RING_ARCS = {
	// Green from 12 o'clock, under the grey's round cap.
	cached: ringArc( 0, CACHED_END ),
	// Grey, and the card-coloured arc under it that cuts both gaps.
	origin: ringArc( CACHED_END, ORIGIN_END ),
	// Repaint the end of the green over the gap's cap, so the green's round
	// cap lies on top at 322.2°, with a card-coloured gap after it.
	cachedCapGap: ringArc( CACHED_END - 20, CACHED_END ),
	cachedCap: ringArc( CACHED_END - 30, CACHED_END ),
};

export const useCachingPotential = ( period ) => {
	const periodLabel =
		getPeriodOptions().find( ( option ) => option.value === period )
			?.label ?? '';

	return {
		periodLabel,
		cached: CACHED_POTENTIAL,
		origin: 100 - CACHED_POTENTIAL,
		cachedBar: CACHED_BAR,
		originBar: ORIGIN_BAR,
		ringBand: RING_BAND,
		ringGapBand: round( RING_GAP_BAND ),
		ringArcs: RING_ARCS,
	};
};
