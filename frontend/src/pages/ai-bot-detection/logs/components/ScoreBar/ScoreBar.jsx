import s from './styles.module.css';
import { token } from 'lib/colors';

const SEGMENTS = 4;

// Score → severity band (0-4). A score of 0 fills no segments; each band
// above that fills one more segment and shifts the colour up (silver →
// accent → caution → critical), matching Figma 100:5762.
const bandFor = ( score ) => {
	const value = Number( score ) || 0;
	return value <= 0 ? 0 : Math.min( SEGMENTS, Math.floor( value / 25 ) + 1 );
};

const BAND_COLOR = {
	1: token( 'bg-silver' ),
	2: token( 'bg-accent' ),
	3: token( 'bg-caution' ),
	4: token( 'bg-critical' ),
};

/**
 * Four-segment severity bar for a bot score (0-100). The number of filled
 * segments and their colour both come from the score's band.
 * @param {Object} root0
 * @param {number} root0.score
 */
const ScoreBar = ( { score } ) => {
	const band = bandFor( score );
	const color = BAND_COLOR[ band ];

	return (
		<div className={ s.bar }>
			{ Array.from( { length: SEGMENTS }, ( _, i ) => (
				<span
					key={ i }
					className={ s.segment }
					style={ {
						background: i < band ? color : token( 'bg-disabled' ),
					} }
				/>
			) ) }
		</div>
	);
};

export default ScoreBar;
