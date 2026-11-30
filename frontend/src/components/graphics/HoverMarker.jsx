import { useId } from '@wordpress/element';
import { usePlotArea } from 'recharts';
import { token } from 'lib/utils';

/**
 * The hovered point of an area chart (Analytics design, Traffic Analytics):
 * a hollow dot on the line and a line in its colour fading from the dot down
 * to the axis. Handed to `<Area activeDot>`, which clones it with the point's
 * `cx`/`cy`; the colour travels as `markerColor`, since recharts overwrites
 * `fill` and `stroke`.
 *
 * @param {Object} props
 * @param {number} [props.cx]
 * @param {number} [props.cy]
 * @param {string} props.markerColor
 */
export const HoverMarker = ( { cx, cy, markerColor } ) => {
	const gradientId = `hover-marker-${ useId().replace( /:/g, '' ) }`;
	const plot = usePlotArea();

	if ( null == cx || null == cy ) {
		return null;
	}

	const bottom = plot ? plot.y + plot.height : cy;

	return (
		<g>
			<defs>
				<linearGradient id={ gradientId } x1="0" y1="0" x2="0" y2="1">
					<stop offset="0" stopColor={ markerColor } />
					<stop
						offset="1"
						stopColor={ markerColor }
						stopOpacity="0"
					/>
				</linearGradient>
			</defs>
			<rect
				x={ cx - 1 }
				y={ cy }
				width={ 2 }
				height={ Math.max( 0, bottom - cy ) }
				fill={ `url(#${ gradientId })` }
			/>
			<circle
				cx={ cx }
				cy={ cy }
				r={ 4 }
				fill={ token( 'bg-card' ) }
				stroke={ markerColor }
				strokeWidth={ 1.5 }
			/>
		</g>
	);
};
