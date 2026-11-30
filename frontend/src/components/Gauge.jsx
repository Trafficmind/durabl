import { useId } from '@wordpress/element';
import { useAnimatedNumber } from 'hooks/useAnimatedNumber';
import { token } from 'lib/colors';
import styles from './Gauge.module.css';

/**
 * Circular progress ring with a centered percentage — or, with `label`, any
 * figure the caller prints there instead (a score, a grade), with an optional
 * `caption` line under it. The arc still follows `percent` either way.
 *
 * @param {Object}          props
 * @param {number}          props.percent      0–100 (clamped)
 * @param {string}          [props.color]      solid arc color (ignored when `gradient` is set)
 * @param {[string,string]} [props.gradient]   `[from, to]` — renders the arc as a
 *                                             linear gradient instead of `color`
 * @param {number}          [props.size]       diameter in px
 * @param {number}          [props.stroke]     arc/track stroke width in px
 * @param {string}          [props.textColor]
 * @param {number}          [props.fontSize]
 * @param {number}          [props.fontWeight] label weight (default 500)
 * @param {Node}            [props.label]      printed in the centre instead of "N%"
 * @param {Node}            [props.caption]    smaller line under `label` (only with `label`)
 * @param {string}          [props.trackColor] colour of the ring under the arc
 */
export const Gauge = ( {
	percent,
	color = token( 'chart-4' ),
	gradient,
	size = 80,
	stroke = 8,
	textColor = token( 'text-secondary' ),
	fontSize = 16,
	fontWeight = 500,
	label,
	caption,
	trackColor = token( 'bg-card-secondary' ),
} ) => {
	const gradientId = useId().replace( /:/g, '' );
	const safePercent = Math.min( 100, Math.max( 0, Number( percent ) || 0 ) );
	// Sweep the arc + count the label up to the target rather than snapping.
	const animated = useAnimatedNumber( safePercent );
	const radius = ( size - stroke ) / 2;
	const circumference = 2 * Math.PI * radius;
	const offset = circumference * ( 1 - animated / 100 );
	const arcStroke = gradient ? `url(#${ gradientId })` : color;
	const labelled = label !== undefined && label !== null;

	const ring = (
		<svg
			className={ styles.gauge }
			width={ size }
			height={ size }
			viewBox={ `0 0 ${ size } ${ size }` }
			aria-hidden="true"
		>
			{ gradient && (
				<defs>
					<linearGradient
						id={ gradientId }
						x1="0%"
						y1="0%"
						x2="100%"
						y2="100%"
					>
						<stop offset="0%" stopColor={ gradient[ 0 ] } />
						<stop offset="100%" stopColor={ gradient[ 1 ] } />
					</linearGradient>
				</defs>
			) }
			<circle
				cx={ size / 2 }
				cy={ size / 2 }
				r={ radius }
				stroke={ trackColor }
				strokeWidth={ stroke }
				fill="none"
			/>
			<circle
				cx={ size / 2 }
				cy={ size / 2 }
				r={ radius }
				stroke={ arcStroke }
				strokeWidth={ stroke }
				strokeLinecap="round"
				fill="none"
				strokeDasharray={ circumference }
				strokeDashoffset={ offset }
				transform={ `rotate(-90 ${ size / 2 } ${ size / 2 })` }
			/>
			{ ! labelled && (
				<text
					x="50%"
					y="50%"
					dominantBaseline="central"
					textAnchor="middle"
					fontSize={ fontSize }
					fontFamily="Inter, sans-serif"
					fontWeight={ fontWeight }
					fill={ textColor }
				>
					{ Math.round( animated ) }%
				</text>
			) }
		</svg>
	);

	if ( ! labelled ) {
		return ring;
	}

	return (
		<span className={ styles.labelled }>
			{ ring }
			<span
				className={ styles.center }
				style={ { color: textColor, fontSize, fontWeight } }
			>
				<span>{ label }</span>
				{ caption && (
					<span className={ styles.caption }>{ caption }</span>
				) }
			</span>
		</span>
	);
};
