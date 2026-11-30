import { StatusDot } from 'components/StatusDot';

import { donutGeometry, sliceBounds } from './donutGeometry';

import { TruncatedLabel } from '../TruncatedLabel';
import styles from './styles.module.css';

// Figma: a 200px ring, 18px band, 2px crescent between slices. A smaller or
// larger ring keeps the band in that proportion unless a thickness is given.
const DONUT_SIZE = 200;
const DONUT_THICKNESS = 18;
const SLICE_GAP = 2;

/**
 * The band width for a ring of `size` px: `thickness` when given, otherwise the
 * design's 18px-in-200px proportion.
 *
 * @param {number} size
 * @param {number} [thickness]
 * @return {number} band width in px
 */
export const donutThickness = ( size, thickness ) =>
	thickness ?? ( size * DONUT_THICKNESS ) / DONUT_SIZE;

/**
 * Ring of round-capped slices, clockwise from 12 o'clock in `items` order —
 * see donutGeometry for how the caps nest. One slice with data is a whole
 * ring; none is a plain neutral track. A slice too narrow for its notch and
 * cap (about 1% of the total) shows as a dot, so it never disappears.
 *
 * @param {Object}  props
 * @param {Array}   props.items        `{ key, color, value }[]`
 * @param {number}  props.total        sum of the values
 * @param {number}  props.size         diameter in px
 * @param {number}  props.thickness    band width in px
 * @param {boolean} [props.capsInside] turn the ring back by half a cap, so each
 *                                     slice's round end stops at its boundary
 *                                     instead of reaching past it
 */
export const Ring = ( {
	items,
	total,
	size,
	thickness,
	capsInside = false,
} ) => {
	const geometry = donutGeometry( size, thickness, SLICE_GAP );
	const shift = capsInside
		? ( Math.asin( geometry.cap / geometry.mid ) * 180 ) / Math.PI
		: 0;
	const slices = ( total > 0 ? sliceBounds( items, total ) : [] ).map(
		( slice ) => ( {
			...slice,
			from: slice.from - shift,
			to: slice.to - shift,
		} )
	);
	const ring = ( className, color ) => (
		<circle
			className={ className }
			cx={ size / 2 }
			cy={ size / 2 }
			r={ geometry.mid }
			fill="none"
			stroke={ color }
			strokeWidth={ thickness }
		/>
	);

	return (
		<svg
			className={ styles.donut }
			width={ size }
			height={ size }
			viewBox={ `0 0 ${ size } ${ size }` }
			aria-hidden="true"
		>
			{ slices.length === 0 && ring( styles.track ) }
			{ slices.length === 1 && ring( undefined, slices[ 0 ].item.color ) }
			{ slices.length > 1 &&
				slices.map( ( { item, from, to } ) =>
					to - from > geometry.minSpan ? (
						<path
							key={ item.key }
							d={ geometry.slicePath( from, to ) }
							fill={ item.color }
						/>
					) : (
						<circle
							key={ item.key }
							{ ...geometry.dotCenter( ( from + to ) / 2 ) }
							r={ geometry.cap }
							fill={ item.color }
						/>
					)
				) }
		</svg>
	);
};

/**
 * Donut with a figure over its label in the centre, and a dot + label |
 * value | share legend under it (Analytics Bandwidth Saved). Fills its parent's height with the ring centred in the
 * room the legend leaves.
 *
 * @param {Object} props
 * @param {Array}  props.items       `{ key, label, color, value, valueText, percentText }[]`
 * @param {number} props.total       sum of the values
 * @param {Node}   props.centerValue figure in the ring
 * @param {Node}   props.centerLabel label under it
 * @param {number} [props.size]      ring diameter in px (default 200)
 * @param {number} [props.thickness] band width in px (default: 18px per 200px of `size`)
 */
export const DonutChart = ( {
	items,
	total,
	centerValue,
	centerLabel,
	size = DONUT_SIZE,
	thickness,
} ) => (
	<div className={ styles.root }>
		<div className={ styles.chart }>
			<div className={ styles.ring }>
				<Ring
					items={ items }
					total={ total }
					size={ size }
					thickness={ donutThickness( size, thickness ) }
				/>
				<span className={ styles.center }>
					<span className={ styles.centerValue }>
						{ centerValue }
					</span>
					<span className={ styles.centerLabel }>
						{ centerLabel }
					</span>
				</span>
			</div>
		</div>
		<ul className={ styles.legend }>
			{ items.map( ( item ) => (
				<li key={ item.key } className={ styles.row }>
					<span className={ styles.label }>
						<StatusDot color={ item.color } />
						<TruncatedLabel
							bare
							className={ styles.labelText }
							text={ item.label }
						/>
					</span>
					<span className={ styles.value }>{ item.valueText }</span>
					<span className={ styles.percent }>
						{ item.percentText }
					</span>
				</li>
			) ) }
		</ul>
	</div>
);
